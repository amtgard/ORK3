const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Core = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
const R = require('../../orkui/template/default/script/battlegame-map/bgm-render.js');
const X = require('../../orkui/template/default/script/battlegame-map/bgm-export.js');
const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
Core.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const fx = (name) => JSON.parse(fs.readFileSync(path.join(dir, name + '.json'), 'utf8')).doc;

/** A small strict reader: every tag and attribute of the output, with balance and escaping checked. */
function parse(svg) {
  const tags = [], stack = [];
  const re = /<(\/?)([a-zA-Z][a-zA-Z0-9]*)((?:\s+[a-zA-Z:-]+="[^"<>]*")*)\s*(\/?)>/g;
  let m, last = 0;
  const body = svg.replace(/^<\?xml[^>]*\?>\s*/, '');
  while ((m = re.exec(body)) !== null) {
    const between = body.slice(last, m.index);
    assert.ok(!/[<>]/.test(between), 'unescaped angle bracket in text: ' + between.slice(0, 40));
    last = re.lastIndex;
    const [, close, name, attrs, self] = m;
    if (close) { assert.equal(stack.pop(), name, 'balanced </' + name + '>'); continue; }
    const attrList = [];
    attrs.replace(/\s+([a-zA-Z:-]+)="([^"]*)"/g, (_, k, v) => { attrList.push([k, v]); return ''; });
    tags.push({ name, attrs: attrList });
    if (!self) stack.push(name);
  }
  assert.ok(!/[<>]/.test(body.slice(last)), 'trailing text is clean');
  assert.deepEqual(stack, [], 'every tag is closed');
  return tags;
}

test('a hostile label comes out escaped, balanced, and with no script, foreignObject or event attributes', () => {
  const input = { field: fx('field-label-script-text'), id: 12, version: 3, name: 'A "quoted" <b>name</b> & more' };
  const svg = X.svgString(input);
  assert.match(svg, /^<\?xml version="1\.0" encoding="UTF-8"\?>\n<svg /);
  assert.match(svg, /xmlns="http:\/\/www\.w3\.org\/2000\/svg"/);
  assert.ok(svg.includes('&lt;script&gt;alert(1)&lt;/script&gt;'));
  assert.ok(svg.includes('&quot;&gt;&lt;svg onload=alert(1)&gt;'), 'the no-go name is text');
  assert.ok(svg.includes('A &quot;quoted&quot; &lt;b&gt;name&lt;/b&gt; &amp; more'));
  assert.ok(!svg.includes('<script') && !svg.includes('<foreignObject') && !svg.includes('<img') && !svg.includes('<b>'));
  const tags = parse(svg);
  const okAttrs = new Set(R.ATTRS.concat(['xmlns', 'xmlns:xlink', 'xlink:href']));
  tags.forEach((t) => {
    assert.ok(R.TAGS.includes(t.name), t.name);
    t.attrs.forEach(([k, v]) => {
      assert.ok(okAttrs.has(k), 'attribute ' + k);
      assert.ok(!/^on/i.test(k));
      if (k === 'href' || k === 'xlink:href') assert.match(v, /^#bgm-[a-z0-9-]+$/);
    });
  });
  const withGlyph = parse(X.svgString({ field: fx('field-valid-l-shape'), id: 1, version: 1 }));
  assert.ok(withGlyph.some((t) => t.name === 'use'), 'glyphs use local references');
});

test('toSvgString drops anything a tree should not carry', () => {
  const v = R.render({ field: fx('field-valid-rect') });
  v.children.push({ tag: 'script', attrs: {}, children: [], text: 'alert(1)' });
  v.children.push({ tag: 'foreignObject', attrs: {}, children: [], text: null });
  v.children.push({ tag: 'g', attrs: { onclick: 'x()', style: 'x:y', href: 'http://evil/x', 'class': 'a"b' }, children: [{ tag: 'use', attrs: { href: 'https://evil#x' }, children: [], text: null }], text: null });
  const svg = X.toSvgString(v);
  assert.ok(!svg.includes('script') && !svg.includes('foreignObject') && !svg.includes('onclick') && !svg.includes('evil') && !svg.includes('style='));
  assert.ok(svg.includes('class="a&quot;b"'));
  parse(svg);
});

test('every pattern, marker and glyph the export uses is defined inside it, and the legend is there', () => {
  const input = { field: fx('field-valid-l-shape'), id: 5, version: 1, name: 'City Park' };
  const svg = X.svgString(input);
  const defined = new Set(); const used = new Set();
  svg.replace(/\sid="([^"]+)"/g, (_, i) => { defined.add(i); return ''; });
  svg.replace(/url\(#([^)]+)\)/g, (_, i) => { used.add(i); return ''; });
  svg.replace(/\shref="#([^"]+)"/g, (_, i) => { used.add(i); return ''; });
  used.forEach((i) => assert.ok(defined.has(i), 'defined: ' + i));
  assert.match(svg, /class="bgm-legend"/);
  assert.ok(svg.includes('Parking lot') && svg.includes('Cars. Stay out.') && svg.includes('>Tree<') && svg.includes('>Fence or wall<'));
  assert.ok(svg.includes('City Park'));
  assert.ok(svg.includes('50 ft'), 'the scale bar');
  assert.ok(svg.includes('fill="#f8fbf2"'), 'explicit print colours, no stylesheet needed');
  assert.ok(!/class="[^"]*is-selected/.test(svg));
});

