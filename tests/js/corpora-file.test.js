const test = require('node:test');
const assert = require('node:assert/strict');
const zlib = require('node:zlib');
const O = require('../../orkui/template/default/script/corpora-outline.js');
const F = require('../../orkui/template/default/script/corpora-file.js');

const RULE = 'Every member in good standing who has attended six park days in the last six months may vote.';

/* -- a .docx, made of parts ------------------------------------------------ */
function zip(parts) {
  const files = [], dir = [];
  let at = 0;
  for (const [name, body] of Object.entries(parts)) {
    const data = zlib.deflateRawSync(Buffer.from(body)), head = Buffer.alloc(30), entry = Buffer.alloc(46);
    head.writeUInt32LE(0x04034b50, 0); head.writeUInt16LE(8, 8); head.writeUInt32LE(data.length, 18); head.writeUInt16LE(name.length, 26);
    entry.writeUInt32LE(0x02014b50, 0); entry.writeUInt16LE(8, 10); entry.writeUInt32LE(data.length, 20); entry.writeUInt16LE(name.length, 28); entry.writeUInt32LE(at, 42);
    files.push(head, Buffer.from(name), data);
    dir.push(entry, Buffer.from(name));
    at += 30 + name.length + data.length;
  }
  const end = Buffer.alloc(22), all = Buffer.concat(dir);
  end.writeUInt32LE(0x06054b50, 0); end.writeUInt16LE(Object.keys(parts).length, 10); end.writeUInt32LE(all.length, 12); end.writeUInt32LE(at, 16);
  return new Uint8Array(Buffer.concat([...files, all, end]));
}
const run = (s, pr = '') => `<w:r>${pr && `<w:rPr>${pr}</w:rPr>`}<w:t xml:space="preserve">${s}</w:t></w:r>`;
const p = (s, pr = '') => `<w:p>${pr && `<w:pPr>${pr}</w:pPr>`}${s.startsWith('<') ? s : run(s)}</w:p>`;
const h = (level, s, pr = '') => p(s, `<w:pStyle w:val="H${level}"/>${pr}`);
const li = (level, s, num = 1) => p(s, `<w:numPr><w:ilvl w:val="${level}"/><w:numId w:val="${num}"/></w:numPr>`);
const STYLES = '<w:styles>' + [1, 2, 3].map(n => `<w:style w:type="paragraph" w:styleId="H${n}"><w:name w:val="heading ${n}"/><w:pPr><w:outlineLvl w:val="${n - 1}"/></w:pPr></w:style>`).join('') + '</w:styles>';
const abstract = (id, levels) => `<w:abstractNum w:abstractNumId="${id}">` + levels.map(([fmt, text], i) => `<w:lvl w:ilvl="${i}"><w:start w:val="1"/><w:numFmt w:val="${fmt}"/><w:lvlText w:val="${text}"/><w:pPr><w:ind w:left="${360 * (i + 1)}" w:hanging="360"/></w:pPr></w:lvl>`).join('') + '</w:abstractNum>';
const NUMBERING = '<w:numbering>' + abstract(1, [['decimal', '%1.'], ['lowerLetter', '%2.'], ['lowerRoman', '%3.']]) + abstract(2, [['decimal', '%1.'], ['decimal', '%1.%2'], ['decimal', '%1.%2.%3'], ['bullet', '•']])
  + '<w:num w:numId="1"><w:abstractNumId w:val="1"/></w:num><w:num w:numId="2"><w:abstractNumId w:val="2"/></w:num><w:num w:numId="3"><w:abstractNumId w:val="1"/><w:lvlOverride w:ilvl="0"><w:startOverride w:val="1"/></w:lvlOverride></w:num></w:numbering>';
