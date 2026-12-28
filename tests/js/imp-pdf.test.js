const test = require('node:test');
const assert = require('node:assert/strict');
const zlib = require('node:zlib');
const ImpPdf = require('../../orkui/template/revised-frontend/script/imp/imp-pdf.js');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const D = new Date(Date.UTC(2026, 11, 7));
const text = (b) => Buffer.from(b).toString('latin1');

// A stand-in JPEG: SOI, a few bytes (including 0x00 and high bytes), EOI.
const JPEG = new Uint8Array([0xFF, 0xD8, 0xFF, 0xE0, 0x00, 0x10, 0x4A, 0x46, 0x49, 0x46, 0x00, 0x80, 0xFE, 0xFF, 0xD9]);

function onePagePdf() {
  const pdf = ImpPdf.create({ title: 'Flyer', author: 'Park', subject: 'Photo: Ann', keywords: 'Amtgard', creator: 'ORK Print Studio', date: D });
  const img = pdf.image({ kind: 'jpeg', bytes: JPEG, w: 40, h: 30 });
  const page = pdf.page({ w: 612, h: 792, trimBox: null, bleedBox: null });
  page.draw(img, 36, 36, 540, 405);
  return pdf.bytes();
}

// [[objectNumber, byteOffset], ...] for every in-use xref entry.
function xrefEntries(s) {
  const at = s.lastIndexOf('\nxref\n') + 6;
  const m = /^0 (\d+)\n/.exec(s.slice(at));
  const n = Number(m[1]);
  const out = [];
  let p = at + m[0].length;
  for (let i = 0; i < n; i++) {
    const line = s.slice(p, p + 20);
    assert.match(line, /^\d{10} \d{5} [nf] \n$/, 'xref line ' + i + ' is 20 bytes');
    if (line[17] === 'n') out.push([i, Number(line.slice(0, 10))]);
    p += 20;
  }
  return out;
}

// The text of object n, from "n 0 obj" to its "endobj".
function obj(s, n) {
  const off = new Map(xrefEntries(s)).get(n);
  assert.ok(off !== undefined, 'object ' + n + ' is in the xref');
  return s.slice(off, s.indexOf('endobj', off));
}

// Raw stream bytes of object n, using its /Length.
function streamBytes(b, s, n) {
  const o = obj(s, n);
  const len = Number(/\/Length (\d+)/.exec(o)[1]);
  const start = new Map(xrefEntries(s)).get(n) + o.indexOf('stream\n') + 7;
  assert.equal(s.slice(start + len, start + len + 10), '\nendstream', 'stream ends at /Length');
  return b.slice(start, start + len);
}

function trailer(s) {
  return s.slice(s.lastIndexOf('trailer'));
}

function ref(dict, key) {
  return Number(new RegExp('/' + key + ' (\\d+) 0 R').exec(dict)[1]);
}

// Page object numbers in document order, and each page's content stream text.
function pages(b, s) {
  const root = ref(trailer(s), 'Root');
  const kidsRef = ref(obj(s, root), 'Pages');
  const kids = /\/Kids \[([^\]]*)\]/.exec(obj(s, kidsRef))[1].match(/\d+ 0 R/g).map((r) => Number(r.split(' ')[0]));
  return kids.map((n) => ({ n, dict: obj(s, n), content: text(streamBytes(b, s, ref(obj(s, n), 'Contents'))) }));
}

function undoUp(raw, w, h) {
  const stride = 1 + w * 3;
  assert.equal(raw.length, stride * h, 'one filter byte + w*3 per row');
  const out = new Uint8Array(w * h * 3);
  for (let y = 0; y < h; y++) {
    const f = raw[y * stride];
    assert.ok(f === 0 || f === 2, 'filter None or Up');
    for (let i = 0; i < w * 3; i++) {
      const above = (f === 2 && y > 0) ? out[(y - 1) * w * 3 + i] : 0;
      out[y * w * 3 + i] = (raw[y * stride + 1 + i] + above) & 255;
    }
  }
  return out;
}

