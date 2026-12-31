'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '../../orkui/template/default');
const SOURCE = fs.readFileSync(path.join(ROOT, 'script/theme.js'), 'utf8');

function open({ stored = {}, search = '', osDark = false, blocked = false } = {}) {
    const attrs = {};
    const order = [];
    const on = {};
    const store = { ...stored };
    const btn = { setAttribute() {}, addEventListener: (_, fn) => { btn.click = fn; } };
    const fail = () => { throw new Error('blocked'); };
    const media = { matches: osDark, addEventListener: (_, fn) => { media.change = fn; } };
    const window = { location: { search }, matchMedia: () => media };
    const sent = [];
    vm.runInNewContext(SOURCE, {
        window,
        CustomEvent: class { constructor(type) { this.type = type; } },
        localStorage: blocked ? { getItem: fail, setItem: fail, removeItem: fail } : {
            getItem: k => store[k] ?? null,
            setItem: (k, v) => { store[k] = v; },
            removeItem: k => { delete store[k]; },
        },
        document: {
            documentElement: {
                setAttribute: (k, v) => { attrs[k] = v; order.push(k); },
                removeAttribute: k => { delete attrs[k]; },
            },
            getElementById: () => btn,
            addEventListener: (type, fn) => { on[type] = fn; },
            dispatchEvent: e => sent.push(e.type),
        },
    });
    on.DOMContentLoaded();
    return { attrs, store, btn, media, sent, order };
}
const seen = p => [p.attrs['data-theme'], p.attrs['data-palette']];

test('a stored choice wins over the device', () => {
    assert.deepEqual(seen(open({ stored: { ork_theme: 'light' }, osDark: true })), ['light', undefined]);
    assert.deepEqual(seen(open({ stored: { ork_theme: 'dark' } })), ['dark', undefined]);
});

test('auto follows the device, live', () => {
    const p = open({ osDark: true });
    assert.equal(p.attrs['data-theme'], 'dark');
    p.media.matches = false;
    p.media.change();
    assert.equal(p.attrs['data-theme'], undefined);
    assert.deepEqual(p.sent, ['orkthemechange']);
});

test('an unknown stored theme falls back to auto', () => {
    assert.deepEqual(seen(open({ stored: { ork_theme: 'gone' } })), [undefined, undefined]);
});

test('navy recolours dark, palette set first so charts redraw in the new colours', () => {
    const p = open({ stored: { ork_theme: 'navy' } });
    assert.deepEqual(seen(p), ['dark', 'navy']);
    assert.deepEqual(p.order.slice(0, 2), ['data-palette', 'data-theme']);
});

test('the button skips navy until its link has been opened', () => {
    const steps = p => [1, 2, 3, 4].map(() => { p.btn.click(); return p.store.ork_theme ?? 'auto'; });
    assert.deepEqual(steps(open()), ['dark', 'light', 'auto', 'dark']);
    const p = open({ search: '?Route=Home&ork_theme=navy' });
    assert.deepEqual(seen(p), ['dark', 'navy']);
    assert.deepEqual(steps(p), ['light', 'auto', 'dark', 'navy']);
});

test('leaving navy clears the palette', () => {
    const p = open({ stored: { ork_theme: 'navy' } });
    p.btn.click();
    assert.deepEqual(seen(p), ['light', undefined]);
});

test('a link with an unknown theme changes nothing', () => {
    assert.deepEqual(open({ search: '?ork_theme=nope' }).store, {});
});

test('blocked storage: the button still works on the page', () => {
    const p = open({ blocked: true });
    p.btn.click();
    assert.equal(p.attrs['data-theme'], 'dark');
    p.btn.click();
    assert.equal(p.attrs['data-theme'], 'light');
});

test('every palette in theme.js has a block in tokens.css', () => {
    const css = fs.readFileSync(path.join(ROOT, 'style/tokens.css'), 'utf8');
    for (const [, name] of SOURCE.matchAll(/palette: '(\w+)'/g)) {
        assert.ok(css.includes(`[data-palette="${name}"]`), name);
    }
});
