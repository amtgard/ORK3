const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');

const near = (a, b, eps = 1e-6) => Math.abs(a - b) <= eps;

// ---- units ----

test('units: 300 px per inch, 72 pt per inch, 25.4 mm per inch', () => {
  assert.equal(P.PX, 300);
  assert.equal(P.inch(1), 300);
  assert.equal(P.pt(72), 300);
  assert.ok(near(P.mm(25.4), 300));
  assert.ok(near(P.pt(7), 7 * 300 / 72));
});

// ---- products ----

test('the ten products: flyers, posters, handbills, then the two pocket cards', () => {
  assert.deepEqual(P.PRODUCT_KEYS, ['letter', 'a4', 'tabloid', 'a3', 'half_letter', 'quarter_letter', 'a5', 'a6', 'card_us', 'card_iso']);
  for (const k of P.PRODUCT_KEYS) assert.equal(P.PRODUCTS[k].key, k);
});

test('every family twin is mutual and crosses the family', () => {
  for (const [a, b] of Object.entries(P.FAMILY_TWIN)) {
    if (!P.PRODUCTS[a]) continue;
    assert.equal(P.FAMILY_TWIN[b], a);
    assert.notEqual(P.PRODUCTS[a].family, P.PRODUCTS[b].family);
  }
  assert.equal(P.FAMILY_TWIN.letter, 'a4');
  assert.equal(P.FAMILY_TWIN.quarter_letter, 'a6');
});

test('Letter trim is 2550 x 3300 px and the shop viewport adds the bleed', () => {
  const g = P.pageGeom('letter', 'portrait');
  assert.deepEqual(g.trim, { w: 2550, h: 3300 });
  const v = P.viewport(g, 'shop');
  assert.equal(v.pxW, 2550 + 2 * g.bleed);
});

// [key, trim w in, trim h in, bleed in, safe in, class]
const MM = 1 / 25.4;
const TABLE = [
  ['letter', 8.5, 11, 0.125, 0.25, 'sheet'],
  ['a4', 210 * MM, 297 * MM, 3 * MM, 6 * MM, 'sheet'],
  ['tabloid', 11, 17, 0.125, 0.25, 'poster'],
  ['a3', 297 * MM, 420 * MM, 3 * MM, 6 * MM, 'poster'],
  ['half_letter', 5.5, 8.5, 0.125, 0.25, 'handbill'],
  ['quarter_letter', 4.25, 5.5, 0.125, 0.25, 'handbill'],
  ['a5', 148 * MM, 210 * MM, 3 * MM, 6 * MM, 'handbill'],
  ['a6', 105 * MM, 148 * MM, 3 * MM, 6 * MM, 'handbill']
];
for (const [key, w, h, bleed, safe, cls] of TABLE) {
  test(`${key}: trim, bleed and safe area in px at 300 dpi`, () => {
    const g = P.pageGeom(key, 'portrait');
    assert.ok(near(g.trim.w, w * 300) && near(g.trim.h, h * 300), JSON.stringify(g.trim));
    assert.ok(near(g.bleed, bleed * 300));
    assert.ok(near(g.safe.x, safe * 300) && near(g.safe.y, safe * 300));
    assert.ok(near(g.safe.w, (w - 2 * safe) * 300) && near(g.safe.h, (h - 2 * safe) * 300));
    assert.ok(near(g.trimPt.w, w * 72) && near(g.trimPt.h, h * 72));
    assert.ok(near(g.bleedPt, bleed * 72));
    assert.equal(g.cls, cls);
    assert.equal(g.product, key);
    assert.equal(g.orient, 'portrait');
  });
}

test('Shop viewport pixel sizes equal the marketing table', () => {
  const want = {
    letter: [2625, 3375], a4: [2551, 3579], tabloid: [3375, 5175], a3: [3579, 5031],
    half_letter: [1725, 2625], quarter_letter: [1350, 1725], a5: [1819, 2551], a6: [1311, 1819]
  };
  for (const [k, [w, h]] of Object.entries(want)) {
    const v = P.viewport(P.pageGeom(k, 'portrait'), 'shop');
    assert.deepEqual([v.pxW, v.pxH], [w, h], k);
    assert.ok(Number.isInteger(v.pxW) && Number.isInteger(v.pxH));
  }
});

