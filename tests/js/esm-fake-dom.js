'use strict';
// A small stand-in for the browser, enough to run esm-view.js and esm-edit.js under node --test.
// Not a test file. boot() loads both scripts fresh against a page with a map and the given markers.
const path = require('node:path');
const S = path.join(__dirname, '../../orkui/template/revised-frontend/script');

function makeDom() {
    const doc = {};
    class Target {
        constructor() { this.handlers = []; }
        addEventListener(type, fn, opt) {
            this.handlers.push({ type, fn, capture: opt === true || !!(opt && opt.capture), once: !!(opt && opt.once) });
        }
        removeEventListener(type, fn) { this.handlers = this.handlers.filter((h) => !(h.type === type && h.fn === fn)); }
        fire(e, capture) {
            this.handlers.filter((h) => h.type === e.type && (capture === null || h.capture === capture)).forEach((h) => {
                if (h.once) this.removeEventListener(h.type, h.fn);
                h.fn.call(this, e);
            });
        }
        dispatchEvent(e) {
            e.target = this;
            const up = [];
            for (let n = this.parentNode; n; n = n.parentNode) up.push(n);
            if (up.length && up[up.length - 1] === doc.documentElement) up.push(doc);
            for (const n of up.slice().reverse()) { if (e.stopped) return; n.fire(e, true); }
            if (e.stopped) return;
            this.fire(e, null);
            for (const n of up) { if (e.stopped || e.bubbles === false) return; n.fire(e, false); }
        }
    }
    const matches = (el, compound) => (compound.match(/[#.]?[\w-]+|\[[^\]]+\]/g) || []).every((p) => {
        if (p[0] === '#') return el.id === p.slice(1);
        if (p[0] === '.') return el.classList.contains(p.slice(1));
        if (p[0] === '[') {
            const m = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(p);
            return m[2] === undefined ? el.getAttribute(m[1]) !== null : el.getAttribute(m[1]) === m[2];
        }
        return el.tagName === p.toUpperCase();
    });
    const is = (el, selector) => selector.split(',').some((one) => {
        const parts = one.trim().split(/\s+/);
        if (!matches(el, parts.pop())) return false;
        let n = el.parentNode;
        while (parts.length) {
            while (n && !(n instanceof El && matches(n, parts[parts.length - 1]))) n = n.parentNode;
            if (!n) return false;
            parts.pop(); n = n.parentNode;
        }
        return true;
    });
    class Text {
        constructor(t) { this.textContent = String(t); this.parentNode = null; }
    }
    class El extends Target {
        constructor(tag) {
            super();
            this.tagName = tag.toUpperCase(); this.attrs = {}; this.childNodes = []; this.parentNode = null;
            this.className = ''; this.hidden = false; this.disabled = false; this.value = ''; this.tabIndex = 0;
            this.rect = null; this.scrollLeft = 0; this.scrollTop = 0;
            this.style = { setProperty(k, v) { this[k] = v; } };
            const self = this;
            this.classList = {
                list: () => self.className.split(/\s+/).filter(Boolean),
                contains(c) { return this.list().includes(c); },
                add(c) { if (!this.contains(c)) self.className = this.list().concat(c).join(' '); },
                remove(c) { self.className = this.list().filter((x) => x !== c).join(' '); },
                toggle(c, on) { if (on === undefined ? !this.contains(c) : on) this.add(c); else this.remove(c); }
            };
        }
        get id() { return this.attrs.id || ''; }
        set id(v) { this.attrs.id = String(v); }
        setAttribute(k, v) { this.attrs[k] = String(v); }
        getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
        removeAttribute(k) { delete this.attrs[k]; }
        get children() { return this.childNodes.filter((n) => n instanceof El); }
        get firstChild() { return this.childNodes[0] || null; }
        get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; }
        get firstElementChild() { return this.children[0] || null; }
        get nextSibling() { const l = this.parentNode ? this.parentNode.childNodes : []; return l[l.indexOf(this) + 1] || null; }
        get isConnected() { return doc.documentElement.contains(this); }
        contains(n) { for (; n; n = n.parentNode) if (n === this) return true; return false; }
        // As Chrome does: a focused input holding an uncommitted edit fires 'change' while it is being removed.
        detach(n) {
            const a = doc.activeElement;
            if (n instanceof El && a && a !== doc.body && n.contains(a)) {
                if (a.valueAtFocus !== undefined && a.value !== a.valueAtFocus) { a.valueAtFocus = a.value; a.dispatchEvent(event('change')); }
                doc.activeElement = doc.body;
            }
            this.childNodes = this.childNodes.filter((x) => x !== n);
            n.parentNode = null;
        }
        insertBefore(n, ref) {
            if (n.parentNode) n.parentNode.childNodes = n.parentNode.childNodes.filter((x) => x !== n);
            const i = ref ? this.childNodes.indexOf(ref) : this.childNodes.length;
            this.childNodes.splice(i, 0, n); n.parentNode = this;
            return n;
        }
        appendChild(n) { return this.insertBefore(n, null); }
        removeChild(n) { this.detach(n); return n; }
        replaceChild(n, old) { this.insertBefore(n, old); this.detach(old); return old; }
        get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
        set textContent(t) { this.childNodes.slice().forEach((n) => this.detach(n)); if (t !== '') this.appendChild(new Text(t)); }
        set innerHTML(h) {                                     // icon markup only: the outer element and its class
            this.textContent = '';
            const m = /^<(\w+) class="([^"]*)"/.exec(h);
            if (m) { const c = new El(m[1]); c.className = m[2]; this.appendChild(c); }
        }
        querySelectorAll(sel) {
            const out = [];
            (function walk(n) { n.children.forEach((c) => { if (is(c, sel)) out.push(c); walk(c); }); })(this);
            return out;
        }
        querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
        closest(sel) { for (let n = this; n instanceof El; n = n.parentNode) if (is(n, sel)) return n; return null; }
        getBoundingClientRect() {
            const r = this.rect || { left: 0, top: 0, width: 100, height: 100 };
            return { left: r.left, top: r.top, width: r.width, height: r.height, right: r.left + r.width, bottom: r.top + r.height };
        }
        get offsetWidth() { return parseFloat(this.style.width) || this.getBoundingClientRect().width; }
        get offsetHeight() { return this.getBoundingClientRect().height; }
        get clientWidth() { return this.getBoundingClientRect().width; }
        get clientHeight() { return this.getBoundingClientRect().height; }
        get offsetParent() { return this.parentNode; }
        focus() {
            const was = doc.activeElement;
            if (was === this || this.disabled) return;
            if (was && was !== doc.body && was.valueAtFocus !== undefined && was.value !== was.valueAtFocus) {
                was.valueAtFocus = was.value; was.dispatchEvent(event('change'));
            }
            doc.activeElement = this;
            if (this.tagName === 'INPUT') this.valueAtFocus = this.value;
            if (was && was !== doc.body) was.dispatchEvent(event('blur', { bubbles: false }));
        }
        select() {}
        setPointerCapture() {}
        scrollIntoView() {}
        click() { if (!this.disabled) this.dispatchEvent(event('click')); }
    }
    function event(type, more) {
        return Object.assign({
            type, bubbles: true, defaultPrevented: false, stopped: false,
            preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; }
        }, more);
    }
    Object.assign(doc, new Target());
    ['addEventListener', 'removeEventListener', 'fire', 'dispatchEvent'].forEach((k) => { doc[k] = Target.prototype[k]; });
    doc.documentElement = new El('html');
    doc.body = doc.documentElement.appendChild(new El('body'));
    doc.activeElement = doc.body;
    doc.readyState = 'complete';
    doc.createElement = (t) => new El(t);
    doc.createTextNode = (t) => new Text(t);
    doc.getElementById = (id) => doc.documentElement.querySelector('#' + id);
    doc.querySelector = (s) => doc.documentElement.querySelector(s);
    doc.querySelectorAll = (s) => doc.documentElement.querySelectorAll(s);
    return { doc, Target, event };
}

