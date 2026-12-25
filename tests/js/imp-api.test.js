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

// ---------------------------------------------------------------------------
// imp-shell.js leave guard. These tests sit here because this is the T14 node
// test file; they load imp-shell.js (staysInPage export) and run the browser
// IIFE in a vm with a fake DOM to drive the delegated guard listener.
// ---------------------------------------------------------------------------

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const SHELL_PATH = path.join(__dirname, '../../orkui/template/revised-frontend/script/imp/imp-shell.js');
const CORE_PATH = path.join(__dirname, '../../orkui/template/revised-frontend/script/imp/imp-shell-core.js');
const Shell = require(SHELL_PATH);

const STUDIO = 'http://ork.test/orkui/index.php?Route=Imp/studio/p5&plan=12&size=story';

test('staysInPage: only a #fragment of the exact URL in view stays in the page', () => {
  assert.equal(Shell.staysInPage('#top', STUDIO), true);
  assert.equal(Shell.staysInPage('index.php?Route=Imp/studio/p5&plan=12&size=story#a', STUDIO), true);
  // The current module's landing route drops the plan context: it reloads.
  assert.equal(Shell.staysInPage('index.php?Route=Imp/studio/p5', STUDIO), false);
  // Even the exact URL in view reloads the page when it has no fragment.
  assert.equal(Shell.staysInPage('index.php?Route=Imp/studio/p5&plan=12&size=story', STUDIO), false);
  assert.equal(Shell.staysInPage('', STUDIO), false);
  assert.equal(Shell.staysInPage(null, STUDIO), false);
});

function fakeEl(extra) {
  const listeners = {};
  return Object.assign({
    hidden: true,
    textContent: '',
    focused: 0,
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
    fire(type, ev) { (listeners[type] || []).forEach((fn) => fn(ev)); },
    focus() { this.focused++; },
    setAttribute() {}, removeAttribute() {}, hasAttribute() { return false; },
    contains() { return false; },
    classList: {add() {}},
  }, extra || {});
}

function bootShell(pageUrl) {
  const els = {
    'imp-shell-data': fakeEl({textContent: JSON.stringify({
      uir: 'index.php?Route=', csrf: 't', scope: {token: 'p5', name: 'Park', role: 'member', isAdmin: false},
      module: {key: 'library', label: 'Photo Library'}, page: 'upload', urls: {}, help: {doc: 'imp'},
    })}),
    'imp-leave': fakeEl(), 'imp-leave-text': fakeEl(), 'imp-leave-stay': fakeEl(), 'imp-leave-go': fakeEl(),
  };
  const rootEl = fakeEl();
  const timers = [];
  const assigned = [];
  const win = {
    console,
    URL,
    Promise,
    setTimeout(fn) { timers.push(fn); return timers.length; },
    clearTimeout() {},
    addEventListener() {},
    location: {href: pageUrl, assign(u) { assigned.push(u); }},
    document: {
      getElementById: (id) => els[id] || null,
      querySelector: (sel) => (sel === '.imp-root' ? rootEl : null),
      querySelectorAll: () => [],
      addEventListener() {},
      documentElement: {style: {}},
      body: {},
      activeElement: null,
    },
  };
  win.window = win;
  vm.createContext(win);
  vm.runInContext(fs.readFileSync(CORE_PATH, 'utf8'), win);
  vm.runInContext(fs.readFileSync(SHELL_PATH, 'utf8'), win);
  return {win, els, rootEl, timers, assigned};
}

function guardedLink(href, attrs) {
  const a = {
    href: new URL(href, 'http://ork.test/orkui/').href,
    getAttribute: (n) => (n === 'href' ? href : (attrs && n in attrs ? attrs[n] : null)),
    hasAttribute: (n) => !!(attrs && n in attrs),
    closest: () => a,
  };
  return a;
}

function click(rootEl, a) {
  const ev = {target: a, button: 0, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }};
  rootEl.fire('click', ev);
  return ev;
}

const tick = () => new Promise((r) => setImmediate(r));

test('a dirty page: the current module\'s nav link to another page is guarded', async () => {
  const s = bootShell('http://ork.test/orkui/index.php?Route=Imp/upload/p5');
  s.win.ImpShell.registerDirty('upload', () => true);
  const a = guardedLink('index.php?Route=Imp/index/p5', {'aria-current': 'page'});
  const ev = click(s.rootEl, a);
  assert.equal(ev.defaultPrevented, true);
  assert.equal(s.els['imp-leave'].hidden, false);
  s.els['imp-leave-go'].fire('click', {});
  await tick();
  assert.deepEqual(s.assigned, [a.href]);
});

test('a dirty studio opened from a plan: the highlighted Image Studio item is guarded; Stay keeps the page', async () => {
  const s = bootShell(STUDIO);
  s.win.ImpShell.registerDirty('post', () => true);
  const ev = click(s.rootEl, guardedLink('index.php?Route=Imp/studio/p5', {'aria-current': 'page'}));
  assert.equal(ev.defaultPrevented, true);
  s.els['imp-leave-stay'].fire('click', {});
  await tick();
  assert.deepEqual(s.assigned, []);
  assert.equal(s.els['imp-leave'].hidden, true);
});

test('a clean page, a #fragment link and a page-handled click are never guarded', () => {
  const s = bootShell(STUDIO);
  assert.equal(click(s.rootEl, guardedLink('index.php?Route=Imp/index/p5')).defaultPrevented, false);
  s.win.ImpShell.registerDirty('post', () => true);
  assert.equal(click(s.rootEl, guardedLink('index.php?Route=Imp/studio/p5&plan=12&size=story#x')).defaultPrevented, false);
  const handled = {target: guardedLink('index.php?Route=Imp/index/p5'), button: 0, defaultPrevented: true, preventDefault() {}};
  s.rootEl.fire('click', handled);
  assert.equal(s.els['imp-leave'].hidden, true);
});

test('go() on a clean page does not disarm the guard; Leave disarms it only until the timer', async () => {
  const s = bootShell(STUDIO);
  s.win.ImpShell.go('index.php?Route=ImpPrint/pdf/p5');   // a download: the page stays
  await tick();
  assert.equal(s.assigned.length, 1);
  const dirty = {on: true};
  s.win.ImpShell.registerDirty('post', () => dirty.on);
  assert.equal(click(s.rootEl, guardedLink('index.php?Route=Imp/index/p5')).defaultPrevented, true);
  s.els['imp-leave-go'].fire('click', {});
  await tick();
  // While unloading, a second click is let through without asking.
  assert.equal(click(s.rootEl, guardedLink('index.php?Route=Imp/index/p5')).defaultPrevented, false);
  // The page never unloaded: the timer re-arms the guard.
  s.timers.forEach((fn) => fn());
  assert.equal(click(s.rootEl, guardedLink('index.php?Route=Imp/index/p5')).defaultPrevented, true);
});
