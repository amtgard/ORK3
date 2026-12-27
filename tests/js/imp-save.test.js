const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Save = require('../../orkui/template/revised-frontend/script/imp/imp-save.js');

const DIR = path.join(__dirname, '../../orkui/template/revised-frontend');

/** Just enough of a button: classes, attributes, listeners, innerHTML and its one <span>. */
function button(html) {
  const cls = new Set(), attrs = {}, on = {};
  const b = {
    innerHTML: html, disabled: false, style: {},
    classList: {
      add: (c) => cls.add(c), remove: (c) => cls.delete(c), contains: (c) => cls.has(c),
      toggle: (c, v) => (v ? cls.add(c) : cls.delete(c))
    },
    setAttribute: (k, v) => { attrs[k] = v; }, removeAttribute: (k) => { delete attrs[k]; }, getAttribute: (k) => (k in attrs ? attrs[k] : null),
    addEventListener: (t, f) => { (on[t] = on[t] || []).push(f); },
    getBoundingClientRect: () => ({ width: 90.4 }),
    press() {
      const e = { stopped: false, preventDefault() {}, stopImmediatePropagation() { this.stopped = true; } };
      for (const f of on.click || []) { f(e); if (e.stopped) return false; }
      return true;
    },
    has: (c) => cls.has(c)
  };
  return b;
}

test('savedWords turns a Save label into what a screen reader hears', () => {
  assert.equal(Save.savedWords('Save settings'), 'Settings saved');
  assert.equal(Save.savedWords('  Save   one-color version '), 'One-color version saved');
  assert.equal(Save.savedWords('Save'), 'Saved');
  assert.equal(Save.savedWords('Merge into "hats"'), 'Saved');
  assert.equal(Save.savedWords(null), 'Saved');
});

test('a save runs spinner, check for 3 seconds, then the button is itself again', (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const html = '<i class="fas fa-floppy-disk"></i><span>Save</span>';
  const b = button(html);
  Save.dirty(b, true);
  assert.ok(b.has('kn-save-dirty'));

  Save.saving(b, true);
  assert.equal(b.disabled, true);
  assert.equal(b.getAttribute('aria-busy'), 'true');
  assert.match(b.innerHTML, /fa-spinner.*Saving…/);
  assert.equal(b.style.minWidth, '91px');

  Save.done(b, false);
  assert.match(b.innerHTML, /fa-check kn-save-icon-pop.*Saved!/);
  assert.ok(b.has('kn-save-done') && !b.has('kn-save-dirty'));
  assert.equal(b.disabled, false, 'aria-disabled, so focus stays on it');
  assert.equal(b.getAttribute('aria-disabled'), 'true');
  assert.equal(b.press(), false, 'a second press does nothing');

  t.mock.timers.tick(2999);
  assert.ok(b.has('kn-save-done'));
  t.mock.timers.tick(1);
  assert.equal(b.innerHTML, html);
  assert.ok(!b.has('kn-save-done'));
  assert.equal(b.getAttribute('aria-disabled'), null);
  assert.equal(b.style.minWidth, '');
  assert.equal(b.press(), true);
});

test('a new edit ends "Saved!" at once, so a press on unsaved work saves', (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const b = button('<span>Save</span>');
  Save.done(b, false);
  Save.dirty(b, false);
  assert.ok(b.has('kn-save-done'), 'still clean: the check stays');
  Save.dirty(b, true);
  assert.equal(b.innerHTML, '<span>Save</span>');
  assert.ok(b.has('kn-save-dirty') && !b.has('kn-save-done'));
  assert.equal(b.press(), true);
  t.mock.timers.tick(5000);
  assert.ok(b.has('kn-save-dirty'), 'the old timer is gone');
});

test('a failed save puts the button back, still green', () => {
  const b = button('<span>Save</span>');
  Save.dirty(b, true);
  Save.saving(b, true);
  Save.saving(b, false);
  assert.equal(b.innerHTML, '<span>Save</span>');
  assert.equal(b.disabled, false);
  assert.ok(b.has('kn-save-dirty'));
});

test('done resolves after the hold, for a form that closes', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  let closed = false;
  const p = Save.done(button('Save'), false).then(() => { closed = true; });
  t.mock.timers.tick(Save.HOLD_MS - 1);
  await Promise.resolve();
  assert.equal(closed, false);
  t.mock.timers.tick(1);
  await p;
  assert.equal(closed, true);
});

test('track: unsaved shows at once, saved again only after a pause', (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const b = button('<span>Save</span>'), el = button('');
  let state = 'saved';
  const check = Save.track(b, el, () => state);
  check(true);
  assert.match(el.innerHTML, /All changes saved/);
  assert.ok(!b.has('kn-save-dirty'));

  state = 'dirty'; check();
  assert.match(el.innerHTML, /Unsaved changes/);
  assert.equal(el.getAttribute('data-state'), 'dirty');
  assert.ok(b.has('kn-save-dirty'));

  // Passing through the saved words while typing doesn't flicker.
  state = 'saved'; check();
  t.mock.timers.tick(Save.CLEAN_MS - 1);
  state = 'dirty'; check();
  t.mock.timers.tick(5000);
  assert.match(el.innerHTML, /Unsaved changes/);

  state = 'saved'; check(); check();
  assert.ok(b.has('kn-save-dirty'));
  t.mock.timers.tick(Save.CLEAN_MS);
  assert.match(el.innerHTML, /All changes saved/);
  assert.ok(!b.has('kn-save-dirty'));

  state = 'new'; check();
  assert.match(el.innerHTML, /Not saved yet/);
  state = ''; check();
  assert.equal(el.innerHTML, '');
});

test('every "Save …" button in Marketing is the standard one', () => {
  const files = fs.readdirSync(DIR).filter((f) => /^Imp.*\.tpl$/.test(f)).map((f) => path.join(DIR, f))
    .concat(fs.readdirSync(path.join(DIR, 'script/imp')).map((f) => path.join(DIR, 'script/imp', f)));
  // These start something new, or hand over a file: they are not saves in place.
  const other = ['impp-conflict-copy', 'impp-dl-big-save'];
  const found = [];
  let standard = 0;
  for (const f of files) {
    const src = fs.readFileSync(f, 'utf8');
    for (const m of src.matchAll(/<button\b[^\n]*?>(?:<i [^\n]*?<\/i>)?(?:<span[^>]*>)?Save\b[^\n<]*</g)) {
      if (/imp-btn-save\b/.test(m[0])) standard++;
      else if (!other.some((id) => m[0].includes(id))) found.push(path.basename(f) + ': ' + m[0].slice(0, 160));
    }
  }
  assert.deepEqual(found, []);
  assert.ok(standard >= 12, 'found ' + standard);
});

test('Posts: everything a save stores counts as a change, the size too', () => {
  const src = fs.readFileSync(path.join(DIR, 'script/imp/imp-studio.js'), 'utf8');
  const key = /function docKey\(size\) \{ return ([^\n]*) \}/.exec(src)[1];
  for (const part of ['snapshot()', 'S.doc.size', 'idOf(S.photo)']) assert.ok(key.includes(part), part);
});

test('the check pops, and stands still under reduced motion', () => {
  const css = fs.readFileSync(path.join(DIR, 'style/imp.css'), 'utf8');
  assert.match(css, /\.kn-save-icon-pop \{[^}]*animation: kn-save-icon-pop 0\.45s cubic-bezier\(\.2, 1\.6, \.4, 1\)/);
  assert.match(css, /@media \(prefers-reduced-motion: reduce\) \{\s*\.kn-save-icon-pop \{ animation: none; \}/);
});
