'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-site-map/esm-core.js');

const base = { W: 800, H: 500, iw: 28, ih: 28, lw: 90, lh: 16, gap: 3, m: 2 };
const mk = (x) => Object.assign({}, base, x);
function inside(r, o) {
    assert.ok(r.left >= o.m - 1e-9, 'left ' + JSON.stringify([r, o]));
    assert.ok(r.left + o.lw <= o.W - o.m + 1e-9, 'right ' + JSON.stringify([r, o]));
    assert.ok(r.top >= o.m - 1e-9, 'top ' + JSON.stringify([r, o]));
    assert.ok(r.top + o.lh <= o.H - o.m + 1e-9, 'bottom ' + JSON.stringify([r, o]));
}

test('middle', () => {
    const r = C.placeLabel(mk({ ax: 400, ay: 250, anchor: 'center' }));
    assert.equal(r.side, 'below');
    assert.equal(r.left, 355);
    assert.equal(r.top, 250 + 14 + 3);
});

test('near left and right', () => {
    assert.equal(C.placeLabel(mk({ ax: 10, ay: 250, anchor: 'center' })).left, 2);
    assert.equal(C.placeLabel(mk({ ax: 795, ay: 250, anchor: 'center' })).left, 800 - 2 - 90);
});

test('near bottom flips above', () => {
    const r = C.placeLabel(mk({ ax: 400, ay: 490, anchor: 'center' }));
    assert.equal(r.side, 'above');
    assert.equal(r.top, 490 - 14 - 3 - 16);
});

test('bottom anchor', () => {
    const r = C.placeLabel(mk({ ax: 400, ay: 300, anchor: 'bottom' }));
    assert.equal(r.top, 300 + 3);
});

test('too short for above or below goes beside', () => {
    const r = C.placeLabel(mk({ H: 30, ay: 15, ax: 400, anchor: 'center' }));
    assert.equal(r.side, 'right');
    assert.equal(r.left, 400 + 14 + 3);
    const l = C.placeLabel(mk({ H: 30, ay: 15, ax: 790, anchor: 'center' }));
    assert.equal(l.side, 'left');
    assert.equal(l.left, 790 - 14 - 3 - 90);
});

test('wider than the box', () => {
    const o = mk({ W: 60, lw: 56, ax: 30, ay: 100, anchor: 'center' });
    const r = C.placeLabel(o);
    assert.equal(r.left, 2);
    inside(r, o);
});

test('grid sweep stays inside', () => {
    for (const W of [60, 320, 1280]) for (const H of [40, 200, 900]) for (const anchor of ['center', 'bottom']) {
        for (let i = 0; i <= 20; i++) for (let j = 0; j <= 20; j++) {
            const o = mk({ W, H, anchor, ax: W * i / 20, ay: H * j / 20, lw: Math.min(90, W - 4) });
            if (H < o.lh + 2 * o.m) continue;
            inside(C.placeLabel(o), o);
        }
    }
});
