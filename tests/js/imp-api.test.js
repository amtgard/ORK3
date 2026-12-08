const test = require('node:test');
const assert = require('node:assert/strict');
const A = require('../../orkui/template/revised-frontend/script/imp/imp-api.js');

test('a bare action targets ImpAjax, an action with a slash is a full route', () => {
  A.configure({uir: '/orkui/index.php?Route=', csrf: 't'});
  assert.equal(A.routeFor('search'), '/orkui/index.php?Route=ImpAjax/search');
  assert.equal(A.routeFor('ImpPlanAjax/itemsave'), '/orkui/index.php?Route=ImpPlanAjax/itemsave');
});

test('routeFor follows the configured uir', () => {
  A.configure({uir: 'index.php?Route=', csrf: ''});
  assert.equal(A.routeFor('help'), 'index.php?Route=ImpAjax/help');
  assert.equal(A.routeFor('ImpBrandAjax/get'), 'index.php?Route=ImpBrandAjax/get');
  A.configure({});
  assert.equal(A.routeFor('help'), 'ImpAjax/help');
});

test('the existing exports are kept', () => {
  for (const k of ['configure', 'post', 'get', 'upload', 'appendAll', 'routeFor', 'SIGNED_OUT']) {
    assert.ok(k in A, k);
  }
});

function fakeFetch(calls, reply) {
  return function (url, opts) {
    calls.push({url, opts: opts || {}});
    return Promise.resolve({
      headers: {get: () => 'application/json; charset=utf-8'},
      json: () => Promise.resolve(reply),
    });
  };
}

test('post and get send a full-route action to that route, with the token on the post', async () => {
  const calls = [];
  const saved = global.fetch;
  global.fetch = fakeFetch(calls, {status: 0, ok: 1});
  try {
    A.configure({uir: '/u?Route=', csrf: 'tok'});
    const r = await A.post('ImpPlanAjax/itemsave', {scope: 'p1', on: true, skip: null});
    assert.equal(r.ok, 1);
    await A.post('search', {q: 'x'});
    await A.get('ImpBrandAjax/get', {scope: 'k2', etag: ''});
    await A.get('tagsuggest', {q: 'a b'});
  } finally {
    global.fetch = saved;
  }
  assert.equal(calls[0].url, '/u?Route=ImpPlanAjax/itemsave');
  assert.equal(calls[0].opts.method, 'POST');
  assert.equal(calls[0].opts.headers['X-CSRF-Token'], 'tok');
  assert.equal(calls[0].opts.body, 'scope=p1&on=1');
  assert.equal(calls[1].url, '/u?Route=ImpAjax/search');
  assert.equal(calls[2].url, '/u?Route=ImpBrandAjax/get&scope=k2&etag=');
  assert.equal(calls[3].url, '/u?Route=ImpAjax/tagsuggest&q=a%20b');
});

test('a non-zero status still rejects with the server error', async () => {
  const saved = global.fetch;
  global.fetch = fakeFetch([], {status: 1, error: 'Choose a plan item.'});
  try {
    A.configure({uir: '/u?Route=', csrf: 'tok'});
    await assert.rejects(A.post('ImpPlanAjax/itemsave', {}), (e) => e.message === 'Choose a plan item.' && e.status === 1);
  } finally {
    global.fetch = saved;
  }
});
