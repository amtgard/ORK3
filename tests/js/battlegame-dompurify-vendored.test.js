// DOMPurify 3.5.1 is vendored (no CDN): the file is the pinned release byte for byte, and the battle game pages load it with that integrity.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');

const ROOT = path.resolve(__dirname, '../..');
const DIR = path.join(ROOT, 'orkui/template/default/script/js/dompurify');
const SHA256 = 'a13be6d8a4a810f42894a3112b219d642e403146100afee22d923a0ae9476d64';
const SRI = 'sha384-0wW2WsM7JTc/TTsxe+kNSzU+dvZH64ADzDeTAofsegjyZ0zHFqR13c2PNlRYidAV';

test('purify.min.js is the pinned 3.5.1 release', () => {
  const buf = fs.readFileSync(path.join(DIR, 'purify.min.js'));
  assert.equal(buf.length, 31296);
  assert.equal(crypto.createHash('sha256').update(buf).digest('hex'), SHA256);
  assert.equal('sha384-' + crypto.createHash('sha384').update(buf).digest('base64'), SRI);
  assert.match(buf.toString('utf8').slice(0, 120), /DOMPurify 3\.5\.1/);
});

test('licences and a README with the hashes travel with it', () => {
  for (const f of ['LICENSE', 'LICENSE-MPL', 'README.md']) assert.ok(fs.statSync(path.join(DIR, f)).size > 100, f);
  const readme = fs.readFileSync(path.join(DIR, 'README.md'), 'utf8');
  assert.ok(readme.includes(SHA256) && readme.includes(SRI));
});

for (const tpl of ['BattleGame_edit.tpl', 'BattleGame_game.tpl']) {
  test(tpl + ' loads the vendored file with its integrity and no CDN', () => {
    const src = fs.readFileSync(path.join(ROOT, 'orkui/template/default', tpl), 'utf8');
    assert.match(src, /default\/script\/js\/dompurify\/purify\.min\.js\?v=/);
    assert.ok(src.includes('integrity="' + SRI + '"'));
    assert.doesNotMatch(src, /cdnjs\.cloudflare\.com|jsdelivr|unpkg/);
  });
}