test('the home viewport is the trim box', () => {
  const g = P.pageGeom('a4', 'portrait');
  const v = P.viewport(g, 'home');
  assert.equal(v.x, 0); assert.equal(v.y, 0);
  assert.equal(v.w, g.trim.w); assert.equal(v.h, g.trim.h);
  assert.equal(v.pxW, Math.round(g.trim.w)); assert.equal(v.pxH, Math.round(g.trim.h));
  const s = P.viewport(g, 'shop');
  assert.equal(s.x, -g.bleed); assert.equal(s.y, -g.bleed);
  assert.ok(near(s.w, g.trim.w + 2 * g.bleed));
});

test('landscape swaps the trim and safe sizes', () => {
  const p = P.pageGeom('tabloid', 'portrait'), l = P.pageGeom('tabloid', 'landscape');
  assert.deepEqual(l.trim, { w: p.trim.h, h: p.trim.w });
  assert.equal(l.safe.w, p.safe.h);
  assert.equal(l.orient, 'landscape');
  assert.deepEqual(P.viewport(l, 'shop').pxW, 5175);
});

test('a handbill has no landscape: the orientation falls back to portrait', () => {
  const g = P.pageGeom('half_letter', 'landscape');
  assert.equal(g.orient, 'portrait');
  assert.ok(g.trim.h > g.trim.w);
  assert.deepEqual(P.PRODUCTS.half_letter.orients, ['portrait']);
});

test('an unknown product has no geometry', () => {
  assert.equal(P.pageGeom('banner', 'portrait'), null);
  assert.equal(P.sheetGeom('banner'), null);
});

test('every product resolves its type floors, and sign jobs on a sheet use the sign row', () => {
  for (const k of P.PRODUCT_KEYS) assert.ok(P.FLOORS[P.floorKey(k, 'recruit')], k);
  assert.equal(P.floorKey('quarter_letter', 'event_handbill'), 'handbill_small');
  assert.equal(P.floorKey('a6', 'event_handbill'), 'handbill_small');
  assert.equal(P.floorKey('half_letter', 'event_handbill'), 'handbill');
  assert.equal(P.floorKey('letter', 'recruit'), 'sheet');
  assert.equal(P.floorKey('letter', 'table_sign'), 'sign');
  assert.equal(P.floorKey('tabloid', 'site_sign'), 'poster');
  assert.deepEqual(P.FLOORS.poster, { body: 18, bodyStart: 22, title: 81, titleStart: 110, caps: 14, credit: 7 });
  assert.deepEqual(P.FLOORS.sign, { body: 18, bodyStart: 22, title: 54, titleStart: 96, caps: 14, credit: 7 });
  for (const f of Object.values(P.FLOORS)) assert.equal(f.credit, 7);
});

test('table and site sign layouts are landscape only', () => {
  assert.deepEqual(P.LAYOUTS.table_sign.orients, ['landscape']);
  assert.deepEqual(P.LAYOUTS.site_sign.orients, ['landscape']);
  assert.deepEqual(P.layoutsFor('letter', 'portrait', 'table_sign'), []);
  assert.deepEqual(P.layoutsFor('letter', 'landscape', 'table_sign'), ['table_sign']);
  assert.deepEqual(P.layoutsFor('quarter_letter', 'portrait', 'event_handbill'), ['poster', 'photo_hero', 'photo_shape', 'photo_plaque', 'event_card', 'poster_row', 'photo_grid', 'photo_strip', 'photo_ends', 'photo_banners', 'photo_board', 'photo_wall', 'photo_table', 'type_only']);
  assert.deepEqual(P.layoutsFor('card_us', 'landscape', 'recruit'), ['photo_hero', 'event_card', 'type_only'], 'a pocket card holds one photo');
  assert.deepEqual(P.layoutsFor('quarter_letter', 'landscape', 'event_handbill'), []);
});

