const test = require('node:test');
const assert = require('node:assert/strict');

global.window = {};
require('../../orkui/template/revised-frontend/script/imp/imp-file.js');
const { markLoader } = window.ImpFile;

/** A loader over fake pictures: finish(url, ok) settles the oldest load of url. */
function rig(fallback) {
  const waiting = [], asked = [], seen = [], clock = { t: 0 };
  const loader = markLoader({
    fallback, now: () => clock.t,
    load: url => { asked.push(url); return new Promise((ok, no) => waiting.push({ url, ok, no })); },
    onLoad: (img, state, url) => seen.push([img, state, url])
  });
  async function finish(url, ok) {
    const w = waiting.splice(waiting.findIndex(x => x.url === url), 1)[0];
    if (ok) w.ok('img:' + url); else w.no(new Error('image'));
    await new Promise(setImmediate);
  }
  return { loader, asked, seen, clock, finish };
}

test('settled waits for the mark asked for last, and an older one never lands', async () => {
  const r = rig('phoenix');
  r.loader.want('a');
  let done = false;
  const s = r.loader.settled().then(() => { done = true; });
  r.loader.want('b');
  await r.finish('a', true);
  assert.equal(done, false);
  assert.deepEqual(r.seen, []);
  await r.finish('b', true);
  await s;
  assert.deepEqual(r.seen, [['img:b', 'ok', 'b']]);
});

test('a failed mark shows the fallback, then is tried again when forced or after a while', async () => {
  const r = rig('phoenix');
  r.loader.want('a');
  await r.finish('a', false);
  await r.finish('phoenix', true);
  assert.deepEqual(r.seen.pop(), ['img:phoenix', 'fallback', 'a']);
  r.loader.want('a');                                   // straight away: no new request
  assert.deepEqual(r.asked, ['a', 'phoenix']);
  r.clock.t = 10000;
  r.loader.want('a');
  r.loader.want('a', true);                             // one is already under way
  assert.deepEqual(r.asked, ['a', 'phoenix', 'a']);
  await r.finish('a', true);
  assert.deepEqual(r.seen.pop(), ['img:a', 'ok', 'a']);
  r.loader.want('a', true);                             // loaded: nothing to retry
  assert.equal(r.asked.length, 3);
});

test('nothing loads: missing, no rejection, and force tries again', async () => {
  const r = rig('phoenix');
  const p = r.loader.want('phoenix');
  await r.finish('phoenix', false);
  await p;
  assert.equal(r.loader.state(), 'missing');
  assert.deepEqual(r.seen, [[null, 'missing', 'phoenix']]);
  assert.deepEqual(r.asked, ['phoenix']);               // the fallback is the mark itself: asked once
  r.loader.want('phoenix', true);
  await r.finish('phoenix', true);
  assert.equal(r.loader.state(), 'ok');
});

test('no url is no mark, and not a failure', async () => {
  const r = rig('');
  await r.loader.want('');
  assert.deepEqual(r.seen, [[null, 'ok', '']]);
  assert.deepEqual(r.asked, []);
});