function rgbaImage(w, h) {
  const px = new Uint8ClampedArray(w * h * 4);
  for (let i = 0; i < w * h; i++) {
    px[i * 4] = (i * 37) & 255; px[i * 4 + 1] = (i * 11 + 200) & 255; px[i * 4 + 2] = (255 - i * 5) & 255; px[i * 4 + 3] = (i * 3) & 255;
  }
  return px;
}
const dropAlpha = (px) => Uint8Array.from(Array.from(px).filter((_, i) => i % 4 !== 3));

test('structure: header, xref offsets, startxref, EOF', () => {
  const b = onePagePdf();
  assert.ok(b instanceof Uint8Array);
  const s = text(b);
  assert.ok(s.startsWith('%PDF-1.4\n'));
  const second = s.slice(9, s.indexOf('\n', 9));
  assert.ok(second.startsWith('%') && [...second.slice(1)].every((c) => c.charCodeAt(0) > 127), 'binary comment line');
  assert.ok(s.trimEnd().endsWith('%%EOF'));
  const entries = xrefEntries(s);
  assert.ok(entries.length >= 6, 'catalog, pages, page, content, image, info');
  for (const [n, off] of entries) assert.ok(s.startsWith(n + ' 0 obj', off), 'object ' + n);
  assert.equal(Number(/startxref\n(\d+)/.exec(s)[1]), s.indexOf('\nxref\n') + 1);
  assert.match(s, /\nxref\n0 \d+\n0000000000 65535 f \n/);
  const t = trailer(s);
  assert.match(t, new RegExp('/Size ' + (entries.length + 1) + '\\b'));
  assert.match(obj(s, ref(t, 'Root')), /\/Type \/Catalog/);
  assert.match(obj(s, ref(obj(s, ref(t, 'Root')), 'Pages')), /\/Type \/Pages[\s\S]*\/Count 1/);
});