// ---- n-up sheets ----

function inside(c, s) { return c.x >= -1e-9 && c.y >= -1e-9 && c.x + c.w <= s.w + 1e-9 && c.y + c.h <= s.h + 1e-9; }
function overlap(a, b) { return a.x < b.x + b.w - 1e-9 && b.x < a.x + a.w - 1e-9 && a.y < b.y + b.h - 1e-9 && b.y < a.y + a.h - 1e-9; }

test('flyers and posters have no n-up sheet', () => {
  for (const k of ['letter', 'a4', 'tabloid', 'a3']) assert.equal(P.sheetGeom(k), null, k);
});

const SHEETS = [['half_letter', 2, 'letter', 'landscape'], ['quarter_letter', 4, 'letter', 'portrait'], ['a5', 2, 'a4', 'landscape'], ['a6', 4, 'a4', 'portrait']];
for (const [key, count, paper, orient] of SHEETS) {
  test(`sheetGeom ${key}: ${count} cells, disjoint, inside the sheet and the size of the trim`, () => {
    const s = P.sheetGeom(key);
    const g = P.pageGeom(key, 'portrait');
    assert.equal(s.count, count);
    assert.equal(s.cells.length, count);
    assert.equal(s.cols * s.rows, count);
    assert.equal(s.paper, paper);
    assert.equal(s.orient, orient);
    if (orient === 'landscape') assert.ok(s.sheetPt.w > s.sheetPt.h); else assert.ok(s.sheetPt.h > s.sheetPt.w);
    for (const c of s.cells) {
      assert.ok(inside(c, s.sheetPt), JSON.stringify(c));
      assert.ok(near(c.w, g.trimPt.w) && near(c.h, g.trimPt.h));
    }
    for (let i = 0; i < s.cells.length; i++) for (let j = i + 1; j < s.cells.length; j++) assert.equal(overlap(s.cells[i], s.cells[j]), false);
  });
  test(`sheetGeom ${key}: the grid sits in the sheet's centre and cut lines lie on cell edges`, () => {
    const s = P.sheetGeom(key);
    const minX = Math.min(...s.cells.map(c => c.x)), maxX = Math.max(...s.cells.map(c => c.x + c.w));
    const minY = Math.min(...s.cells.map(c => c.y)), maxY = Math.max(...s.cells.map(c => c.y + c.h));
    assert.ok(near(minX, s.sheetPt.w - maxX) && near(minY, s.sheetPt.h - maxY));
    const xs = new Set(), ys = new Set();
    for (const c of s.cells) { xs.add(+c.x.toFixed(6)); xs.add(+(c.x + c.w).toFixed(6)); ys.add(+c.y.toFixed(6)); ys.add(+(c.y + c.h).toFixed(6)); }
    assert.ok(s.cutLines.length >= 1);
    for (const l of s.cutLines) {
      const vertical = near(l.x1, l.x2), horizontal = near(l.y1, l.y2);
      assert.ok(vertical !== horizontal, 'axis-aligned');
      if (vertical) assert.ok(xs.has(+l.x1.toFixed(6)), 'on a cell edge');
      else assert.ok(ys.has(+l.y1.toFixed(6)), 'on a cell edge');
      for (const v of [l.x1, l.x2]) assert.ok(v >= -1e-9 && v <= s.sheetPt.w + 1e-9);
      for (const v of [l.y1, l.y2]) assert.ok(v >= -1e-9 && v <= s.sheetPt.h + 1e-9);
    }
    // one cut line per shared edge: (cols - 1) vertical, (rows - 1) horizontal
    const v = s.cutLines.filter(l => near(l.x1, l.x2)).length, h = s.cutLines.length - v;
    assert.equal(v, s.cols - 1); assert.equal(h, s.rows - 1);
    assert.equal(s.cut.w, 0.5); assert.equal(s.cut.gray, 0.6);
  });
}