test('the exported viewBox grows to hold the title and legend; width and height give a size for PNG', () => {
  const doc = fx('field-valid-l-shape');
  const plain = R.render({ field: doc }, { crop: true });
  const v = X.exportVnode({ field: doc, id: 1, version: 1, name: 'X' });
  const pv = plain.attrs.viewBox.split(' ').map(Number), ev = v.attrs.viewBox.split(' ').map(Number);
  assert.equal(ev[0], pv[0]);
  assert.ok(ev[3] > pv[3], 'taller than the bare map');
  assert.equal(v.attrs.width, Math.round(ev[2] * 12));
  assert.equal(v.attrs.height, Math.round(ev[3] * 12));
});

test('file names and PNG size limits', () => {
  assert.equal(X.fileName({ id: 12, version: 3 }, 'svg'), 'field-12-v3.svg');
  assert.equal(X.fileName({ id: '12; rm', version: 'x' }, 'png'), 'field-12-v1.png');
  const small = X.exportVnode({ field: fx('field-valid-rect'), id: 1, version: 1 });
  const [w, h] = X.pngSize(small, 2);
  assert.equal(w, small.attrs.width * 2);
  assert.equal(h, small.attrs.height * 2);
  const huge = { attrs: { width: 40000, height: 30000 } };
  const [hw, hh] = X.pngSize(huge, 2);
  assert.ok(hw <= X.MAX_SIDE && hh <= X.MAX_SIDE && hw * hh <= X.MAX_AREA);
  assert.ok(Math.abs(hw / hh - 40000 / 30000) < 0.01, 'the aspect ratio is kept');
});

test('every fixture exports without error', () => {
  fs.readdirSync(dir).filter((f) => f.startsWith('field-valid') || f === 'field-label-script-text.json').forEach((f) => {
    const d = JSON.parse(fs.readFileSync(path.join(dir, f), 'utf8')).doc;
    parse(X.svgString({ field: d, id: 1, version: 1, name: f }));
  });
});

test('every href is written again as xlink:href, with the xlink namespace on the root', () => {
  const svg = X.svgString({ field: fx('field-valid-l-shape'), id: 1, version: 1 });
  assert.match(svg, /<svg [^>]*xmlns:xlink="http:\/\/www\.w3\.org\/1999\/xlink"/);
  const hrefs = svg.match(/\shref="#[^"]+"/g) || [], xl = svg.match(/\sxlink:href="#[^"]+"/g) || [];
  assert.ok(hrefs.length > 0);
  assert.equal(xl.length, hrefs.length);
  assert.deepEqual(xl.map((q) => q.replace('xlink:', '').trim()), hrefs.map((q) => q.trim()));
  const bad = X.toSvgString({ tag: 'svg', attrs: {}, children: [{ tag: 'use', attrs: { href: 'http://evil/x.svg#a' }, children: [], text: null }], text: null });
  assert.ok(!bad.includes('evil'));
});

test('the PNG area cap is what iOS Safari can hold: 16,777,216 pixels', () => {
  assert.equal(X.MAX_AREA, 16777216);
  const [w, h] = X.pngSize({ attrs: { width: 6000, height: 6000 } }, 1);
  assert.ok(w * h <= 16777216 && w < 6000, w + 'x' + h);
  const [sw, sh] = X.pngSize({ attrs: { width: 1000, height: 800 } }, 2);
  assert.deepEqual([sw, sh], [2000, 1600]);
});

test('each export gets its own id prefix, so two exports on one page never share pattern ids', () => {
  const a = X.svgString({ field: fx('field-valid-l-shape'), id: 1, version: 1 });
  const b = X.svgString({ field: fx('field-valid-l-shape'), id: 1, version: 1 });
  const idsOf = (t) => new Set((t.match(/\sid="[^"]+"/g) || []).filter((q) => /pat-|g-/.test(q)));
  const ia = idsOf(a), ib = idsOf(b);
  assert.ok(ia.size > 0);
  ia.forEach((i) => assert.ok(!ib.has(i), i));
});
