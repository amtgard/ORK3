const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const near = (a, b, eps, msg) => assert.ok(Math.abs(a - b) <= eps, (msg || '') + ' expected ' + b + ' got ' + a);
const inside = (c, W, H) => {
  assert.ok(c.x >= 0 && c.y >= 0, 'crop starts inside the image');
  assert.ok(c.x + c.w <= W + 1e-9 && c.y + c.h <= H + 1e-9, 'crop ends inside the image');
};

test('SIZES carries every exact output size, in groups', () => {
  const px = {};
  for (const [k, z] of Object.entries(C.SIZES)) px[k] = [z.w, z.h, z.group];
  assert.deepEqual(px, {
    ig_square: [1080, 1080, 'posts'], ig_portrait: [1080, 1350, 'posts'], story: [1080, 1920, 'posts'],
    landscape: [1200, 630, 'posts'], ig_landscape: [1080, 566, 'posts'], pinterest: [1000, 1500, 'posts'],
    fb_cover: [1640, 624, 'covers'], fb_event: [1920, 1005, 'covers'], fb_group: [1640, 856, 'covers'],
    x_header: [1500, 500, 'covers'], linkedin_banner: [1584, 396, 'covers'], yt_banner: [2560, 1440, 'covers'],
    discord_banner: [960, 540, 'covers'], profile: [1080, 1080, 'profile']
  });
  assert.equal(C.SIZES.ig_square.label, 'Instagram square');
  assert.equal(C.SIZES.landscape.label, 'Facebook / X landscape');
  assert.deepEqual(C.SIZES.yt_banner.safe, { w: 1546, h: 423 });
  assert.equal(C.SIZES.profile.circle, true);
  assert.equal(C.SIZES.profile.frame, 'none');
  assert.deepEqual(C.SIZE_GROUPS.map(g => g.key), ['posts', 'covers', 'profile']);
  for (const z of Object.values(C.SIZES)) assert.ok(C.SIZE_GROUPS.some(g => g.key === z.group));
});

test('contentBox: the safe area, the circle\'s inscribed square, else the canvas', () => {
  assert.deepEqual(C.contentBox('yt_banner'), { x: 507, y: 508.5, w: 1546, h: 423 });
  const p = C.contentBox('profile');
  near(p.w, 1080 / Math.SQRT2, 1e-9); near(p.x, (1080 - p.w) / 2, 1e-9);
  assert.deepEqual(C.contentBox('x_header'), { x: 330, y: 0, w: 1170, h: 500 });
});

test('initialCrop: 4000x3000 to ig_square centred is the middle 3000x3000', () => {
  const s = C.SIZES.ig_square;
  assert.deepEqual(C.initialCrop(4000, 3000, s.w, s.h, 0.5, 0.5), { x: 500, y: 0, w: 3000, h: 3000 });
});

test('initialCrop: focal (0,0) clamps to the top-left corner', () => {
  const s = C.SIZES.ig_square;
  const c = C.initialCrop(4000, 3000, s.w, s.h, 0, 0);
  assert.equal(c.x, 0);
  assert.equal(c.y, 0);
});

test('initialCrop: focal (1,1) clamps to the far edge', () => {
  const c = C.initialCrop(4000, 3000, 1080, 1080, 1, 1);
  assert.equal(c.x, 1000);
  assert.equal(c.y, 0);
});

test('initialCrop: story from a landscape image keeps 9:16 within 1px', () => {
  const s = C.SIZES.story;
  const c = C.initialCrop(4000, 3000, s.w, s.h, 0.5, 0.5);
  assert.equal(c.h, 3000);
  near(c.w, c.h * 1080 / 1920, 1, 'width');
  inside(c, 4000, 3000);
});

test('initialCrop: landscape from a portrait image uses the full width', () => {
  const s = C.SIZES.landscape;
  const c = C.initialCrop(3000, 4000, s.w, s.h, 0.5, 0.2);
  assert.equal(c.w, 3000);
  near(c.h, 3000 * 630 / 1200, 1e-9, 'height');
  inside(c, 3000, 4000);
});

test('panCrop moves the crop and clamps it inside the image', () => {
  const c = { x: 500, y: 0, w: 3000, h: 3000 };
  assert.deepEqual(C.panCrop(c, 200, 50, 4000, 3000), { x: 700, y: 0, w: 3000, h: 3000 });
  assert.deepEqual(C.panCrop(c, 9999, 0, 4000, 3000), { x: 1000, y: 0, w: 3000, h: 3000 });
  assert.deepEqual(C.panCrop(c, -9999, -9999, 4000, 3000), { x: 0, y: 0, w: 3000, h: 3000 });
  assert.deepEqual(c, { x: 500, y: 0, w: 3000, h: 3000 }, 'the input is not mutated');
});

test('zoomCrop: zooming in by 2 halves the crop around the anchor point', () => {
  const c = { x: 500, y: 0, w: 3000, h: 3000 };
  const z = C.zoomCrop(c, 2, 2000, 1500, 4000, 3000, 1080, 1080);
  assert.deepEqual(z, { x: 1250, y: 750, w: 1500, h: 1500 });
});

test('zoomCrop: zoom-in is capped at crop.w >= outW/4', () => {
  const c = { x: 500, y: 0, w: 3000, h: 3000 };
  const z = C.zoomCrop(c, 1000, 2000, 1500, 4000, 3000, 1080, 1080);
  assert.equal(z.w, 270);
  assert.equal(z.h, 270);
  inside(z, 4000, 3000);
});

test('zoomCrop: zoom-out is capped at the full image and keeps the ratio', () => {
  const c = { x: 1250, y: 750, w: 1500, h: 1500 };
  const z = C.zoomCrop(c, 0.01, 4000, 3000, 4000, 3000, 1080, 1080);
  assert.equal(z.w, 3000);
  assert.equal(z.h, 3000);
  inside(z, 4000, 3000);
  const s = C.zoomCrop({ x: 0, y: 0, w: 900, h: 1600 }, 0.01, 0, 0, 4000, 3000, 1080, 1920);
  assert.equal(s.h, 3000);
  near(s.w / s.h, 1080 / 1920, 1e-9, 'ratio');
  inside(s, 4000, 3000);
});

test('zoomCrop: an anchor at the edge clamps the result inside the image', () => {
  const c = { x: 1000, y: 0, w: 3000, h: 3000 };
  const z = C.zoomCrop(c, 1.5, 4000, 3000, 4000, 3000, 1080, 1080);
  near(z.w, 2000, 1e-9, 'w');
  inside(z, 4000, 3000);
});