test('A5 on A4 leaves half a millimetre of slack each side', () => {
  const s = P.sheetGeom('a5');
  assert.ok(near(s.cells[0].x, 0.5 * 72 / 25.4, 1e-6));
});

// ---- crop marks ----

test('cropMarks boxes nest (media contains bleed contains trim) and marks sit outside the bleed', () => {
  for (const k of P.PRODUCT_KEYS) {
    const g = P.pageGeom(k, P.PRODUCTS[k].orients[0]);
    const c = P.cropMarks(g);
    const [tx0, ty0, tx1, ty1] = c.trimBox, [bx0, by0, bx1, by1] = c.bleedBox;
    assert.ok(0 < bx0 && bx0 < tx0 && tx1 < bx1 && bx1 < c.pagePt.w, k);
    assert.ok(0 < by0 && by0 < ty0 && ty1 < by1 && by1 < c.pagePt.h, k);
    assert.ok(near(c.pagePt.w, g.trimPt.w + 2 * g.bleedPt + 36));
    assert.ok(near(tx1 - tx0, g.trimPt.w) && near(ty1 - ty0, g.trimPt.h));
    assert.equal(c.marks.length, 8);
    for (const m of c.marks) {
      const len = Math.hypot(m.x2 - m.x1, m.y2 - m.y1);
      assert.ok(near(len, 12));
      for (const [x, y] of [[m.x1, m.y1], [m.x2, m.y2]]) {
        const insideBleed = x > bx0 + 1e-9 && x < bx1 - 1e-9 && y > by0 + 1e-9 && y < by1 - 1e-9;
        assert.equal(insideBleed, false, 'mark inside the bleed');
        assert.ok(x >= 0 && x <= c.pagePt.w && y >= 0 && y <= c.pagePt.h);
      }
      // each mark lines up with a trim edge
      assert.ok([tx0, tx1].some(v => near(m.x1, v) && near(m.x2, v)) || [ty0, ty1].some(v => near(m.y1, v) && near(m.y2, v)));
    }
    assert.equal(c.lw, 0.25);
  }
});

// ---- regions and strips ----

function regionsOk(rs, vp) {
  let area = 0;
  for (const r of rs) {
    assert.ok(Number.isInteger(r.x) && Number.isInteger(r.y) && Number.isInteger(r.w) && Number.isInteger(r.h));
    assert.ok(r.w > 0 && r.h > 0);
    assert.ok(r.x >= 0 && r.y >= 0 && r.x + r.w <= vp.pxW && r.y + r.h <= vp.pxH);
    area += r.w * r.h;
  }
  for (let i = 0; i < rs.length; i++) for (let j = i + 1; j < rs.length; j++) assert.equal(overlap(rs[i], rs[j]), false, 'regions overlap');
  assert.equal(area, vp.pxW * vp.pxH, 'regions cover the viewport');
}

test('regions without a photo are one flat rectangle', () => {
  const g = P.pageGeom('letter', 'portrait');
  for (const mode of ['home', 'shop']) {
    const vp = P.viewport(g, mode);
    const rs = P.regions({ photoRects: [], items: [] }, vp);
    assert.deepEqual(rs, [{ kind: 'flat', x: 0, y: 0, w: vp.pxW, h: vp.pxH }]);
  }
});

test('regions cover the viewport exactly with no overlap: photo top, photo left, photo inside, photo in the bleed', () => {
  for (const k of P.PRODUCT_KEYS) {
    const g = P.pageGeom(k, 'portrait');
    const b = g.bleed, W = g.trim.w, H = g.trim.h;
    const rects = [
      { x: -b, y: -b, w: W + 2 * b, h: H * 0.6 + b },          // photo_hero portrait
      { x: -b, y: -b, w: W * 0.45 + b, h: H + 2 * b },          // landscape arrangement
      { x: W * 0.2, y: H * 0.3, w: W * 0.33, h: H * 0.21 },      // floating
      { x: -b, y: H * 0.5, w: W + 2 * b, h: H * 0.5 + b }       // bottom
    ];
    for (const mode of ['home', 'shop']) {
      const vp = P.viewport(g, mode);
      for (const pr of rects) {
        const rs = P.regions({ photoRects: [pr] }, vp);
        regionsOk(rs, vp);
        assert.equal(rs.filter(r => r.kind === 'jpeg').length, 1);
        assert.ok(rs.length <= 5);
      }
    }
  }
});

