'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const SRC = fs.readFileSync(path.join(__dirname, '../../orkui/template/default/script/battlegame-view.js'), 'utf8');

/** The view script on a page opened at #bgl-share. top is where the share panel sits in the viewport. */
function rig() {
    const listeners = {};
    const state = { top: 600, height: 2000, held: true, jumps: 0, resize: null };
    const panel = { scrollIntoView: () => { state.jumps++; }, getBoundingClientRect: () => ({ top: state.top }) };
    const page = { get offsetHeight() { return state.height; } };
    const window = {
        BglConfig: { game: { can_edit: false } },
        location: { hash: '#bgl-share' },
        ResizeObserver: true,
        addEventListener: (e, f) => { listeners[e] = f; },
        removeEventListener: (e) => { delete listeners[e]; },
    };
    class ResizeObserver {
        constructor(f) { state.resize = f; }
        observe() { state.resize(); }
        disconnect() { state.held = false; }
    }
    const document = { querySelectorAll: () => [], querySelector: () => page, getElementById: (id) => (id === 'bgl-share' ? panel : null) };
    vm.runInNewContext(SRC, { window, document, ResizeObserver, setTimeout: () => 1, clearTimeout: () => {} });
    const scroll = (top) => { state.top = top; if (listeners.scroll) listeners.scroll(); };
    return { state, scroll, listeners };
}

test('the hold rides out its own jump and late content', () => {
    const r = rig();
    r.scroll(300);
    r.scroll(0);
    r.state.height = 2600;
    r.scroll(600);          // content grew above the panel
    r.state.resize();
    assert.strictEqual(r.state.held, true);
    assert.strictEqual(r.state.jumps, 2);
});

test('dragging the scrollbar away stops the hold', () => {
    const r = rig();
    r.scroll(0);
    r.scroll(120);
    assert.strictEqual(r.state.held, false);
    assert.strictEqual(r.listeners.scroll, undefined);
});
