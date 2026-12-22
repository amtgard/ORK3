// Review I-A: with DOMPurify missing (CDN blocked), the game page text must still be readable and no raw HTML may run.
// Runs the real battlegame-safe.js and battlegame-view.js in headless Chrome against a static fixture page; skipped when Chrome is not installed.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const SCRIPTS = path.resolve(__dirname, '../../orkui/template/default/script');
const CHROME = ['google-chrome', 'chromium', 'chromium-browser'].find((c) => spawnSync(c, ['--version']).status === 0);

// What the server sends: Parsedown safe-mode output, plus hostile markup as if the server had failed, to prove the fallback is a second guard.
const HOSTILE = '<p>Rules: <strong>hold the line</strong> and <em>smile</em></p><ul><li>item one</li></ul>'
  + '<script>document.title="pwned-script"</script><img src="x" onerror="document.title=\'pwned-img\'">'
  + '<p onclick="document.title=\'pwned-click\'">click <a href="javascript:document.title=\'pwned-js\'" onmouseover="1">bad link</a> '
  + '<a href="https://example.org/ok">good link</a></p><iframe src="https://example.org/x"></iframe><style>body{display:none}</style>';

function page(withBlockedCdn, withVendored) {
  const cfg = { game: { id: 1, html: { rules: HOSTILE, variants: { 5: '<p>Variant <b>text</b></p>' } } } };
  return '<!doctype html><html><head><meta charset="utf-8"><title>fixture</title></head><body>'
    + '<div class="bgl-md" data-md="rules"></div><div class="bgl-md" data-md-variant="5"></div>'
    + '<script>window.BglConfig = ' + JSON.stringify(cfg).replace(/</g, '\\u003c') + ';</script>'
    + (withBlockedCdn ? '<script src="http://127.0.0.1:9/purify.min.js"></script>' : '')
    + (withVendored ? '<script src="file://' + SCRIPTS + '/js/dompurify/purify.min.js"></script>' : '')
    + '<script src="file://' + SCRIPTS + '/battlegame-safe.js"></script>'
    + '<script src="file://' + SCRIPTS + '/battlegame-view.js"></script></body></html>';
}

function dom(html) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'bgl-safe-'));
  try {
    const file = path.join(dir, 'p.html');
    fs.writeFileSync(file, html);
    const r = spawnSync(CHROME, ['--headless=new', '--no-sandbox', '--disable-gpu', '--allow-file-access-from-files',
      '--virtual-time-budget=4000', '--user-data-dir=' + path.join(dir, 'profile'), '--dump-dom', 'file://' + file], { encoding: 'utf8', timeout: 60000 });
    assert.equal(r.status, 0, r.stderr);
    return r.stdout;
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

for (const blocked of [false, true]) {
  test('no DOMPurify: rules and variants stay readable and no raw HTML runs (' + (blocked ? 'CDN request fails' : 'no script tag') + ')', { skip: !CHROME && 'Chrome not installed' }, () => {
    const full = dom(page(blocked));
    const out = full.slice(0, full.indexOf('<script>window.BglConfig'));   // the rendered containers, not the config blob
    assert.match(out, /Rules: <strong>hold the line<\/strong> and <em>smile<\/em>/);
    assert.match(out, /<li>item one<\/li>/);
    assert.match(out, /Variant <b>text<\/b>/);
    assert.match(out, /<a href="https:\/\/example\.org\/ok" rel="noopener nofollow noreferrer ugc">good link<\/a>/);
    assert.match(out, /bad link/);
    assert.match(full, /<title>fixture<\/title>/, 'no injected script, handler or javascript: link ran');
    assert.doesNotMatch(out, /<script>document\.title|onerror|onclick|onmouseover|javascript:|<iframe|<img|<style>body/);
  });
}

// Phase 11: with the vendored DOMPurify 3.5.1 loaded for real, the same hostile markup is cleaned and the text stays readable.
test('vendored DOMPurify loaded: rules stay readable and no raw HTML runs', { skip: !CHROME && 'Chrome not installed' }, () => {
  const full = dom(page(false, true));
  const out = full.slice(0, full.indexOf('<script>window.BglConfig'));
  assert.match(out, /Rules: <strong>hold the line<\/strong> and <em>smile<\/em>/);
  assert.match(out, /<li>item one<\/li>/);
  assert.match(out, /good link/);
  assert.match(full, /<title>fixture<\/title>/, 'no injected script, handler or javascript: link ran');
  assert.doesNotMatch(out, /<script>document\.title|onerror|onclick|onmouseover|javascript:|<iframe/);   // DOMPurify keeps an inert img and style; it drops handlers, scripts, iframes and javascript: links
});
