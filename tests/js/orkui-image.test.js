// The image preparation used before every upload (orkPrepareImage, in orkui.js).
// orkui.js carries jQuery and needs a page, so only the marked block is evaluated,
// with a stand-in canvas whose encoded size follows its area.
//
//     node --test tests/js/orkui-image.test.js

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '../../orkui/template/default/script/orkui.js'), 'utf8');
const BLOCK = SOURCE.slice(SOURCE.indexOf('// ---- Image preparation'), SOURCE.indexOf('// ---- end image preparation'));

// bytesPerPixel: {'image/png': n, 'image/jpeg': n} (jpeg scales with quality)
function load({ bytesPerPixel = {}, alpha = 255, nullBlob = false } = {}) {
  const encodes = [];
  const draws = [];
  const sandbox = {
    URL: { createObjectURL: f => f, revokeObjectURL() {} },
    // Loads at once; a file without a picture cannot be read.
    Image: class {
      set src(f) {
        if (!f.picture) { this.onerror(); return; }
        Object.assign(this, f.picture);
        this.onload();
      }
    },
    document: {
      createElement: () => ({
        width: 0,
        height: 0,
        getContext() {
          const canvas = this;
          return {
            drawImage: (from, x, y, w, h) => draws.push({ x, y, w, h, to: [canvas.width, canvas.height] }),
            getImageData: () => ({ data: [0, 0, 0, alpha] }),
          };
        },
        toBlob(done, type, quality) {
          const factor = type === 'image/jpeg' ? quality : 1;
          const size = Math.round(this.width * this.height * (bytesPerPixel[type] ?? 0.1) * factor);
          encodes.push({ type, quality, w: this.width, h: this.height, size });
          done(nullBlob ? null : { type, size });
        },
      }),
    },
  };
  vm.createContext(sandbox);
  vm.runInContext(BLOCK, sandbox);
  return { lib: sandbox, encodes, draws };
}

const LIMIT = 2097152 - 65536;
const picture = (w, h) => ({ naturalWidth: w, naturalHeight: h });
const file = (type, size) => ({ type, size, name: 'arms' });

function prepare(env, f, opts) {
  const out = { ok: [], err: [] };
  env.lib.orkPrepareImage(f, opts, (blob, w, h, changed) => out.ok.push({ blob, w, h, changed }), m => out.err.push(m));
  return out;
}

test('fit scales the longest edge down and never up', () => {
  const { lib } = load();
  assert.deepEqual({ ...lib.orkImageFit(4000, 3000, 1600) }, { w: 1600, h: 1200 });
  assert.deepEqual({ ...lib.orkImageFit(800, 600, 1600) }, { w: 800, h: 600 });
});

test('a big shrink halves before the final step', () => {
  const { lib } = load();
  const steps = Array.from(lib.orkImageSteps(8000, 6000, 1600, 1200), s => `${s.w}x${s.h}`);
  assert.deepEqual(steps, ['4000x3000', '2000x1500', '1600x1200']);
});

test('format follows transparency, then the source', () => {
  const { lib } = load();
  assert.equal(lib.orkImageFormat('image/png', true), 'png');
  assert.equal(lib.orkImageFormat('image/jpeg', false), 'jpeg');
  assert.equal(lib.orkImageFormat('image/png', false), 'png-if-fits');
  assert.equal(lib.orkImageFormat('image/gif', false), 'png-if-fits');
});

test('the upload name follows the blob type', () => {
  const { lib } = load();
  assert.equal(lib.orkImageFileName('my.arms.gif', { type: 'image/png' }), 'my.arms.png');
  assert.equal(lib.orkImageFileName('', { type: 'image/jpeg' }), 'image.jpg');
});

test('a file within the limit and not cropped is left alone', () => {
  const env = load();
  const f = file('image/png', LIMIT);
  assert.equal(prepare(env, f, {}).ok[0].blob, f);
  const whole = prepare(env, f, { source: picture(5000, 5000), crop: { x: 0, y: 0, w: 5000, h: 5000 } });
  assert.equal(whole.ok[0].blob, f);
  assert.equal(env.encodes.length, 0);
});

