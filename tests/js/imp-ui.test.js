const test = require('node:test');
const assert = require('node:assert/strict');
const Ui = require('../../orkui/template/revised-frontend/script/imp/imp-ui.js');

function button(html, classes) {
  const attrs = {};
  return {
    innerHTML: html, disabled: false,
    classList: { contains: (c) => (classes || []).includes(c) },
    setAttribute: (k, v) => { attrs[k] = v; }, getAttribute: (k) => attrs[k],
    hasAttribute: (k) => k in attrs, removeAttribute: (k) => { delete attrs[k]; }
  };
}

test('esc: every character that ends a text or an attribute', () => {
  assert.equal(Ui.esc('<a href="x" id=\'y\'>&'), '&lt;a href=&quot;x&quot; id=&#39;y&#39;&gt;&amp;');
  assert.equal(Ui.esc(null), '');
  assert.equal(Ui.esc(0), '0');
});

test('niceDate: a stored date and time as a plain date', () => {
  assert.equal(Ui.niceDate('2026-12-07 23:59:59'), 'Dec 7, 2026');
  assert.equal(Ui.niceDate(''), '');
});

test('say: the icon follows the box, and no text hides it', () => {
  const box = Object.assign(button('', ['imp-msg-error']), { hidden: true });
  Ui.say(box, 'A < B');
  assert.equal(box.hidden, false);
  assert.match(box.innerHTML, /fa-circle-exclamation.*<span>A &lt; B<\/span>/);
  Ui.say(box, '');
  assert.deepEqual([box.hidden, box.innerHTML], [true, '']);
});

test('busy: the label while it runs, then the button as it was', () => {
  const b = button('<span>Remove</span>');
  Ui.busy(b, true, 'Removing…');
  assert.equal(b.disabled, true);
  assert.match(b.innerHTML, /fa-spinner.*<span>Removing…<\/span>/);
  Ui.busy(b, false);
  assert.deepEqual([b.disabled, b.innerHTML], [false, '<span>Remove</span>']);
  const icon = button('', ['imp-btn-icon-desk']);
  Ui.busy(icon, true, 'Copying…');
  assert.match(icon.innerHTML, /<span class="imp-btn-label">Copying…/);
});
