const test = require('node:test');
const assert = require('node:assert/strict');
const X = require('../../orkui/template/default/script/battlegame-x-narrate.js');

function fakeFetch(log, body) {
  return (url, opts) => { log.push({ url, opts }); return Promise.resolve({ json: () => Promise.resolve(body) }); };
}
class FD { constructor() { this.m = {}; } append(k, v) { this.m[k] = v; } }

test('a read carries no CSRF header, a write does, and empty fields are not sent', async () => {
  const log = [];
  global.FormData = FD;
  const root = { fetch: fakeFetch(log, { status: 0 }) };
  // call() uses the module's own root (globalThis); give it a fetch.
  global.fetch = root.fetch;
  await X.call({ uir: '/u/', csrf: 'tok' }, 'pitch_get', { id: 5, slug: '' }, false);
  await X.call({ uir: '/u/', csrf: 'tok' }, 'pitch_save', { id: 5, pitch_md: 'x', reset: '' }, true);
  assert.equal(log[0].url, '/u/BattleGameXAjax/pitch_get');
  assert.deepEqual(log[0].opts.headers, {});
  assert.deepEqual(log[0].opts.body.m, { id: 5 });
  assert.equal(log[1].opts.headers['X-CSRF-Token'], 'tok');
  assert.deepEqual(log[1].opts.body.m, { id: 5, pitch_md: 'x' });
});

test('a network failure answers a status 1 body instead of throwing', async () => {
  global.FormData = FD;
  global.fetch = () => Promise.reject(new Error('offline'));
  const r = await X.call({ uir: '/u/' }, 'pitch_get', { id: 1 }, false);
  assert.equal(r.status, 1);
});

test('markup is only returned when DOMPurify is present', () => {
  assert.equal(X.safeHtml({}, '<img src=x onerror=alert(1)>'), null);
  const win = { DOMPurify: { sanitize: (h) => h.replace(/ onerror=[^>]*/, '') } };
  assert.equal(X.safeHtml(win, '<img src=x onerror=alert(1)>'), '<img src=x>');
});