test('a small file with too many pixels is resized', () => {
  const env = load({ bytesPerPixel: { 'image/png': 0.1 } });
  const f = { ...file('image/png', 600e3), picture: picture(8000, 6000) };
  const [ok] = prepare(env, f, {}).ok;
  assert.deepEqual([ok.w, ok.h, ok.changed], [1600, 1200, true]);
  const within = { ...file('image/png', 600e3), picture: picture(8000, 5000) };
  assert.equal(prepare(env, within, {}).ok[0].blob, within);
});

test('a small file the browser cannot read is left to the server', () => {
  const env = load();
  assert.equal(prepare(env, file('image/png', 1000), {}).ok[0].changed, false);
  assert.equal(prepare(env, file('image/png', 5e6), {}).err.length, 1);
});

test('the pixel limit is the server\'s', () => {
  const php = fs.readFileSync(path.join(__dirname, '../../system/lib/ork3/class.ImageUpload.php'), 'utf8');
  assert.equal(load().lib.ORK_IMAGE_MAX_PIXELS, Number(/MAX_PIXELS\s*=\s*(\d+)/.exec(php)[1]));
});

test('a JPEG gives up quality in steps, then size', () => {
  const env = load({ bytesPerPixel: { 'image/jpeg': 1.5 } });
  const out = prepare(env, file('image/jpeg', 5e6), { source: picture(4000, 3000) });
  assert.deepEqual(env.encodes.map(e => [e.quality, e.w > 1500]), [[0.95, true], [0.9, true], [0.85, true], [0.85, false]]);
  assert.ok(out.ok[0].blob.size <= LIMIT);
  assert.equal(out.err.length, 0);
});

test('a transparent PNG over the limit lands close under it, redrawn from the original', () => {
  const env = load({ bytesPerPixel: { 'image/png': 2 }, alpha: 0 });
  const out = prepare(env, file('image/png', 5e6), { source: picture(1600, 1600) });
  const blob = out.ok[0].blob;
  assert.equal(blob.type, 'image/png');
  assert.ok(blob.size <= LIMIT && blob.size > LIMIT * 0.85, String(blob.size));
  assert.equal(env.draws.filter(d => d.w === 1600).length, env.encodes.length, 'every attempt starts from the original');
});

test('an opaque PNG stays PNG while small and becomes JPEG otherwise', () => {
  const small = load({ bytesPerPixel: { 'image/png': 0.1 } });
  assert.equal(prepare(small, file('image/png', 5e6), { source: picture(3000, 3000) }).ok[0].blob.type, 'image/png');
  const large = load({ bytesPerPixel: { 'image/png': 0.9 } });
  assert.equal(prepare(large, file('image/png', 5e6), { source: picture(3000, 3000) }).ok[0].blob.type, 'image/jpeg');
});

test('a crop is drawn from its rectangle and not enlarged', () => {
  const env = load();
  const out = prepare(env, file('image/jpeg', 100), { source: picture(4000, 3000), crop: { x: 10.4, y: 20, w: 500, h: 500 } });
  assert.deepEqual({ ...env.draws[0] }, { x: 10, y: 20, w: 500, h: 500, to: [500, 500] });
  assert.equal(out.ok[0].changed, true);
});

test('a failed encode reports one error', () => {
  const env = load({ nullBlob: true });
  const out = prepare(env, file('image/jpeg', 5e6), { source: picture(4000, 3000) });
  assert.equal(out.err.length, 1);
  assert.equal(out.ok.length, 0);
});

test('an image that never fits gives up with one error', () => {
  const env = load({ bytesPerPixel: { 'image/png': 1e7 }, alpha: 0 });
  const out = prepare(env, file('image/png', 5e6), { source: picture(2000, 2000) });
  assert.equal(out.err.length, 1);
  assert.equal(out.ok.length, 0);
});
