// The in-app documentation (orkdoc-data.js) is one big data file that the rest of the
// site points into: help buttons call orkDocOpen('<article id>'), and articles link to
// each other. Nothing else checks those ids, and a wrong one fails quietly (the viewer
// falls back to its welcome page). These tests fail the build instead.
//
//     node --test tests/js/orkdoc-links.test.js
//
// No browser and no dependencies: the data file is evaluated in an empty sandbox.

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '..', '..');
const DATA_FILE = path.join(ROOT, 'orkui/template/default/script/orkdoc-data.js');
const AUDIENCES = ['player', 'officer', 'admin'];

function load() {
  const sandbox = { window: {} };
  vm.createContext(sandbox);
  vm.runInContext(fs.readFileSync(DATA_FILE, 'utf8'), sandbox, { filename: DATA_FILE });
  return { data: sandbox.window.ORKDOC_DATA, tasks: sandbox.window.ORKDOC_TASKS };
}

const { data, tasks } = load();
const sections = (data && data.sections) || [];
const articles = new Map();
const duplicates = [];
for (const s of sections) {
  for (const a of s.articles || []) {
    if (articles.has(a.id)) duplicates.push(a.id);
    articles.set(a.id, a);
  }
}

// The viewer gives every <h3> an id: its own id attribute if it has one, else a slug of
// its text (orkdoc.js slug(): lowercase, accents dropped, runs of non [a-z0-9] -> "-").
// Entities are treated as separators, which matches for every entity that is not a letter.
function slug(text) {
  return String(text).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'section';
}
function anchorsOf(article) {
  const out = new Set();
  const used = {};
  for (const m of String(article.body || '').matchAll(/<h3([^>]*)>([\s\S]*?)<\/h3>/g)) {
    const own = /\bid="([^"]+)"/.exec(m[1]);
    let id = own ? own[1] : '';
    if (!id || used[id]) {
      const base = slug(m[2].replace(/<[^>]*>/g, '').replace(/&#?[a-z0-9]+;/gi, ' '));
      let n = 2;
      id = base;
      while (used[id]) id = base + '-' + (n++);
    }
    used[id] = 1;
    out.add(id);
  }
  return out;
}
function checkTarget(problems, where, id, anchor) {
  const a = articles.get(id);
  if (!a) { problems.push(`${where}: no article with id "${id}"`); return; }
  if (anchor && !anchorsOf(a).has(anchor)) problems.push(`${where}: article "${id}" has no heading "${anchor}"`);
}
function report(problems) {
  assert.equal(problems.length, 0, '\n  ' + problems.join('\n  ') + '\n');
}

function sourceFiles(dir, out = []) {
  for (const f of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, f.name);
    if (f.isDirectory()) {
      if (f.name === 'node_modules' || f.name === 'development-bundle') continue;
      sourceFiles(p, out);
    } else if (/\.(tpl|theme|php|js)$/.test(f.name) && p !== DATA_FILE && !/\.min\.js$/.test(f.name)) {
      out.push(p);
    }
  }
  return out;
}

test('the data file defines ORKDOC_DATA.sections and ORKDOC_TASKS', () => {
  assert.ok(Array.isArray(sections) && sections.length > 0, 'ORKDOC_DATA.sections is missing or empty');
  assert.ok(Array.isArray(tasks), 'ORKDOC_TASKS is missing');
});

test('every section and article has what the viewer needs', () => {
  const problems = [];
  const sectionIds = new Set();
  for (const s of sections) {
    if (!s.id || !s.title) problems.push(`a section is missing its id or title (${s.id || s.title || '?'})`);
    if (sectionIds.has(s.id)) problems.push(`section id "${s.id}" is used twice`);
    sectionIds.add(s.id);
    if (!Array.isArray(s.articles) || !s.articles.length) problems.push(`section "${s.id}" has no articles`);
    for (const a of s.articles || []) {
      if (!a.id || !/^[a-z0-9-]+$/.test(a.id)) problems.push(`article id "${a.id}" must be lowercase letters, digits and dashes`);
      if (!a.title) problems.push(`article "${a.id}" has no title`);
      if (!String(a.body || '').trim()) problems.push(`article "${a.id}" has no body`);
      if (a.audience && !AUDIENCES.includes(a.audience)) problems.push(`article "${a.id}": audience "${a.audience}" is not one of ${AUDIENCES.join(', ')}`);
      if (a.since && !/^\d+\.\d+\.\d+$/.test(a.since)) problems.push(`article "${a.id}": since "${a.since}" is not a version like 3.5.9`);
      if (/<script|javascript:|\son[a-z]+\s*=/i.test(a.body || '')) problems.push(`article "${a.id}": body contains script or an inline event handler`);
    }
  }
  for (const id of duplicates) problems.push(`article id "${id}" is used twice`);
  report(problems);
});

test('links between articles point at articles that exist', () => {
  const problems = [];
  for (const [id, a] of articles) {
    for (const r of a.related || []) checkTarget(problems, `"${id}" related`, r);
    const body = String(a.body || '');
    for (const m of body.matchAll(/data-doc="([^"]+)"/g)) checkTarget(problems, `"${id}" data-doc`, m[1]);
    for (const m of body.matchAll(/href="#help\/([^"\/]+)(?:\/([^"\/]+))?"/g)) {
      checkTarget(problems, `"${id}" link`, decodeURIComponent(m[1]), m[2] ? decodeURIComponent(m[2]) : null);
    }
  }
  report(problems);
});

test('every task on the welcome screen points at an article that exists', () => {
  const problems = [];
  for (const t of tasks || []) {
    if (!t.label) problems.push(`a task for "${t.article}" has no label`);
    if (t.audience && !AUDIENCES.includes(t.audience)) problems.push(`task "${t.label}": audience "${t.audience}" is not one of ${AUDIENCES.join(', ')}`);
    checkTarget(problems, `task "${t.label}"`, t.article, t.anchor);
  }
  report(problems);
});

test('every help button and orkDocOpen() call in the site points at an article that exists', () => {
  const problems = [];
  let calls = 0;
  for (const file of sourceFiles(path.join(ROOT, 'orkui'))) {
    const text = fs.readFileSync(file, 'utf8');
    const rel = path.relative(ROOT, file);
    for (const m of text.matchAll(/orkDocOpen\(\s*'([^']+)'(?:\s*,\s*'([^']+)')?\s*\)/g)) {
      calls++;
      checkTarget(problems, rel, m[1], m[2]);
    }
    for (const m of text.matchAll(/href=["']#help\/([a-z0-9-]+)(?:\/([a-z0-9-]+))?["']/g)) {
      calls++;
      checkTarget(problems, rel, m[1], m[2]);
    }
  }
  assert.ok(calls > 0, 'found no orkDocOpen() calls at all: has the help button markup changed?');
  report(problems);
});
