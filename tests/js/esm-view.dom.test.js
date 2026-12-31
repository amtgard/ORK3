'use strict';
// The viewer's wiring: zoom limits, live counts, the resize observer.
const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../orkui/template/revised-frontend/script/event-site-map/esm-core.js');
const { boot, marker } = require('./esm-fake-dom.js');

const btn = (b, k) => b.doc.querySelector('[data-esm-zoom="' + k + '"]');
const item = (id, loc) => ({ EventScheduleId: id, Title: 'T' + id, Location: loc, StartTime: '2026-11-21 10:00:00' });

test('canStep: false once a step would not change the zoom', () => {
    assert.equal(core.canStep(4, 1, 1), false);
    assert.equal(core.canStep(3, 1, 1), true);
    assert.equal(core.canStep(1, -1, 1), false);
    assert.equal(core.canStep(2, -1, 1), true);
    assert.equal(core.canStep(0.3, -1, 0.3), false);
});

test('zoom buttons switch off at the limits and hand focus to the map', () => {
    const b = boot({ pois: [marker(1)] });
    assert.equal(btn(b, 'out').disabled, true);
    assert.equal(btn(b, 'in').disabled, false);
    btn(b, 'in').focus();
    for (let i = 0; i < 20 && !btn(b, 'in').disabled; i++) btn(b, 'in').click();
    assert.equal(btn(b, 'in').disabled, true);
    assert.equal(btn(b, 'out').disabled, false);
    assert.equal(b.doc.activeElement.id, 'esm-viewport');
    btn(b, 'fit').click();
    assert.equal(btn(b, 'out').disabled, true);
    assert.equal(btn(b, 'in').disabled, false);
});

test('popoverTop stays in the map box and in the window', () => {
    const at = (o) => core.popoverTop(Object.assign({ pinTop: 300, rootTop: 100, rootH: 1000, h: 200, winTop: 48, winH: 800 }, o));
    assert.equal(at(), 200);
    assert.equal(at({ pinTop: 750 }), 800 - 8 - 200 - 100);              // lifted above the window's bottom edge
    assert.equal(at({ rootH: 350 }), 146);                              // the box's bottom edge
    assert.equal(at({ pinTop: -500, rootTop: -600 }), 656);             // pulled down below the site's top bar
    assert.equal(at({ h: 2000 }), 4);
});

test('place counts follow the schedule', () => {
    const b = boot({ pois: [marker(1, { label: 'Tavern' })] });
    const count = () => b.doc.querySelector('.esm-place-count').textContent;
    assert.equal(count(), '0');
    b.win.EvConfig.schedule = [item(1, 'the tavern')];
    b.doc.dispatchEvent(b.event('ev:schedule'));
    assert.equal(count(), '1');
    assert.equal(b.doc.querySelector('.esm-poi .esm-sr').textContent, '1 schedule item here');
});

test('names that are words of the language itself are ordinary places', () => {
    const b = boot({ pois: [marker(1, { label: 'Constructor' })], schedule: [item(1, 'constructor')] });
    assert.equal(b.doc.querySelector('.esm-place-count').textContent, '1');
    assert.equal(b.win.EvSiteMapView.placeFor('constructor').name, 'Constructor');
});

test('the resize observer works in the next frame, once', () => {
    const b = boot({ pois: [marker(1)] });
    b.frames();
    const stage = b.node('esm-stage');
    btn(b, 'in').click();
    const width = stage.style.width;
    b.node('esm-viewport').rect = { left: 0, top: 0, width: 200, height: 100 };
    b.observers[0].fn(); b.observers[0].fn();
    assert.equal(stage.style.width, width);
    b.frames();
    assert.notEqual(stage.style.width, width);
});
