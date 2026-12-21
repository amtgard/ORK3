'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-site-map/esm-core.js');

const rect = { left: 100, top: 50, width: 800, height: 400 };

test('percent from a point', () => {
    assert.deepEqual(C.percentFromPoint(500, 250, rect), { x: 50, y: 50 });
    assert.deepEqual(C.percentFromPoint(99, 49, rect), { x: 0, y: 0 });
    assert.deepEqual(C.percentFromPoint(1000, 1000, rect), { x: 100, y: 100 });
    assert.equal(C.percentFromPoint(100 + 800 * 0.204567, 50, rect).x, 20.457);
});

test('same percent, same proportional point at 320, 768, 1920', () => {
    for (const W of [320, 768, 1920]) {
        const p = C.pointFromPercent(20.45, 10.32, W, W * 0.6);
        assert.ok(Math.abs(p.ax / W - 0.2045) < 1e-9);
    }
});

test('zoom does not change percent', () => {
    const big = { left: 100, top: 50, width: 1600, height: 800 };
    const a = C.percentFromPoint(100 + 800 * 0.3, 50 + 400 * 0.6, rect);
    const b = C.percentFromPoint(100 + 1600 * 0.3, 50 + 800 * 0.6, big);
    assert.deepEqual(a, b);
});

test('grab offset keeps the marker still', () => {
    const cx = 100 + 800 * 0.3 + 7, cy = 50 + 400 * 0.4 - 5;
    const g = C.grabOffset(cx, cy, rect, 30, 40);
    assert.deepEqual(C.dragPercent(cx, cy, rect, g), { x: 30, y: 40 });
});

test('keyboard steps stop at the edges', () => {
    assert.equal(C.stepPercent(99.5, 1), 100);
    assert.equal(C.stepPercent(0.05, -0.1), 0);
    assert.deepEqual(C.keyStep('ArrowLeft', true), { dx: -0.1, dy: 0 });
    assert.deepEqual(C.keyStep('ArrowDown', false), { dx: 0, dy: 1 });
    assert.equal(C.keyStep('a', false), null);
});

test('zoom about a point keeps it still', () => {
    const scroll = 200, f = 300, z = 1, z2 = 2, pad = 16;
    const before = (scroll + f - pad) / z;
    const after = (C.zoomScroll(scroll, f, z, z2, pad) + f - pad) / z2;
    assert.ok(Math.abs(before - after) < 1e-9);
});

test('fitZoom', () => {
    assert.equal(C.fitZoom(1000, 800, 2000, 1000), 1);
    assert.equal(C.fitZoom(1000, 700, 1000, 3000), ((700 - 32) * 1000 / 3000 + 32) / 1000);
});

test('nextZoom steps and clamps', () => {
    assert.deepEqual(C.ZOOM_STEPS, [1, 1.5, 2, 3, 4]);
    assert.equal(C.nextZoom(1, 1), 1.5);
    assert.equal(C.nextZoom(4, 1), 4);
    assert.equal(C.nextZoom(0.4, 1), 1);
    assert.equal(C.nextZoom(1.5, -1), 1);
    assert.equal(C.nextZoom(1, -1), 1);
    assert.equal(C.nextZoom(0.4, -1), 0.4);
});

test('aspect differs either side of 2%', () => {
    assert.equal(C.aspectDiffers(1000, 500, 1000, 509), false);
    assert.equal(C.aspectDiffers(1000, 500, 1000, 512), true);
});

test('fitEdge', () => {
    assert.deepEqual(C.fitEdge(4800, 2400, 2400), { w: 2400, h: 1200 });
    assert.deepEqual(C.fitEdge(800, 600, 2400), { w: 800, h: 600 });
});

test('tab order, clamp and round', () => {
    assert.deepEqual(C.tabOrder([{ id: 3, x: 5, y: 9 }, { id: 1, x: 9, y: 1 }, { id: 2, x: 5, y: 1 }, { id: 0, x: 5, y: 9 }]), [2, 1, 0, 3]);
    assert.equal(C.clamp(5, 10, 3), 10);
    assert.equal(C.round3(1.23456), 1.235);
});

test('position text', () => {
    assert.equal(C.formatPosition(20.4, 10.325), '20.40% from left · 10.33% from top');
    assert.equal(C.announcePosition('Main Field', 20.45, 10.3), 'Main Field, 20.5% from left, 10.3% from top');
});

test('stale replies are ignored', () => {
    assert.equal(C.isStaleReply(3, 4), true);
    assert.equal(C.isStaleReply(4, 4), false);
    const p = { x: 1 };
    const m = C.mergeChange(p, { y: 2, x: 3 });
    assert.deepEqual(m, { x: 3, y: 2 });
    assert.notEqual(m, p);
    assert.deepEqual(p, { x: 1 });
});

test('client keys', () => {
    const s = new Set();
    for (let i = 0; i < 50; i++) {
        const k = C.newClientKey();
        assert.match(k, /^[A-Za-z0-9_-]{24}$/);
        s.add(k);
    }
    assert.equal(s.size, 50);
});

test('nextZoom tolerates pixel-rounded zoom values', () => {
    assert.equal(C.nextZoom(1.5004, -1), 1);
    assert.equal(C.nextZoom(1.4996, 1), 2);
    assert.equal(C.nextZoom(1.4996, -1), 1);
    assert.equal(C.nextZoom(1.5004, 1), 2);
    assert.equal(C.nextZoom(2.004, -1), 1.5);
    assert.equal(C.nextZoom(0.9999, 1), 1.5);
    let z = 1;
    z = C.nextZoom(z, 1); z = C.nextZoom(z, 1);
    z = C.nextZoom(z, -1); z = C.nextZoom(z, -1);
    assert.equal(z, 1);
    // rounded px width round trip (viewport 1247, 1.5x -> 1871px)
    assert.equal(C.nextZoom(1871 / 1247, -1), 1);
    // Fit-derived non-step values
    assert.equal(C.nextZoom(1.2, 1), 1.5);
    assert.equal(C.nextZoom(1.2, -1), 1);
    assert.equal(C.nextZoom(0.7, 1), 1);
});

test('barState: a pending key move is not idle', () => {
    assert.equal(C.barState('idle', true), 'pending');
    assert.equal(C.barState('idle', false), 'idle');
    assert.equal(C.barState('saving', true), 'saving');
    assert.equal(C.barState('failed', true), 'failed');
});