const settle = async () => { for (let i = 0; i < 12; i++) await new Promise((r) => setImmediate(r)); };
const marker = (id, more) => Object.assign({ id, label: 'P' + id, aliases: [], icon: 'shape-pin', color: '', x: 10, y: 10 * id, version: 'v' + id }, more);

// opts: pois, schedule, win (extra window properties).
// Returns {win, doc, event, server, sent, reply(n, json), fail(n), settle, frames(), node(id), confirm}.
// server is what a re-read of the page returns; sent collects the POSTs, each waiting for reply or fail.
function boot(opts) {
    opts = opts || {};
    const { doc, Target, event } = makeDom();
    const win = new Target();
    const server = { canEdit: true, map: { version: 'm1', url: 'map.jpg', width: 1000, height: 500 },
        limits: {}, catalogue: { groups: [{ label: 'Shapes', icons: [{ key: 'shape-pin', name: 'Pin', fa: 'fa-location-dot', style: 'glyph', anchor: 'bottom', color: '#c00' }] }], colors: [] },
        pois: (opts.pois || []).map((p) => Object.assign({}, p)) };
    const copy = (x) => JSON.parse(JSON.stringify(x));
    const sent = [], raf = [], page = { hold: null, down: false }, observers = [];
    const confirm = { message: '', title: '', okLabel: '', ok: null };
    Object.assign(win, {
        document: doc, location: { href: 'http://x/', hash: '' }, innerWidth: 1000, innerHeight: 800,
        EvConfig: { uir: '?', eventId: 1, detailId: 2, schedule: opts.schedule || [], siteMap: copy(server) },
        EvSiteMapCore: require(S + '/event-site-map/esm-core.js'),
        EvBoardCore: require(S + '/event-board/evb-core.js'),
        CustomEvent: function (type, o) { return event(type, { detail: o && o.detail }); },
        FormData: class { constructor() { this.f = {}; } append(k, v) { this.f[k] = v; } },
        DOMParser: class { parseFromString(t) { return { getElementById: () => ({ textContent: t }) }; } },
        ResizeObserver: class { constructor(fn) { this.fn = fn; observers.push(this); } observe() {} disconnect() {} },
        AbortController: class { constructor() { this.signal = { on: [] }; } abort() { this.signal.on.forEach((f) => f()); } },
        getComputedStyle: () => ({ maxHeight: '600px' }), matchMedia: () => ({ matches: false }),
        setTimeout, clearTimeout, scrollBy() {},
        requestAnimationFrame: (fn) => raf.push(fn), cancelAnimationFrame: (n) => { raf[n - 1] = null; },
        fetch(url, init) {
            if (!init || init.method !== 'POST') {
                if (page.down) return Promise.reject(new Error('offline'));
                const now = () => ({ text: () => Promise.resolve(JSON.stringify(server)) });
                return page.hold ? page.hold.then(now) : Promise.resolve(now());
            }
            return new Promise((resolve, reject) => {
                sent.push({ action: url.split('/')[1], fields: init.body.f, resolve, reject });
                if (init.signal) init.signal.on.push(() => reject(new Error('abort')));
            });
        },
        knConfirm(message, ok, title, okLabel) { Object.assign(confirm, { message, ok, title, okLabel }); doc.getElementById('kn-confirm-overlay').classList.add('kn-open'); }
    }, opts.win);
    const add = (parent, tag, id, cls) => { const n = doc.createElement(tag); if (id) n.id = id; n.className = cls || ''; return parent.appendChild(n); };
    const root = add(doc.body, 'div', 'esm-root');
    const tb = add(root, 'div', 'esm-toolbar');
    ['out', 'in', 'fit'].forEach((k) => { add(tb, 'button', '', 'esm-btn').setAttribute('data-esm-zoom', k); });
    add(root, 'button', 'esm-edit-btn'); add(root, 'div', 'esm-editbar').hidden = true;
    add(root, 'div', 'esm-popover').hidden = true; add(root, 'div', 'esm-live');
    const ov = add(doc.body, 'div', 'kn-confirm-overlay');
    ['close', 'cancel', 'ok'].forEach((k) => add(ov, 'button', 'kn-confirm-' + k + '-btn'));
    ov.addEventListener('click', (e) => { if (e.target !== ov) ov.classList.remove('kn-open'); });

    global.window = win;
    try {
        ['esm-view.js', 'esm-edit.js'].forEach((f) => {
            const p = require.resolve(S + '/event-site-map/' + f);
            delete require.cache[p]; require(p); delete require.cache[p];
        });
    } finally { delete global.window; }
    return {
        win, doc, event, server, sent, page, confirm, settle, observers,
        node: (id) => doc.getElementById(id),
        frames() { raf.splice(0).forEach((fn) => { if (fn) fn(); }); },
        reply(n, json) { sent[n].resolve({ text: () => Promise.resolve(JSON.stringify(json)) }); return settle(); },
        fail(n) { sent[n].reject(new Error('offline')); return settle(); },
        key(node, key, more) { const e = event('keydown', Object.assign({ key }, more)); node.dispatchEvent(e); return e; },
        type(input, text) { input.focus(); input.value = text; input.dispatchEvent(event('input')); },
        marker: (id) => win.EvSiteMapView.markerEl(id).querySelector('.esm-marker'),
        poi: (id) => win.EvConfig.siteMap.pois.find((p) => p.id === id),
        async edit() { win.EvSiteMapEdit.enter(); await settle(); }
    };
}

module.exports = { boot, marker, settle };