const word = (...body) => zip({ '[Content_Types].xml': '<Types/>', 'word/document.xml': `<?xml version="1.0"?><w:document><w:body>${body.join('')}</w:body></w:document>`, 'word/styles.xml': STYLES, 'word/numbering.xml': NUMBERING });
const file = (bytes, name = 'Our_Corpora.docx') => ({ name, size: bytes.length, arrayBuffer: async () => bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.length) });
const show = r => O.number(r.blocks).map(n => `${n.cite} ${n.text}`.trim());
const read = async (...body) => F.read(file(word(...body)));

/* -- PDF pages, as lines of placed text -------------------------------------- */
/** ['x', 'text', options] per line, 14 points apart; a number skips down. */
const page = (...lines) => {
  let y = 72;
  const items = [];
  for (const l of lines) {
    if (typeof l === 'number') { y += l; continue; }
    const [x, s, o = {}] = l, size = o.size || 11;
    items.push({ s, x, y: o.y || y, w: s.length * size * 0.45, size, b: !!o.b, i: false });
    if (!o.y) { y += 14; }
  }
  return { w: 612, h: 792, items };
};
const pdf = (...pages) => F.outline(F.pdf(pages), 'Our Corpora');

test('Word: headings with numbers in the text, and lists Word numbers itself', async () => {
  const r = await read(h(1, 'Article I: Membership'), h(2, 'Section 1: Voting'), li(0, 'Members may vote if:'), li(1, 'dues are paid'), li(1, 'they are:'), li(2, 'waivered'), li(0, RULE),
    h(2, 'Section 2: Dues'), li(0, 'Dues are $6.', 3), h(1, 'Article II: Officers'), h(2, 'Section 1: Monarch'), p('The Monarch leads.'));
  assert.deepEqual(show(r), ['I Membership', 'I.1 Voting', 'I.1.1 Members may vote if:', 'I.1.1.a dues are paid', 'I.1.1.b they are:', 'I.1.1.b.i waivered', `I.1.2 ${RULE}`,
    'I.2 Dues', 'I.2.1 Dues are $6.', 'II Officers', 'II.1 Monarch', 'II.1 ¶1 The Monarch leads.']);
  assert.deepEqual(r.counts, { article: 2, section: 3, item: 6, para: 1, table: 0 });
  assert.deepEqual(r.warnings, []);
});

test('Word: headings and lists numbered 1, 1.1, 1.1.1 with bullets below', async () => {
  const num = n => `<w:numPr><w:ilvl w:val="${n}"/><w:numId w:val="2"/></w:numPr>`;
  const r = await read(h(1, 'Membership', num(0)), h(2, 'Joining', num(1)), li(2, 'Members shall:', 2), li(3, 'be kind', 2), li(3, 'be fair', 2), li(2, RULE, 2), h(1, 'Officers', num(0)), h(2, 'Terms', num(1)), li(2, RULE, 2));
  assert.deepEqual(show(r).map(s => s.slice(0, 22)), ['I Membership', 'I.1 Joining', 'I.1.1 Members shall:', 'I.1.1.a be kind', 'I.1.1.b be fair', 'I.1.2 Every member in g', 'II Officers', 'II.1 Terms', 'II.1.1 Every member in '].map(s => s.slice(0, 22)));
  assert.match(r.warnings.join(), /2 bulleted lines got a number or letter/);
});

test('Word: headings alone make the outline', async () => {
  const r = await read(h(1, 'Membership'), h(2, 'Joining'), p(RULE), h(1, 'Officers'), h(2, 'Terms'), p(RULE));
  assert.deepEqual(show(r), ['I Membership', 'I.1 Joining', `I.1 ¶1 ${RULE}`, 'II Officers', 'II.1 Terms', `II.1 ¶1 ${RULE}`]);
});