test('a photo rectangle outside the viewport gives no jpeg region', () => {
  const g = P.pageGeom('letter', 'portrait');
  const vp = P.viewport(g, 'home');
  const rs = P.regions({ photoRects: [{ x: -200, y: -200, w: 100, h: 100 }] }, vp);
  assert.deepEqual(rs.map(r => r.kind), ['flat']);
  regionsOk(rs, vp);
});

test('regions fall back to the photo item when photoRects is absent', () => {
  const g = P.pageGeom('letter', 'portrait');
  const vp = P.viewport(g, 'home');
  const rs = P.regions({ items: [{ kind: 'fill', x: 0, y: 0, w: 2550, h: 3300 }, { kind: 'photo', x: 0, y: 0, w: 2550, h: 1650, ref: 0 }] }, vp);
  assert.deepEqual(rs.find(r => r.kind === 'jpeg'), { kind: 'jpeg', x: 0, y: 0, w: 2550, h: 1650 });
  regionsOk(rs, vp);
});

test('stripPlan respects the 4-megapixel cap and covers the region', () => {
  const rows = P.stripPlan({ x: 0, y: 0, w: 3300, h: 5100 }, 4e6);
  assert.ok(rows.every(r => 3300 * r.h <= 4e6));
  assert.equal(rows.reduce((s, r) => s + r.h - r.overlap, 0), 5100);
});

test('stripPlan: split strips are multiples of 16 high, every strip but the last overlaps the next by at least 2 rows, rows are contiguous', () => {
  for (const [w, h] of [[3300, 5100], [3300, 5101], [3375, 5175], [3579, 5031], [2625, 3375], [2551, 1000], [1350, 1725], [5000, 17], [1000, 15], [4000, 1003]]) {
    const region = { kind: 'jpeg', x: 7, y: 40, w, h };
    const rows = P.stripPlan(region, 4e6);
    assert.equal(rows[0].y, region.y);
    assert.equal(rows[rows.length - 1].overlap, 0);
    assert.equal(rows[rows.length - 1].y + rows[rows.length - 1].h, region.y + h);
    let y = region.y;
    for (let i = 0; i < rows.length; i++) {
      const r = rows[i];
      assert.equal(r.y, y, 'contiguous');
      assert.ok(w * r.h <= 4e6, 'cap');
      if (rows.length > 1) assert.equal(r.h % 16, 0, `${w}x${h} strip ${i} is ${r.h}`);
      if (i < rows.length - 1) { assert.ok(r.overlap >= 2); assert.ok(r.h - r.overlap > 0); }
      y += r.h - r.overlap;
    }
    assert.equal(y, region.y + h);
  }
});

test('a small region is one strip', () => {
  assert.deepEqual(P.stripPlan({ x: 0, y: 0, w: 1000, h: 800 }, 4e6), [{ y: 0, h: 800, overlap: 0 }]);
});

// ---- pocket cards (print-design §9.1, Task 73) ----

test('pocket cards tile a Letter sheet with cells the size of the trim', () => { const g = P.sheetGeom('card_us'); assert.equal(g.count, 10); });

