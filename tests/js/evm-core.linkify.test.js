const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

test('plain text', () => assert.deepEqual(C.linkify('hi'), [{ t: 'text', v: 'hi' }]));
test('trailing punctuation excluded', () => {
  assert.deepEqual(C.linkify('See https://a.org/x, ok'), [{ t: 'text', v: 'See ' }, { t: 'link', v: 'https://a.org/x' }, { t: 'text', v: ', ok' }]);
  assert.deepEqual(C.linkify('http://a.org?!'), [{ t: 'link', v: 'http://a.org' }, { t: 'text', v: '?!' }]);
});
test('javascript: not linked', () => {
  assert.deepEqual(C.linkify('javascript:alert(1)'), [{ t: 'text', v: 'javascript:alert(1)' }]);
});
test('ampersand kept, no escaping', () => {
  assert.deepEqual(C.linkify('https://a.org/?a=1&b=2'), [{ t: 'link', v: 'https://a.org/?a=1&b=2' }]);
  assert.deepEqual(C.linkify('<b>&'), [{ t: 'text', v: '<b>&' }]);
});