test('typed numbers with no styles or indents, after a contents page', async () => {
  const titles = ['Article 1 - Members', 'Section 1 - Voting', 'Section 2 - Dues', 'Article 2 - Officers', 'Section 1 - Terms'];
  const rules = ['1. First rule. See Article 2 for more.', 'a) one', 'b) two', 'i) deep', 'ii) deeper', 'c) three', '2. Second rule', '(a) uno'];
  const r = await read(p('Shire Rules'), p('Contents'), ...titles.map(t => p(t + ' 2')), ...titles.flatMap(t => [p(t), ...(t.startsWith('Section') ? rules.map(x => p(x)) : [])]));
  assert.deepEqual(show(r).slice(0, 10), ['I Members', 'I.1 Voting', 'I.1.1 First rule. See Article 2 for more.', 'I.1.1.a one', 'I.1.1.b two', 'I.1.1.b.i deep', 'I.1.1.b.ii deeper', 'I.1.1.c three', 'I.1.2 Second rule', 'I.1.2.a uno']);
  assert.deepEqual([r.counts.article, r.counts.section, r.counts.item], [2, 3, 24]);
  assert.match(r.warnings.join(' '), /contents page was left out.*"Shire Rules".*This document says "Article 1"/);
});

test('"ARTICLE I" with its title on the next line, and "Section 1. Name. Text"', async () => {
  const r = await read(...[['I', 'NAME'], ['II', 'OFFICERS']].flatMap(([n, t]) => [p('ARTICLE ' + n), p(t), p('Section 1. Purpose. ' + RULE), p('Section 2. Terms'), p('A. ' + RULE), p('B. Short.')]));
  assert.deepEqual(show(r).slice(0, 7), ['I NAME', 'I.1 Purpose', `I.1 ¶1 ${RULE}`, 'I.2 Terms', `I.2.a ${RULE}`, 'I.2.b Short.', 'II OFFICERS']);
  assert.match(r.warnings.join(), /4 items marked with capitals/);
});

test('an outline of I., A., 1., a.', async () => {
  const r = await read(...['I. Members', 'A. Joining', '1. ' + RULE, 'a. Not on holidays.', '2. ' + RULE, 'B. Leaving', '1. ' + RULE, 'II. Officers', 'A. Terms', '1. ' + RULE, 'III. Awards', 'A. Ladder', '1. ' + RULE].map(s => p(s)));
  assert.deepEqual(show(r).map(s => s.split(' ')[0]), ['I', 'I.1', 'I.1.1', 'I.1.1.a', 'I.1.2', 'I.2', 'I.2.1', 'II', 'II.1', 'II.1.1', 'III', 'III.1', 'III.1.1']);
});

test('Word: bold, links, line breaks, tables and tracked changes', async () => {
  const cell = s => `<w:tc>${p(s)}</w:tc>`, row = (...c) => `<w:tr>${c.map(cell).join('')}</w:tr>`;
  const r = await read(h(1, 'Article I: Titles'), h(2, 'Section 1: Awards'),
    p(run('1. Members ') + `<w:ins>${run('must')}</w:ins><w:del><w:r><w:delText>may</w:delText></w:r></w:del>` + run(' be ') + run('kind', '<w:b/>') + run(' &amp; fair') + run('hidden', '<w:vanish/>')),
    p(run('2. These:') + '<w:r><w:br/></w:r>' + run('a. one') + '<w:r><w:br/></w:r>' + run('b. two')),
    `<w:tbl>${row('Office', 'Title')}${row('Monarch', 'Duke')}</w:tbl>`);
  assert.deepEqual(show(r).slice(2, 6), ['I.1.1 Members must be **kind** & fair', 'I.1.2 These:', 'I.1.2.a one', 'I.1.2.b two']);
  assert.deepEqual(O.table(r.blocks[6].text), { head: ['Office', 'Title'], rows: [['Monarch', 'Duke']] });
  assert.match(r.warnings.join(), /tracked changes/);
});

test('says what looks wrong with the numbering', async () => {
  const r = await read(h(1, 'Article I: Rules'), h(2, 'Section 1: All'), p('1. One.'), p('2. Two.'), p('7. Seven.'));
  assert.equal(show(r)[4], 'I.1.7 Seven.');
  assert.match(r.warnings.join(), /skips ahead at I\.1\.7/);
});

