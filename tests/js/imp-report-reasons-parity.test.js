// The report reasons are written out in three page scripts and in PHP. The
// scripts export nothing, so this reads all of them as text.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', '..');
const lib = f => fs.readFileSync(path.join(root, 'system', 'lib', 'ork3', f), 'utf8');
const script = f => fs.readFileSync(path.join(root, 'orkui', 'template', 'revised-frontend', 'script', 'imp', f), 'utf8');

/** The source between `head` and `tail`. */
function block(src, head, tail) {
  const from = src.indexOf(head);
  assert.notEqual(from, -1, head + ' not found');
  const to = src.indexOf(tail, from + head.length);
  assert.notEqual(to, -1, head + ' has no end');
  return src.slice(from + head.length, to);
}
const STR = `('[^'\\n]*'|"[^"\\n]*")`;
const bare = s => s.slice(1, -1);
const strings = src => Array.from(src.matchAll(new RegExp(STR, 'g')), m => bare(m[1]));
/** [key, label] rows. */
const pairs = (src, re) => Array.from(src.matchAll(new RegExp(re, 'g')), m => [m[1], bare(m[2])]);

const takedown = lib('class.ImpTakedown.php');
const keys = strings(block(takedown, 'const REASONS = [', ']'));
const hides = strings(block(takedown, 'const HIDE_REASONS = [', ']'));
const labels = pairs(block(lib('class.ImpSuite.php'), 'const REASON_LABELS = [', '\n    ];'), `'(\\w+)'\\s*=>\\s*${STR}`);
const libraryRows = block(script('imp-library.js'), 'var REASONS = [', '\n    ];');
const library = pairs(libraryRows, `\\['(\\w+)',\\s*${STR}`);
const adminSrc = script('imp-admin.js');
const admin = pairs(block(adminSrc, 'var REASONS = {', '\n    };'), `(\\w+):\\s*${STR}`);
const myphotos = pairs(block(script('imp-myphotos.js'), 'var REASONS = [', '\n    ];'), `\\['(\\w+)',\\s*${STR}`);

test('every list of report reasons has the keys of ImpTakedown::REASONS', () => {
  assert.equal(keys.length, 5);
  for (const [name, rows] of Object.entries({ labels, library, admin, myphotos })) {
    assert.deepEqual(rows.map(r => r[0]), keys, name);
  }
});
// My photos words its reasons for the person in the photo, so only its keys are compared.
test('the library and the approvals page use the words of ImpSuite::REASON_LABELS', () => {
  assert.deepEqual(library, labels);
  assert.deepEqual(admin, labels);
});
test('the reasons that hide a photo at once are ImpTakedown::HIDE_REASONS', () => {
  assert.equal(hides.length, 3);
  const flagged = Array.from(libraryRows.matchAll(/\['(\w+)',.*,\s*true\]/g), m => m[1]);
  assert.deepEqual(flagged.sort(), hides.slice().sort());
  assert.deepEqual(strings(block(adminSrc, 'var HIDE_REASONS = [', ']')).sort(), hides.slice().sort());
});