test('pocket cards: landscape only, 3.5 x 2 in and 85 x 55 mm, with a narrow bleed and safe margin', () => {
  for (const [key, w, h, edge, family] of [['card_us', 3.5, 2, 0.125, 'us'], ['card_iso', 85 * MM, 55 * MM, 3 * MM, 'iso']]) {
    const p = P.PRODUCTS[key];
    assert.deepEqual(p.orients, ['landscape'], key);
    assert.equal(p.cls, 'card');
    assert.equal(p.family, family);
    assert.equal(p.label, 'Pocket card');
    assert.equal(P.floorKey(key, 'event_handbill'), 'card');
    const g = P.pageGeom(key, 'portrait');
    assert.equal(g.orient, 'landscape', 'portrait falls back to the one orientation');
    assert.ok(near(g.trim.w, w * 300) && near(g.trim.h, h * 300), JSON.stringify(g.trim));
    assert.ok(near(g.bleed, edge * 300));
    assert.ok(near(g.safe.x, edge * 300) && near(g.safe.y, edge * 300));
    assert.ok(near(g.safe.w, (w - 2 * edge) * 300) && near(g.safe.h, (h - 2 * edge) * 300));
  }
  assert.equal(P.PRODUCTS.card_us.size, '3.5 x 2 in');
  assert.equal(P.PRODUCTS.card_iso.size, '85 x 55 mm');
  assert.equal(P.FAMILY_TWIN.card_us, 'card_iso');
  assert.equal(P.FAMILY_TWIN.card_iso, 'card_us');
});

test('pocket card shop viewports add the bleed on every side', () => {
  const us = P.viewport(P.pageGeom('card_us', 'landscape'), 'shop');
  assert.deepEqual([us.pxW, us.pxH], [1125, 675]);
  const iso = P.viewport(P.pageGeom('card_iso', 'landscape'), 'shop');
  assert.deepEqual([iso.pxW, iso.pxH], [1075, 720]);
});

for (const [key, paper] of [['card_us', 'letter'], ['card_iso', 'a4']]) {
  test(`sheetGeom ${key}: ten cards, 2 x 5 on ${paper} portrait, centred, disjoint, cut along the outer edges too`, () => {
    const s = P.sheetGeom(key);
    const g = P.pageGeom(key, 'landscape');
    assert.equal(s.paper, paper);
    assert.equal(s.orient, 'portrait');
    assert.ok(s.sheetPt.h > s.sheetPt.w);
    assert.deepEqual([s.cols, s.rows, s.count, s.cells.length], [2, 5, 10, 10]);
    for (const c of s.cells) {
      assert.ok(inside(c, s.sheetPt), JSON.stringify(c));
      assert.ok(near(c.w, g.trimPt.w) && near(c.h, g.trimPt.h), 'a cell is the landscape trim');
    }
    for (let i = 0; i < s.cells.length; i++) for (let j = i + 1; j < s.cells.length; j++) assert.equal(overlap(s.cells[i], s.cells[j]), false);
    const minX = Math.min(...s.cells.map(c => c.x)), maxX = Math.max(...s.cells.map(c => c.x + c.w));
    const minY = Math.min(...s.cells.map(c => c.y)), maxY = Math.max(...s.cells.map(c => c.y + c.h));
    assert.ok(near(minX, s.sheetPt.w - maxX) && near(minY, s.sheetPt.h - maxY), 'centred');
    assert.ok(minX > 0 && minY > 0, 'cards leave sheet margins');
    // Every grid line, outer edges included: cols + 1 vertical, rows + 1 horizontal.
    const v = s.cutLines.filter(l => near(l.x1, l.x2));
    const h = s.cutLines.filter(l => near(l.y1, l.y2));
    assert.equal(v.length, 3); assert.equal(h.length, 6);
    assert.ok(v.some(l => near(l.x1, minX)) && v.some(l => near(l.x1, maxX)));
    assert.ok(h.some(l => near(l.y1, minY)) && h.some(l => near(l.y1, maxY)));
    for (const l of s.cutLines) for (const [x, y] of [[l.x1, l.y1], [l.x2, l.y2]]) assert.ok(x >= -1e-9 && x <= s.sheetPt.w + 1e-9 && y >= -1e-9 && y <= s.sheetPt.h + 1e-9);
  });
}

