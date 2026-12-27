const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-press-core.js');

test('precheckFile: boundaries and refused kinds', () => {
  assert.equal(P.precheckFile('kit.pdf', 8388608).ok, true);   assert.equal(P.precheckFile('kit.pdf', 8388609).ok, false);
  assert.equal(P.precheckFile('poster.png', 5242881).ok, false);  assert.equal(P.precheckFile('poster.png', 5242880).family, 'graphic');
  for (const n of ['a.zip', 'a.svg', 'a.docm', 'a.exe']) assert.equal(P.precheckFile(n, 10).ok, false, n);
});

test('precheckFile: each accepted extension and its family', () => {
  for (const n of ['a.pdf', 'a.docx', 'a.odt', 'A.PDF']) {
    const r = P.precheckFile(n, 1000);
    assert.equal(r.ok, true, n); assert.equal(r.family, 'document', n); assert.equal(r.error, '', n);
  }
  for (const n of ['a.png', 'a.jpg', 'a.jpeg', 'a.webp', 'B.JPG']) {
    const r = P.precheckFile(n, 1000);
    assert.equal(r.ok, true, n); assert.equal(r.family, 'graphic', n);
  }
  assert.equal(P.precheckFile('a.docx', 8388608).ok, true);
  assert.equal(P.precheckFile('a.odt', 8388609).ok, false);
  assert.equal(P.precheckFile('a.webp', 5242881).ok, false);
});

test('precheckFile: messages match the server', () => {
  assert.equal(P.precheckFile('kit.pdf', 8388609).error, "8 MB is the limit. Export the PDF at 'smallest file size' or 'standard'.");
  assert.equal(P.precheckFile('letter.docx', 8388609).error, '8 MB is the limit. Save a smaller copy and try again.');
  assert.equal(P.precheckFile('poster.png', 5242881).error, '5 MB is the limit for images. Save a smaller copy and try again.');
  assert.equal(P.precheckFile('files.zip', 10).error, "That's a .zip. Upload the files inside it one at a time.");
  assert.equal(P.precheckFile('logo.svg', 10).error, "SVG files can't be uploaded here. Export a PNG instead.");
  const macros = 'That document contains macros. Save it as a plain .docx or .odt (no macros) and try again.';
  assert.equal(P.precheckFile('letter.docm', 10).error, macros);
  assert.equal(P.precheckFile('letter.dotm', 10).error, macros);
  const unknown = "That file type can't be uploaded. Use PDF, DOCX, ODT, PNG, JPEG or WebP.";
  assert.equal(P.precheckFile('a.exe', 10).error, unknown);
  assert.equal(P.precheckFile('noext', 10).error, unknown);
  assert.equal(P.precheckFile('a.exe', 10).family, '');
  assert.equal(P.precheckFile('kit.pdf', 0).error, "That file couldn't be read.");
});

test('formatBytes', () => {
  assert.equal(P.formatBytes(0), '0 bytes');
  assert.equal(P.formatBytes(1), '1 byte');
  assert.equal(P.formatBytes(812), '812 bytes');
  assert.equal(P.formatBytes(812 * 1024), '812 KB');
  assert.equal(P.formatBytes(2.4 * 1024 * 1024), '2.4 MB');
  assert.equal(P.formatBytes(8388608), '8 MB');
  assert.equal(P.formatBytes(250 * 1024 * 1024), '250 MB');
  assert.equal(P.formatBytes(1536 * 1024 * 1024), '1.5 GB');
});
