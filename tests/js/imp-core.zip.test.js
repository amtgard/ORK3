const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const enc = (s) => new TextEncoder().encode(s);

// Minimal store-only reader: walk the local file headers, cross-check the central directory.
function unzip(buf) {
  const v = new DataView(buf.buffer, buf.byteOffset, buf.byteLength);
  const out = [];
  let p = 0;
  while (v.getUint32(p, true) === 0x04034b50) {
    const flags = v.getUint16(p + 6, true);
    const method = v.getUint16(p + 8, true);
    const crc = v.getUint32(p + 14, true);
    const csize = v.getUint32(p + 18, true);
    const usize = v.getUint32(p + 22, true);
    const nlen = v.getUint16(p + 26, true);
    const xlen = v.getUint16(p + 28, true);
    const name = new TextDecoder().decode(buf.subarray(p + 30, p + 30 + nlen));
    const start = p + 30 + nlen + xlen;
    const data = buf.slice(start, start + csize);
    out.push({ name, data, flags, method, crc, csize, usize, offset: p });
    p = start + csize;
  }
  const cdStart = p;
  let n = 0;
  while (v.getUint32(p, true) === 0x02014b50) {
    const e = out[n++];
    assert.equal(v.getUint32(p + 16, true), e.crc, 'central crc');
    assert.equal(v.getUint32(p + 42, true), e.offset, 'central offset');
    const nlen = v.getUint16(p + 28, true);
    const xlen = v.getUint16(p + 30, true);
    const clen = v.getUint16(p + 32, true);
    p += 46 + nlen + xlen + clen;
  }
  assert.equal(n, out.length, 'one central entry per file');
  assert.equal(v.getUint32(p, true), 0x06054b50, 'end of central directory');
  assert.equal(v.getUint16(p + 10, true), out.length);
  assert.equal(v.getUint32(p + 12, true), p - cdStart, 'central directory size');
  assert.equal(v.getUint32(p + 16, true), cdStart, 'central directory offset');
  assert.equal(p + 22, buf.length, 'nothing after the end record');
  return out;
}

test('crc32 known answers', () => {
  assert.equal(C.crc32(enc('abc')), 0x352441c2);
  assert.equal(C.crc32(new Uint8Array(0)), 0);
  assert.equal(C.crc32(enc('The quick brown fox jumps over the lazy dog')), 0x414fa339);
});

test('zipStore round-trips names and bytes, stored with CRC-32', () => {
  const big = new Uint8Array(70000);
  for (let i = 0; i < big.length; i++) big[i] = (i * 31 + 7) & 255;
  const files = [
    { name: 'ig_square.jpg', data: enc('abc') },
    { name: 'story.jpg', data: big },
    { name: 'empty.txt', data: new Uint8Array(0) },
    { name: 'Crônica é.jpg', data: enc('utf8 name') }
  ];
  const z = C.zipStore(files);
  assert.ok(z instanceof Uint8Array);
  const got = unzip(z);
  assert.deepEqual(got.map(f => f.name), files.map(f => f.name));
  got.forEach((f, i) => {
    assert.equal(f.method, 0, 'stored');
    assert.equal(f.flags & 0x0800, 0x0800, 'UTF-8 names flag');
    assert.equal(f.csize, files[i].data.length);
    assert.equal(f.usize, files[i].data.length);
    assert.deepEqual(f.data, files[i].data);
    assert.equal(f.crc, C.crc32(files[i].data));
  });
  assert.equal(got[0].crc, 0x352441c2);
});

test('zipStore output is deterministic', () => {
  const files = [{ name: 'a.jpg', data: enc('abc') }];
  assert.deepEqual(C.zipStore(files), C.zipStore(files));
});

test('zipStore with no files is just the end record', () => {
  const z = C.zipStore([]);
  assert.equal(z.length, 22);
  assert.deepEqual(unzip(z), []);
});

test('downsizePlan: five quality steps, then the scale shrinks by 0.85 each attempt', () => {
  assert.deepEqual(C.downsizePlan(0), { quality: 0.9, scale: 1 });
  assert.deepEqual(C.downsizePlan(1), { quality: 0.85, scale: 1 });
  assert.deepEqual(C.downsizePlan(3), { quality: 0.75, scale: 1 });
  assert.equal(C.downsizePlan(4).quality, 0.7);
  assert.equal(C.downsizePlan(4).scale, 1);
  assert.equal(C.downsizePlan(5).quality, 0.7);
  assert.ok(Math.abs(C.downsizePlan(5).scale - 0.85) < 1e-12);
  assert.ok(Math.abs(C.downsizePlan(6).scale - 0.7225) < 1e-12);
  assert.deepEqual(C.downsizePlan(-3), { quality: 0.9, scale: 1 });
});

test('zipStore stamps the given date (local time) in both headers; the default stays 2026-01-01', () => {
  const files = [{ name: 'a.jpg', data: enc('abc') }];
  const stamp = (z, at) => { const v = new DataView(z.buffer); return [v.getUint16(at, true), v.getUint16(at + 2, true)]; };
  const cdAt = (z) => 30 + 5 + 3; // after the one local header + name + data
  // Default (no date): 00:00:00, 2026-01-01.
  const d0 = C.zipStore(files);
  assert.deepEqual(stamp(d0, 10), [0, ((2026 - 1980) << 9) | (1 << 5) | 1]);
  // 2026-12-07 14:30:11 local -> seconds are stored in 2s units (11 -> 5).
  const z = C.zipStore(files, new Date(2026, 11, 7, 14, 30, 11));
  const time = (14 << 11) | (30 << 5) | 5;
  const date = ((2026 - 1980) << 9) | (12 << 5) | 7;
  assert.deepEqual(stamp(z, 10), [time, date], 'local header');
  assert.deepEqual(stamp(z, cdAt(z) + 12), [time, date], 'central header');
  // An invalid date falls back to the fixed stamp; years before 1980 clamp to 1980-01-01.
  assert.deepEqual(C.zipStore(files, new Date(NaN)), d0);
  assert.deepEqual(stamp(C.zipStore(files, new Date(1975, 5, 1)), 10), [0, (1 << 5) | 1]);
});
