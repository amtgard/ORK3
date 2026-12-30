'use strict';
var test = require('node:test');
var assert = require('node:assert');
var fs = require('node:fs');
var path = require('node:path');
var C = require('../../bin/check-css-colors.js');

var ROOT = path.join(__dirname, '..', '..');
var catalogJson = JSON.parse(fs.readFileSync(path.join(ROOT, C.CATALOG), 'utf8'));

function colors(css) { return C.scanCss(css).map(function (h) { return h.color; }); }
function file(text, name) { return [{ file: C.SCOPE + '/' + (name || 'a.css'), text: text }]; }
function newIn(before, after, name) {
  return C.added(file(before, name), file(after, name), C.compileCatalog(catalogJson)).map(function (h) { return h.color; });
}

test('finds hex, functional and named colours and normalises them', function () {
  assert.deepStrictEqual(colors('.a{color:#FFF;background:rgb(1, 2, 3);border:1px solid red}'), ['#ffffff', 'rgb(1,2,3)', 'red']);
  assert.deepStrictEqual(colors('.a{color:white}'), ['#ffffff']);
});

test('ignores variables, fallbacks, definitions, urls and plain shadows', function () {
  assert.deepStrictEqual(colors('.a{--x:#123456;color:var(--ork-text, #2d3748);background:url("a#fff.png") no-repeat;box-shadow:0 1px 2px rgba(0, 0, 0, .3)}'), []);
  assert.deepStrictEqual(colors('.a{color:hsl(var(--kn-hue), 45%, 29%);white-space:nowrap}'), []);
});

test('ignores print rules and comments, and still reads what follows', function () {
  assert.deepStrictEqual(colors('@media print{.a{color:#000}} /* #111 {;} */ @media (max-width:1px){.b{color:#222222}}'), ['#222222']);
});

test('color-ok needs a reason, and covers a line or a rule', function () {
  assert.deepStrictEqual(colors('.a{\ncolor:#111111; /* color-ok: brand blue */\nbackground:#222222;\n}'), ['#222222']);
  assert.deepStrictEqual(colors('.a { /* color-ok: map key */\ncolor:#111111;\n}'), []);
  assert.deepStrictEqual(colors('.a{\ncolor:#111111; /* color-ok: */\n}'), ['#111111']);
});

test('reports the right line in a template, with PHP inside the block', function () {
  var hits = C.scanFile('a.tpl', '<?php\n$x = 1;\n?>\n<style>\n.a { width: <?= $x ?>px;\n  color: #123456; }\n</style>\n<b style="color:#abcdef">x</b>');
  assert.deepStrictEqual(hits.map(function (h) { return [h.line, h.color]; }), [[6, '#123456'], [8, '#abcdef']]);
});

test('existing colours pass; added and changed ones do not', function () {
  assert.deepStrictEqual(newIn('.a{color:#111111}', '.b{margin:0}\n.a { color: #111111; }'), []);
  assert.deepStrictEqual(newIn('.a,.b{color:#111111}', '.b{color:#111111}'), []);
  assert.deepStrictEqual(newIn('.a{color:#111111}', '.a{color:#222222}'), ['#222222']);
  assert.deepStrictEqual(newIn('.a{color:#111111}', '.a{color:#111111}.c{color:#111111}'), ['#111111']);
});

test('inline styles are compared by count', function () {
  var one = '<i style="color:#111111"></i>';
  assert.deepStrictEqual(newIn(one, '<p></p>' + one, 'a.tpl'), []);
  assert.deepStrictEqual(newIn(one, one + one, 'a.tpl'), ['#111111']);
});

test('intentional colours may change, but only in the listed rules', function () {
  var f = 'revised-frontend/style/rank-pill.css';
  assert.deepStrictEqual(newIn('', '.ladder-rank[data-lvl="1"]{color:#123456}', f), []);
  assert.deepStrictEqual(newIn('', '.something-else{color:#123456}', f), ['#123456']);
});

test('undefined --ork-* variables are found, script-defined ones are not', function () {
  var found = C.undefinedVars(file(':root{--ork-a:1px}.x{color:var(--ork-a);margin:var(--ork-b, 1px);padding:var(--ork-c)}')
    .concat(file("el.style.setProperty('--ork-c', x);", 'a.js')));
  assert.deepStrictEqual(found.map(function (r) { return r.name; }), ['--ork-b']);
});

test('every catalogue entry still matches a rule or an inline colour in every file it lists', function () {
  C.compileCatalog(catalogJson).forEach(function (e) {
    assert.ok(e.name && e.meaning && e.group, e.id + ' needs a name, meaning and group');
    e.files.forEach(function (f) {
      assert.ok(fs.existsSync(path.join(ROOT, f)), e.id + ': ' + f + ' does not exist');
      if (e.wholeFile) return;
      var text = fs.readFileSync(path.join(ROOT, f), 'utf8');
      var hit = C.scanFile(f, text).some(function (h) {
        // An inline colour is matched by its element's classes, as the checker does.
        return h.selectors.concat(h.el || []).some(function (s) { return e.res.some(function (re) { return re.test(s); }); });
      });
      assert.ok(hit, e.id + ' matches nothing in ' + f + ': update or remove the entry');
    });
  });
});

test('the table in the doc matches the catalogue', function () {
  var doc = fs.readFileSync(path.join(ROOT, C.DOC), 'utf8');
  assert.strictEqual(doc.split(C.DOC_MARK)[1].trim(), C.catalogTable(catalogJson).trim(),
    'run: node bin/check-css-colors.js --write-docs');
});

test('an inline colour is matched to the catalogue by its element class, or by a color-ok note', () => {
  const swatch = '<div class="pn-color-swatch" style="background:#123456"></div>';
  const cat = C.compileCatalog({ entries: [{ files: ['a.tpl'], selectors: ['\\.pn-color-swatch\\b'] }] });
  const file = 'orkui/template/a.tpl';
  assert.strictEqual(C.added([], [{ file, text: swatch }], cat).length, 0);
  assert.strictEqual(C.added([], [{ file, text: swatch.replace('pn-color-swatch', 'other') }], cat).length, 1);
  assert.strictEqual(C.scanFile(file, '<b style="color:#123456"><?php /* color-ok: sample */ ?></b>').length, 0);
});