test('no headings at all: one article, and it says so', async () => {
  const r = await read(p(RULE), p(RULE), p(RULE));
  assert.deepEqual(show(r).map(s => s.slice(0, 14)), ['I Our Corpora', 'I ¶1 Every mem', 'I ¶2 Every mem', 'I ¶3 Every mem']);
  assert.match(r.warnings.join(), /No articles or headings were found/);
});

test('PDF: joins wrapped and hyphenated lines, across pages, and drops headers and footers', () => {
  const long = 'Every member in good standing who has attended at least six park days in the last six months', foot = n => [280, `Page ${n} of 3`, { y: 750, size: 9 }], head = [72, 'Corpora of the Shire', { y: 30, size: 9 }];
  const r = pdf(
    page(head, [72, 'Article I: Membership', { size: 16, b: true }], 8, [72, 'Section 1: Voting', { size: 13, b: true }], 6, [90, '1. ' + long], [108, 'may take part in the vote, and nobody'], [108, 'else.'], [108, 'a. ' + long + ' and mem-'], [126, 'bers who have paid may take part in every vote the Shire holds, and in every'], foot(1)),
    page(head, [126, 'election.'], [108, 'b. Short one.'], [90, '2. Next.'], foot(2)),
    page(head, [72, 'Article II: Officers', { size: 16, b: true }], 8, [72, 'Section 1: Terms', { size: 13, b: true }], 6, [90, '1. ' + long], [108, 'members serve.'], foot(3)));
  assert.deepEqual(show(r), ['I Membership', 'I.1 Voting', `I.1.1 ${long} may take part in the vote, and nobody else.`, `I.1.1.a ${long} and members who have paid may take part in every vote the Shire holds, and in every election.`, 'I.1.1.b Short one.', 'I.1.2 Next.', 'II Officers', 'II.1 Terms', `II.1.1 ${long} members serve.`]);
  assert.match(r.warnings.join(), /Left out "Corpora of the Shire", which repeats/);
});

test('PDF: a table comes from where its words sit', () => {
  const row = (y, ...c) => c.map((s, i) => [90 + i * 130, s, { y }]);
  const r = pdf(page([72, 'Article I: Titles', { size: 16, b: true }], [72, 'Section 1: Awards', { size: 13, b: true }], [90, '1. Officers earn these titles for each term that they complete:'], ...row(150, 'Office', 'Shire', 'Kingdom'), ...row(172, 'Monarch', 'Lord', 'Duke'), ...row(194, 'Regent', 'Esquire', 'Marquis'), [90, '2. Titles are for life.', { y: 230 }]));
  assert.deepEqual(O.table(r.blocks.find(b => b.kind === 'table').text), { head: ['Office', 'Shire', 'Kingdom'], rows: [['Monarch', 'Lord', 'Duke'], ['Regent', 'Esquire', 'Marquis']] });
  assert.equal(show(r).at(-1), 'I.1.2 Titles are for life.');
});

test('a file it cannot read gets a plain answer', async () => {
  const bytes = s => new Uint8Array(Buffer.from(s, 'latin1')), fails = (b, re, lib) => assert.rejects(F.read(file(b), lib), re);
  const lib = (promise) => async () => ({ getDocument: () => ({ promise, destroy: async () => {} }) });
  await fails(bytes('\xd0\xcf\x11\xe0 old'), /older Word file/);
  await fails(bytes('plain text'), /Choose a Word file \(\.docx\) or a PDF/);
  await fails(bytes('PK damaged and far too short'), /damaged/);
  await fails(zip({ 'content.xml': '<x/>' }), /not a Word file|Word/);
  await fails(word(p('')), /No text was found/);
  await fails(bytes('%PDF-1.7'), /has a password/, lib(Promise.reject(Object.assign(new Error('x'), { name: 'PasswordException' }))));
  await fails(bytes('%PDF-1.7'), /could not be opened/, lib(Promise.reject(new Error('x'))));
  await assert.rejects(F.read({ name: 'a.pdf', size: 5e7 }), /over 40 MB/);
});