test('trailer /ID is two equal hex strings derived from the body', () => {
  const s = text(onePagePdf());
  const m = /\/ID \[<([0-9A-F]+)> <([0-9A-F]+)>\]/.exec(trailer(s));
  assert.ok(m, 'ID present');
  assert.equal(m[1], m[2]);
  assert.equal(m[1].length, 32, '16 bytes');
  const body = Buffer.from(s.slice(0, s.indexOf('\nxref\n') + 1), 'latin1');
  assert.equal(m[1].slice(0, 8), C.crc32(body).toString(16).toUpperCase().padStart(8, '0'));
  // A different body gives a different ID.
  const other = ImpPdf.create({ title: 'Other', date: D });
  other.page({ w: 100, h: 100 });
  assert.notEqual(/\/ID \[<([0-9A-F]+)>/.exec(text(other.bytes()))[1], m[1]);
});

test('boxes flip from the top-left origin', () => {
  const s = text(ImpPdf.build({ pages: [{ width: 630, height: 810, trimBox: [9, 9, 621, 801], bleedBox: [0, 0, 630, 810], items: [] }], info: {}, date: D }));
  assert.match(s, /\/MediaBox \[0 0 630 810\]/);
  assert.match(s, /\/TrimBox \[9 9 621 801\]/);
  assert.match(s, /\/BleedBox \[0 0 630 810\]/);
  // An off-centre box shows the flip: top-left y 20..780 becomes bottom-left 30..790.
  const t = text(ImpPdf.build({ pages: [{ width: 630, height: 810, trimBox: [10, 20, 600, 780], bleedBox: null, items: [] }], info: {}, date: D }));
  assert.match(t, /\/TrimBox \[10 30 600 790\]/);
  assert.doesNotMatch(t, /\/BleedBox/);
  // No boxes: MediaBox only.
  const u = text(onePagePdf());
  assert.doesNotMatch(u, /\/TrimBox|\/BleedBox/);
});

test('a JPEG image: DCTDecode dictionary, exact length, bytes untouched, drawn with cm and Do', () => {
  const b = onePagePdf();
  const s = text(b);
  const [pg] = pages(b, s);
  const n = Number(/\/Im1 (\d+) 0 R/.exec(pg.dict)[1]);
  const dict = obj(s, n);
  for (const k of ['/Type /XObject', '/Subtype /Image', '/Width 40', '/Height 30', '/ColorSpace /DeviceRGB', '/BitsPerComponent 8', '/Filter /DCTDecode', '/Length ' + JPEG.length]) {
    assert.ok(dict.includes(k), 'image dict has ' + k);
  }
  assert.deepEqual(Array.from(streamBytes(b, s, n)), Array.from(JPEG));
  // top-left (36, 36) 540x405 on a 792-high page: y = 792 - 36 - 405 = 351.
  assert.match(pg.content, /q 540 0 0 405 36 351 cm \/Im1 Do Q/);
  assert.match(pg.dict, /\/MediaBox \[0 0 612 792\]/);
});

test('predictRows drops alpha and writes Up-filtered rows', () => {
  const w = 3, h = 4, px = rgbaImage(w, h);
  const out = ImpPdf.predictRows(px, w, h);
  assert.ok(out instanceof Uint8Array);
  assert.equal(out.length, h * (1 + w * 3));
  for (let y = 1; y < h; y++) assert.equal(out[y * (1 + w * 3)], 2, 'row ' + y + ' is Up');
  // Row 1, byte 0: red of pixel (0,1) minus red of pixel (0,0).
  assert.equal(out[(1 + w * 3) + 1], (px[w * 4] - px[0]) & 255);
  assert.deepEqual(Array.from(undoUp(out, w, h)), Array.from(dropAlpha(px)));
  // Alpha never reaches the output: changing it changes nothing.
  const px2 = Uint8ClampedArray.from(px);
  for (let i = 3; i < px2.length; i += 4) px2[i] = 255 - px2[i];
  assert.deepEqual(Array.from(ImpPdf.predictRows(px2, w, h)), Array.from(out));
  assert.throws(() => ImpPdf.predictRows(px, w, h + 1), /RGBA/);
});

test('predictRows strips concatenate into one correct image', () => {
  const w = 5, h = 9, px = rgbaImage(w, h);
  const a = ImpPdf.predictRows(px.subarray(0, w * 4 * 4), w, 4);
  const b = ImpPdf.predictRows(px.subarray(w * 4 * 4), w, 5);
  const joined = new Uint8Array(a.length + b.length);
  joined.set(a); joined.set(b, a.length);
  assert.deepEqual(Array.from(undoUp(joined, w, h)), Array.from(dropAlpha(px)));
});

test('flate image round-trips through the Up predictor', () => {
  const w = 7, h = 6, px = rgbaImage(w, h);
  const z = new Uint8Array(zlib.deflateSync(ImpPdf.predictRows(px, w, h)));
  const pdf = ImpPdf.create({ date: D });
  const img = pdf.image({ kind: 'flate', bytes: z, w, h });
  pdf.page({ w: 200, h: 100 }).draw(img, 0, 0, 70, 60);
  const b = pdf.bytes();
  const s = text(b);
  const [pg] = pages(b, s);
  const n = Number(/\/Im1 (\d+) 0 R/.exec(pg.dict)[1]);
  const dict = obj(s, n);
  assert.ok(dict.includes('/Filter /FlateDecode'));
  assert.match(dict, /\/DecodeParms << \/Predictor 15 \/Colors 3 \/BitsPerComponent 8 \/Columns 7 >>/);
  assert.ok(dict.includes('/Width 7') && dict.includes('/Height 6') && dict.includes('/ColorSpace /DeviceRGB'));
  const raw = new Uint8Array(zlib.inflateSync(streamBytes(b, s, n)));
  assert.deepEqual(Array.from(undoUp(raw, w, h)), Array.from(dropAlpha(px)));
});

test('one image drawn in four cells is one object and four Do operators', () => {
  const pdf = ImpPdf.create({ date: D });
  const img = pdf.image({ kind: 'jpeg', bytes: JPEG, w: 40, h: 30 });
  const page = pdf.page({ w: 792, h: 612 });
  for (const [x, y] of [[0, 0], [396, 0], [0, 306], [396, 306]]) page.draw(img, x, y, 396, 306);
  const b = pdf.bytes();
  const s = text(b);
  assert.equal((s.match(/\/Subtype \/Image/g) || []).length, 1);
  const [pg] = pages(b, s);
  assert.equal((pg.content.match(/\/Im1 Do/g) || []).length, 4);
  assert.match(pg.content, /q 396 0 0 306 396 0 cm \/Im1 Do Q/);
  assert.match(pg.content, /q 396 0 0 306 0 306 cm \/Im1 Do Q/);
});

test('an image is shared across pages; each page lists only the images it draws', () => {
  const pdf = ImpPdf.create({ date: D });
  const a = pdf.image({ kind: 'jpeg', bytes: JPEG, w: 40, h: 30 });
  const bImg = pdf.image({ kind: 'jpeg', bytes: JPEG, w: 20, h: 10 });
  pdf.page({ w: 100, h: 100 }).draw(a, 0, 0, 10, 10);
  const p2 = pdf.page({ w: 100, h: 100 });
  p2.draw(a, 0, 0, 10, 10); p2.draw(bImg, 10, 10, 10, 10);
  pdf.page({ w: 100, h: 100 });
  const b = pdf.bytes();
  const s = text(b);
  const [one, two, three] = pages(b, s);
  assert.match(obj(s, ref(obj(s, ref(trailer(s), 'Root')), 'Pages')), /\/Count 3/);
  assert.equal(/\/Im1 (\d+) 0 R/.exec(one.dict)[1], /\/Im1 (\d+) 0 R/.exec(two.dict)[1]);
  assert.doesNotMatch(one.dict, /\/Im2/);
  assert.match(two.dict, /\/Im2 \d+ 0 R/);
  assert.doesNotMatch(three.dict, /\/XObject/);
  assert.equal((s.match(/\/Subtype \/Image/g) || []).length, 2);
});

test('rects and line operators, flipped, numbers with at most 3 decimals', () => {
  const pdf = ImpPdf.create({ date: D });
  const page = pdf.page({ w: 200, h: 100 });
  page.rects([{ x: 10, y: 20, w: 5, h: 5 }, { x: 1.23456, y: 0, w: 2, h: 0.5 }], [1, 0, 0.5]);
  page.line(0, 10, 200, 10, { width: 0.5, gray: 0.6 });
  page.line(5, 0, 5, 100);
  const b = pdf.bytes();
  const s = text(b);
  const c = pages(b, s)[0].content;
  assert.match(c, /1 0 0\.5 rg 10 75 5 5 re 1\.235 99\.5 2 0\.5 re f/);
  assert.match(c, /0\.5 w 0\.6 G 0 90 m 200 90 l S/);
  assert.match(c, /5 100 m 5 0 l S/);
  // No number anywhere in the content carries more than 3 decimals or an exponent.
  assert.doesNotMatch(c, /\d\.\d{4}|e[+-]\d/);
  assert.equal(ImpPdf.num(1 / 3), '0.333');
  assert.equal(ImpPdf.num(-0.0001), '0');
  assert.equal(ImpPdf.num(2.5), '2.5');
  assert.equal(ImpPdf.num(1e-7 + 4), '4');
  assert.throws(() => page.rects([{ x: NaN, y: 0, w: 1, h: 1 }], [0, 0, 0]), /number/);
});

test('build with one JPEG and two rects gives the same bytes as the equivalent calls', () => {
  const built = ImpPdf.build({
    pages: [{ width: 612, height: 792, trimBox: [9, 9, 603, 783], bleedBox: [0, 0, 612, 792], items: [
      { type: 'jpeg', data: JPEG, pxWidth: 40, pxHeight: 30, x: 36, y: 36, width: 540, height: 405 },
      { type: 'rect', x: 36, y: 500, width: 100, height: 50, color: '#14285a' },
      { type: 'rect', x: 200, y: 500, width: 100, height: 50, color: [1, 0.5, 0] },
      { type: 'line', x1: 0, y1: 1, x2: 2, y2: 3, lineWidth: 0.25, gray: 0.4 }
    ] }],
    info: { Title: 'Flyer', Author: 'Park', Subject: 'Photo: Ann', Keywords: 'Amtgard' },
    date: D
  });
  const pdf = ImpPdf.create({ title: 'Flyer', author: 'Park', subject: 'Photo: Ann', keywords: 'Amtgard', date: D });
  const img = pdf.image({ kind: 'jpeg', bytes: JPEG, w: 40, h: 30 });
  const page = pdf.page({ w: 612, h: 792, trimBox: [9, 9, 603, 783], bleedBox: [0, 0, 612, 792] });
  page.draw(img, 36, 36, 540, 405);
  page.rects([{ x: 36, y: 500, w: 100, h: 50 }], [0x14 / 255, 0x28 / 255, 0x5a / 255]);
  page.rects([{ x: 200, y: 500, w: 100, h: 50 }], [1, 0.5, 0]);
  page.line(0, 1, 2, 3, { width: 0.25, gray: 0.4 });
  assert.deepEqual(built, pdf.bytes());
  assert.match(text(built), /0\.078 0\.157 0\.353 rg 36 242 100 50 re f/);
});

test('build places one Uint8Array once even when items repeat it', () => {
  const cell = (x) => ({ type: 'jpeg', data: JPEG, pxWidth: 40, pxHeight: 30, x, y: 0, width: 100, height: 75 });
  const s = text(ImpPdf.build({ pages: [{ width: 400, height: 300, items: [cell(0), cell(100), cell(200)] }, { width: 400, height: 300, items: [cell(0)] }], info: {}, date: D }));
  assert.equal((s.match(/\/Subtype \/Image/g) || []).length, 1);
  assert.equal((s.match(/\/Im1 Do/g) || []).length, 4);
});

test('Info dictionary: fields, Producer, CreationDate; strings ASCII literal or UTF-16BE hex with BOM', () => {
  assert.equal(ImpPdf.textString('Flyer'), '(Flyer)');
  assert.equal(ImpPdf.textString('a (b) \\c'), '(a \\(b\\) \\\\c)');
  assert.equal(ImpPdf.textString('x\ny'), '(x\\012y)');
  assert.equal(ImpPdf.textString(''), '()');
  assert.equal(ImpPdf.textString('Fête'), '<FEFF004600EA00740065>');
  assert.ok(ImpPdf.textString('Fête').startsWith('<FEFF'));
  assert.equal(ImpPdf.textString('\u{1F409}'), '<FEFFD83DDC09>', 'astral characters as surrogate pairs');
  const s = text(ImpPdf.create({ title: 'Fête du Dragon', author: 'Park', subject: 'Photo: Ann · Flyer', keywords: ['Amtgard', 'Flyer'], creator: 'ORK Print Studio', date: D }).bytes());
  const info = obj(s, ref(trailer(s), 'Info'));
  assert.ok(info.includes('/Title ' + ImpPdf.textString('Fête du Dragon')));
  assert.ok(info.includes('/Author (Park)'));
  assert.ok(info.includes('/Subject <FEFF'));
  assert.ok(info.includes('/Keywords (Amtgard, Flyer)'));
  assert.ok(info.includes('/Creator (ORK Print Studio)'));
  assert.ok(info.includes('/Producer (ORK ImpPdf 1)'));
  assert.ok(info.includes('/CreationDate (D:20261207000000Z)'));
  // Absent fields are left out rather than written empty.
  const bare = text(ImpPdf.create({ date: D }).bytes());
  const binfo = obj(bare, ref(trailer(bare), 'Info'));
  assert.doesNotMatch(binfo, /\/Title|\/Author|\/Subject|\/Keywords|\/Creator/);
  assert.ok(binfo.includes('/Producer (ORK ImpPdf 1)'));
});

test('a document with no pages still has a valid page tree', () => {
  const s = text(ImpPdf.create({ date: D }).bytes());
  assert.match(obj(s, ref(obj(s, ref(trailer(s), 'Root')), 'Pages')), /\/Kids \[\] \/Count 0/);
});

test('same input and date give the same bytes', () => {
  assert.deepEqual(onePagePdf(), onePagePdf());
  const pdf = ImpPdf.create({ date: D });
  pdf.page({ w: 10, h: 10 });
  assert.deepEqual(pdf.bytes(), pdf.bytes(), 'bytes() does not change the document');
});

test('bad input fails loudly', () => {
  const pdf = ImpPdf.create({ date: D });
  assert.throws(() => pdf.image({ kind: 'png', bytes: JPEG, w: 1, h: 1 }), /kind/);
  assert.throws(() => pdf.image({ kind: 'jpeg', bytes: new Uint8Array([1, 2, 3]), w: 1, h: 1 }), /JPEG/);
  assert.throws(() => pdf.image({ kind: 'jpeg', bytes: JPEG, w: 0, h: 1 }), /size/);
  assert.throws(() => pdf.page({ w: 0, h: 10 }), /size/);
  assert.throws(() => pdf.page({ w: 10, h: 10, trimBox: [0, 0, 5] }), /box/);
  const other = ImpPdf.create({ date: D }).image({ kind: 'jpeg', bytes: JPEG, w: 1, h: 1 });
  assert.throws(() => pdf.page({ w: 10, h: 10 }).draw(other, 0, 0, 1, 1), /image/);
  assert.throws(() => ImpPdf.build({ pages: [{ width: 10, height: 10, items: [{ type: 'circle' }] }], info: {}, date: D }), /item/);
  assert.throws(() => ImpPdf.build({ pages: [{ width: 10, height: 10, items: [{ type: 'rect', x: 0, y: 0, width: 1, height: 1, color: 'red' }] }], info: {}, date: D }), /colou?r/);
});

// --- PNG pHYs ---------------------------------------------------------------

function chunk(type, data) {
  const t = Buffer.from(type, 'latin1');
  const len = Buffer.alloc(4); len.writeUInt32BE(data.length);
  const crc = Buffer.alloc(4); crc.writeUInt32BE(C.crc32(Buffer.concat([t, data])));
  return Buffer.concat([len, t, data, crc]);
}
const SIG = Buffer.from([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A]);
function tinyPng(extra) {
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(2, 0); ihdr.writeUInt32BE(1, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.from([0, 255, 0, 0, 0, 0, 255]);
  return new Uint8Array(Buffer.concat([SIG, chunk('IHDR', ihdr), ...(extra || []), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]));
}
function readChunks(b) {
  const buf = Buffer.from(b);
  assert.ok(buf.subarray(0, 8).equals(SIG), 'signature kept');
  const out = [];
  let p = 8;
  while (p < buf.length) {
    const len = buf.readUInt32BE(p);
    const type = buf.toString('latin1', p + 4, p + 8);
    const data = buf.subarray(p + 8, p + 8 + len);
    const crc = buf.readUInt32BE(p + 8 + len);
    assert.equal(crc, C.crc32(buf.subarray(p + 4, p + 8 + len)), type + ' CRC is valid');
    out.push({ type, data });
    p += 12 + len;
  }
  assert.equal(p, buf.length);
  return out;
}

test('pngSetDpi writes pHYs 11811 px/m after IHDR with a valid CRC and replaces an old one', () => {
  const png = tinyPng();
  const out = ImpPdf.pngSetDpi(png, 300);
  assert.ok(out instanceof Uint8Array);
  const cs = readChunks(out);
  assert.deepEqual(cs.map((c) => c.type), ['IHDR', 'pHYs', 'IDAT', 'IEND']);
  const p = cs[1].data;
  assert.equal(p.length, 9);
  assert.equal(p.readUInt32BE(0), 11811);
  assert.equal(p.readUInt32BE(4), 11811);
  assert.equal(p[8], 1, 'unit is the metre');
  // The rest of the file is untouched.
  assert.deepEqual(cs[2].data, readChunks(png)[1].data);
  // An existing pHYs (anywhere before IDAT) is replaced, not duplicated.
  const old = Buffer.alloc(9); old.writeUInt32BE(2835, 0); old.writeUInt32BE(2835, 4); old[8] = 1;
  const withOld = tinyPng([chunk('tEXt', Buffer.from('Software\0ORK', 'latin1')), chunk('pHYs', old)]);
  const re = readChunks(ImpPdf.pngSetDpi(withOld, 150));
  assert.deepEqual(re.map((c) => c.type), ['IHDR', 'pHYs', 'tEXt', 'IDAT', 'IEND']);
  assert.equal(re[1].data.readUInt32BE(0), 5906);
  // Fractional dpi (300 * s) rounds to whole pixels per metre.
  assert.equal(readChunks(ImpPdf.pngSetDpi(png, 300 * 0.7))[1].data.readUInt32BE(0), Math.round(210 / 0.0254));
  // The input array is not modified.
  assert.deepEqual(png, tinyPng());
  assert.throws(() => ImpPdf.pngSetDpi(new Uint8Array([1, 2, 3]), 300), /PNG/);
  assert.throws(() => ImpPdf.pngSetDpi(png, 0), /dpi/);
});