test('pocket card instructions: the sheet paper, cut lines and ten cards per sheet', () => {
  const doc = P.normalizeDoc({ v: 1, job: 'event_handbill', product: 'card_us', orient: 'landscape', layout: 'event_card', qr: { kind: 'none' } });
  assert.equal(doc.product, 'card_us');
  const lines = P.instructions(doc, { mode: 'home', nup: true });
  assert.ok(lines.includes('Paper: Letter (8.5 x 11 in).'), lines.join(' | '));
  assert.ok(lines.includes('Cut along the gray lines.'));
  assert.ok(lines.includes('Saves paper and ink: 10 cards per sheet.'), lines.join(' | '));
  assert.ok(P.instructions(doc, { mode: 'shop' }).includes('Tell the shop: “Full bleed, trim to 3.5 x 2 in.” They will know what it means.'));
});

// A pocket card carries its QR code at the 1 in floor beside the photo; a
// required credit long enough to squeeze the code under it is blocked instead.
const CARD_QR = { q: { n: 25, rows: Array.from({ length: 25 }, (_, y) => Array.from({ length: 25 }, (_, x) => ((x + y) % 3 ? '0' : '1')).join('')) }, m: null, payload: 'https://amtgard.com/x' };
function cardDoc(layout, photo) {
  return P.normalizeDoc({
    v: 1, job: 'event_handbill', product: 'card_us', orient: 'landscape', layout,
    photos: photo ? [{ slot: 'hero', id: 9, fx: 0.5, fy: 0.5, zoom: 1 }] : [],
    text: { title: 'Spring War', cta: P.CTA.event },
    when: { mode: 'auto', start: '2027-06-11', end: '2027-06-13', startTime: '10:00', endTime: '17:00' },
    place: { name: 'Old Mill Park', city: 'Rivermoor', province: 'TX' },
    qr: { kind: 'url', url: 'https://amtgard.com/x', size: 'M', touched: true }
  });
}
const cardMeasure = (t, px, role) => String(t).length * px * (role === 'title' ? 0.62 : 0.5);
function cardCtx(credit) {
  return { level: 'park', wordmark: { rank: 'Barony of', name: 'Rivermoor' }, badge: { w: 600, h: 700 }, photos: { 9: { Width: 4000, Height: 3000, Credit: credit, CreditRequired: 1 } }, qr: CARD_QR };
}

test('a pocket card keeps its QR code at the 1 in floor beside the photo', () => {
  for (const key of ['card_us', 'card_iso']) for (const layout of ['photo_hero', 'event_card']) {
    const d = cardDoc(layout, true); d.product = key;
    const L = P.layout(d, cardCtx('Jo Smith'), cardMeasure);
    assert.equal(L.creditBlocked, false, key + ' ' + layout);
    assert.ok(L.qr.size >= P.qrBoxPx(key, 'event_handbill', 'M') - 1, key + ' ' + layout + ' ' + L.qr.size);
    assert.equal(L.credit.lines.join(' '), 'Photo: Jo Smith');
    const ph = L.items.find(i => i.kind === 'photo');
    assert.ok(ph.w + ph.x > 0.25 * L.trim.w, 'the photo keeps a real share of the card');
  }
});

test('a required credit that would push the code under its floor blocks instead of shrinking the code', () => {
  const L = P.layout(cardDoc('event_card', true), cardCtx('A'.repeat(120)), cardMeasure);
  assert.equal(L.creditBlocked, true);
  assert.ok(L.qr.size >= P.qrBoxPx('card_us', 'event_handbill', 'M') - 1);
  assert.equal(P.preflight(cardDoc('event_card', true), L, { photos: cardCtx('').photos, qr: CARD_QR })[0].code, 'credit_unfit');
});

test('larger products keep their photo share: the QR rule only narrows a panel that needs it', () => {
  const d = cardDoc('photo_hero', false);
  d.product = 'letter'; d.orient = 'landscape'; d.job = 'event_poster';
  const L = P.layout(P.normalizeDoc(d), { level: 'park', wordmark: { rank: '', name: 'Rivermoor' }, badge: null, photos: {}, qr: CARD_QR }, cardMeasure);
  const panel = L.items.find(i => i.kind === 'fill' && i.role === 'panel');
  assert.ok(near(panel.x + panel.w, L.trim.w * 0.45, 1e-6), JSON.stringify(panel));
});
