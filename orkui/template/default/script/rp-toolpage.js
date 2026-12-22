/* =====================================================================
   rp-toolpage — shared behaviour for the working-record tool pages
   (Treasury, Inventory). Styles live in reports.css under
   "Working-record tool pages (Treasury, Inventory)".

   Globals (each idempotent, so two includes are harmless):
     RpFmt      money / date / datetime formatters
     RpTabs     accessible tablist with lazy first-show callbacks
     RpRowMenu  one ⋯ row menu (fixed-positioned, keyboard driven)
     RpFilters  "Filters (n)" disclosure toggle + active-count badge
     RpDrawer   right-side sheet (History), focus-trapped
     RpModal    accessibility for .rp-modal-overlay dialogs + confirm()

   No native dialogs anywhere (confirm/alert/prompt freeze automation).
   Pair with rp-tooltip.js for [data-tip].
   ===================================================================== */
(function () {
    'use strict';

    if (window.RpToolpage) { return; }

    var MINUS = '\u2212';
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /* ---------------------------------------------------------------
       RpFmt
       --------------------------------------------------------------- */
    var RpFmt = {
        /* 1234.5 -> "$1,234.50"; -3 -> "−$3.00" (true minus, U+2212).
           opts.symbol (default '$'), opts.plus (true -> "+$3.00" for > 0). */
        money: function (n, opts) {
            opts = opts || {};
            var v = Number(n);
            if (!isFinite(v)) { v = 0; }
            v = Math.round(v * 100) / 100;
            var sym = opts.symbol == null ? '$' : opts.symbol;
            var body = sym + Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            if (v < 0) { return MINUS + body; }
            if (v > 0 && opts.plus) { return '+' + body; }
            return body;
        },
        /* "2026-12-22" or "2026-12-22 13:04:00" -> "Dec 22, 2026". Parsed by hand:
           new Date('2026-12-22') is UTC midnight and shows the previous day west of UTC. */
        date: function (s) {
            var m = String(s == null ? '' : s).match(/^(\d{4})-(\d{2})-(\d{2})/);
            if (!m) { return s == null ? '' : String(s); }
            return MONTHS[Number(m[2]) - 1] + ' ' + Number(m[3]) + ', ' + m[1];
        },
        /* "2026-12-22 13:04:00" -> "Dec 22, 2026, 1:04 PM" (wall-clock as stored, no TZ shift). */
        datetime: function (s) {
            var m = String(s == null ? '' : s).match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
            if (!m) { return RpFmt.date(s); }
            var h = Number(m[4]), ap = h >= 12 ? 'PM' : 'AM';
            h = h % 12; if (h === 0) { h = 12; }
            return RpFmt.date(s) + ', ' + h + ':' + m[5] + '\u00a0' + ap;
        },
        escape: esc
    };

    /* ---------------------------------------------------------------
       Shared focus utilities
       --------------------------------------------------------------- */
    var FOCUSABLE = 'a[href], area[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), ' +
        'select:not([disabled]), textarea:not([disabled]), iframe, [tabindex]:not([tabindex="-1"]), [contenteditable="true"]';

    function focusables(root) {
        return Array.prototype.filter.call(root.querySelectorAll(FOCUSABLE), function (el) {
            return el.offsetWidth > 0 || el.offsetHeight > 0 || el.getClientRects().length > 0;
        });
    }
    function trapTab(root, e) {
        var f = focusables(root);
        if (!f.length) { e.preventDefault(); return; }
        var first = f[0], last = f[f.length - 1];
        if (e.shiftKey && (document.activeElement === first || !root.contains(document.activeElement))) {
            e.preventDefault(); last.focus();
        } else if (!e.shiftKey && (document.activeElement === last || !root.contains(document.activeElement))) {
            e.preventDefault(); first.focus();
        }
    }
    function resolve(root, target) {
        if (!target) { return null; }
        if (typeof target === 'string') { return root.querySelector(target); }
        return target;
    }

    /* Focus goes back to `el`; if folding or unfolding has hidden it, to the visible panel instead. */
    function refocus(el) {
        if (!el || !document.contains(el) || !el.focus) { return; }
        if (!el.getClientRects().length) { el = document.querySelector('.rp-wr .rp-tabpanel:not([hidden])') || el; }
        el.focus();
    }

    /* The left and right edges of the screen part holding `rect`: one side of a hinge or fold
       where the browser reports viewport segments, else the whole viewport. */
    function segmentOf(rect) {
        var full = { left: 0, right: document.documentElement.clientWidth };
        var segs = (window.viewport && window.viewport.segments) || (window.visualViewport && window.visualViewport.segments);
        if (!segs || segs.length < 2) { return full; }
        var mid = (rect.left + rect.right) / 2, best = full, gap = Infinity;
        Array.prototype.forEach.call(segs, function (s) {
            var d = Math.max(s.left - mid, mid - s.right, 0);
            if (d < gap) { gap = d; best = s; }
        });
        return { left: Math.max(0, best.left), right: Math.min(full.right, best.right) };
    }

    /* Run fn once the window has settled at a new width (fold, unfold, rotate, split screen).
       Height-only changes, like the on-screen keyboard, are ignored. */
    var widthFns = [], lastWidth = window.innerWidth, widthTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(widthTimer);
        widthTimer = setTimeout(function () {
            if (window.innerWidth === lastWidth) { return; }
            lastWidth = window.innerWidth;
            widthFns.forEach(function (fn) { fn(); });
        }, 150);
    });

    /* Layer stack: only the topmost modal/drawer answers Escape and Tab. */
    var layers = [];
    function pushLayer(l) { layers.push(l); syncLock(); }
    function popLayer(l) { var i = layers.indexOf(l); if (i >= 0) { layers.splice(i, 1); } syncLock(); }
    function syncLock() { document.documentElement.classList.toggle('rp-scroll-lock', layers.length > 0); }
    document.addEventListener('keydown', function (e) {
        var top = layers[layers.length - 1];
        if (!top) { return; }
        if (e.key === 'Escape' && !e.defaultPrevented) {
            // A flatpickr calendar (appended to <body>) closes itself on Escape; don't also close the dialog.
            if (top.escape === false || (e.target.closest && e.target.closest('.flatpickr-calendar'))) { return; }
            e.preventDefault(); top.close();
        } else if (e.key === 'Tab') {
            trapTab(top.box, e);
        }
    });

    /* ---------------------------------------------------------------
       RpTabs.init(root, { onShow(id, info), initial, hash })
       root contains [role=tablist] > [role=tab][aria-controls]. Panels are found by id
       anywhere in the document. onShow(panelId, {tab, panel, first}) fires for the
       initially selected tab and on every change; info.first is true exactly once per panel.
       --------------------------------------------------------------- */
    var RpTabs = {
        init: function (root, opts) {
            opts = opts || {};
            if (typeof root === 'string') { root = document.querySelector(root); }
            if (!root) { return null; }
            if (root._rpTabs) { return root._rpTabs; }
            var list = root.querySelector('[role="tablist"]') || root;
            var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
            var seen = {};
            var current = null;

            function panelOf(tab) { return document.getElementById(tab.getAttribute('aria-controls')); }

            function show(which, focus) {
                var tab = typeof which === 'number' ? tabs[which]
                    : (typeof which === 'string' ? tabs.filter(function (t) { return t.getAttribute('aria-controls') === which || t.id === which; })[0] : which);
                if (!tab || tab.disabled) { return; }
                tabs.forEach(function (t) {
                    var on = t === tab;
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                    t.tabIndex = on ? 0 : -1;
                    var p = panelOf(t);
                    if (p) { p.hidden = !on; }
                });
                if (focus) { tab.focus(); }
                var panel = panelOf(tab), id = tab.getAttribute('aria-controls');
                var changed = current !== tab;
                current = tab;
                if (opts.hash && changed && window.history && history.replaceState) {
                    history.replaceState(null, '', '#' + id);
                }
                if (changed && typeof opts.onShow === 'function') {
                    var first = !seen[id]; seen[id] = true;
                    opts.onShow(id, { tab: tab, panel: panel, first: first });
                }
            }

            tabs.forEach(function (t) {
                var p = panelOf(t);
                if (p) {
                    if (!p.getAttribute('role')) { p.setAttribute('role', 'tabpanel'); }
                    if (t.id && !p.getAttribute('aria-labelledby')) { p.setAttribute('aria-labelledby', t.id); }
                    if (!p.hasAttribute('tabindex')) { p.tabIndex = 0; }
                }
                t.addEventListener('click', function () { show(t, false); });
            });
            list.addEventListener('keydown', function (e) {
                var enabled = tabs.filter(function (t) { return !t.disabled; });
                var i = enabled.indexOf(document.activeElement);
                if (i < 0) { return; }
                var n = null;
                if (e.key === 'ArrowRight' || e.key === 'ArrowDown') { n = (i + 1) % enabled.length; }
                else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') { n = (i - 1 + enabled.length) % enabled.length; }
                else if (e.key === 'Home') { n = 0; }
                else if (e.key === 'End') { n = enabled.length - 1; }
                if (n === null) { return; }
                e.preventDefault();
                show(enabled[n], true);
            });

            var start = opts.initial;
            if (start == null && opts.hash && location.hash) { start = location.hash.slice(1); }
            if (start == null || !tabs.some(function (t) { return t.getAttribute('aria-controls') === start || t === start || tabs.indexOf(t) === start; })) {
                start = tabs.filter(function (t) { return t.getAttribute('aria-selected') === 'true'; })[0] || 0;
            }
            show(start, false);

            var api = {
                show: function (which) { show(which, false); },
                current: function () { return current ? current.getAttribute('aria-controls') : null; }
            };
            root._rpTabs = api;
            return api;
        }
    };

    /* ---------------------------------------------------------------
       RpRowMenu.open(trigger, items, opts) / close(refocus) / bind(root, getItems)
       items: [{label, icon?, onClick(trigger), danger?, disabled?, tip?}, {divider:true}]
       icon is a Font Awesome class string, e.g. 'fa-pen' or 'fas fa-pen'.
       --------------------------------------------------------------- */
    var menu = null, menuTrigger = null, menuOnClose = null;

    function closeMenu(giveFocus) {
        if (!menu) { return; }
        var t = menuTrigger, cb = menuOnClose;
        if (menu.parentNode) { menu.parentNode.removeChild(menu); }
        menu = null; menuTrigger = null; menuOnClose = null;
        if (t) {
            t.setAttribute('aria-expanded', 'false');
            if (giveFocus) { refocus(t); }
        }
        if (typeof cb === 'function') { cb(); }
    }
    function placeMenu() {
        if (!menu || !menuTrigger) { return; }
        var r = menuTrigger.getBoundingClientRect();
        var w = menu.offsetWidth, h = menu.offsetHeight, gap = 4, edge = 8;
        var seg = segmentOf(r), vh = window.innerHeight;
        var left = Math.max(seg.left + edge, Math.min(r.right - w, seg.right - w - edge));
        var top = r.bottom + gap;
        var up = top + h > vh - edge && r.top - gap - h >= edge;
        if (up) { top = r.top - gap - h; }
        else if (top + h > vh - edge) { top = Math.max(edge, vh - edge - h); }
        menu.style.left = Math.round(left) + 'px';
        menu.style.top = Math.round(top) + 'px';
        menu.classList.toggle('rp-row-menu-up', up);
    }
    function menuItems() { return Array.prototype.slice.call(menu.querySelectorAll('[role="menuitem"]:not([aria-disabled="true"])')); }

    function openMenu(trigger, items, opts) {
        opts = opts || {};
        if (menu && menuTrigger === trigger) { closeMenu(true); return null; }   // toggle
        closeMenu(false);
        items = (items || []).filter(Boolean);
        menuTrigger = trigger;
        menuOnClose = opts.onClose || null;
        menu = document.createElement('div');
        menu.className = 'rp-row-menu' + (opts.className ? ' ' + opts.className : '');
        menu.setAttribute('role', 'menu');
        if (!trigger.id) { trigger.id = 'rp-rm-t-' + Math.random().toString(36).slice(2, 9); }
        menu.setAttribute('aria-labelledby', trigger.id);
        menu.id = 'rp-row-menu';
        var actions = [];
        items.forEach(function (it) {
            if (it.divider) {
                var d = document.createElement('div');
                d.className = 'rp-row-menu-divider'; d.setAttribute('role', 'separator');
                menu.appendChild(d); return;
            }
            var b = document.createElement('button');
            b.type = 'button';
            b.setAttribute('role', 'menuitem');
            b.tabIndex = -1;
            b.className = 'rp-row-menu-item' + (it.danger ? ' rp-row-menu-danger' : '');
            if (it.disabled) { b.setAttribute('aria-disabled', 'true'); }
            if (it.tip) { b.setAttribute('data-tip', it.tip); }
            if (it.icon) {
                var i = document.createElement('i');
                i.className = (/(^|\s)(fa[srlbd]?|fa-(solid|regular|brands))(\s|$)/.test(it.icon) ? '' : 'fas ') + it.icon + ' rp-row-menu-icon';
                i.setAttribute('aria-hidden', 'true');
                b.appendChild(i);
            }
            var s = document.createElement('span');
            s.textContent = it.label;
            b.appendChild(s);
            b._rpAction = it;
            actions.push(b);
            menu.appendChild(b);
        });
        if (!actions.length) { menu = null; menuTrigger = null; return null; }
        document.body.appendChild(menu);
        trigger.setAttribute('aria-expanded', 'true');
        trigger.setAttribute('aria-controls', menu.id);
        placeMenu();
        var f = menuItems();
        if (f.length) { f[0].focus(); }

        menu.addEventListener('keydown', function (e) {
            var list = menuItems();
            var i = list.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); if (list.length) { list[(i + 1) % list.length].focus(); } }
            else if (e.key === 'ArrowUp') { e.preventDefault(); if (list.length) { list[(i - 1 + list.length) % list.length].focus(); } }
            else if (e.key === 'Home') { e.preventDefault(); if (list.length) { list[0].focus(); } }
            else if (e.key === 'End') { e.preventDefault(); if (list.length) { list[list.length - 1].focus(); } }
            else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeMenu(true); }
            else if (e.key === 'Tab') { e.preventDefault(); e.stopPropagation(); closeMenu(true); }
            else if (e.key.length === 1 && /\S/.test(e.key)) {
                var k = e.key.toLowerCase();
                var hit = list.slice(i + 1).concat(list.slice(0, i + 1)).filter(function (b) { return b.textContent.trim().toLowerCase().indexOf(k) === 0; })[0];
                if (hit) { hit.focus(); }
            }
        });
        menu.addEventListener('click', function (e) {
            var b = e.target.closest('[role="menuitem"]');
            if (!b || b.getAttribute('aria-disabled') === 'true') { return; }
            var it = b._rpAction, t = menuTrigger;
            closeMenu(true);   // focus back on the trigger first, so a modal opened next restores to it
            if (it && typeof it.onClick === 'function') { it.onClick(t); }
        });
        return menu;
    }

    document.addEventListener('mousedown', function (e) {
        if (menu && !menu.contains(e.target) && !(menuTrigger && menuTrigger.contains(e.target))) { closeMenu(false); }
    }, true);
    document.addEventListener('touchstart', function (e) {
        if (menu && !menu.contains(e.target) && !(menuTrigger && menuTrigger.contains(e.target))) { closeMenu(false); }
    }, { capture: true, passive: true });
    window.addEventListener('scroll', function (e) {
        if (menu && !(e.target && e.target.nodeType === 1 && menu.contains(e.target))) { closeMenu(false); }
    }, true);
    window.addEventListener('resize', function () { closeMenu(!!menu && menu.contains(document.activeElement)); });

    var RpRowMenu = {
        open: openMenu,
        close: function (giveFocus) { closeMenu(!!giveFocus); },
        isOpen: function () { return !!menu; },
        /* Delegated: every [data-rp-row-menu] trigger inside root (default document)
           calls getItems(trigger) -> items. Returns an unbind function. */
        bind: function (root, getItems) {
            root = root || document;
            function onClick(e) {
                var t = e.target.closest && e.target.closest('[data-rp-row-menu]');
                if (!t || !root.contains(t)) { return; }
                e.preventDefault();
                openMenu(t, getItems(t));
            }
            function onKey(e) {
                if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') { return; }
                var t = e.target.closest && e.target.closest('[data-rp-row-menu]');
                if (!t || !root.contains(t) || menuTrigger === t) { return; }
                e.preventDefault();
                openMenu(t, getItems(t));
                if (e.key === 'ArrowUp' && menu) { var l = menuItems(); if (l.length) { l[l.length - 1].focus(); } }
            }
            root.addEventListener('click', onClick);
            root.addEventListener('keydown', onKey);
            return function () { root.removeEventListener('click', onClick); root.removeEventListener('keydown', onKey); };
        }
    };

    /* ---------------------------------------------------------------
       RpFilters — [data-rp-filter-toggle] buttons toggle the panel named by aria-controls.
       RpFilters.setCount(button|id, n) updates the badge and the accessible name.
       RpFilters.setChips(host|id, button|id, chips, onClear) draws one removable chip per
       active filter; chips: [[key, label, value]]. onClear(key) must drop that filter and call
       setChips again; focus then goes to the next chip, or to the filter button.
       --------------------------------------------------------------- */
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-rp-filter-toggle]');
        if (!b) { return; }
        RpFilters.toggle(b);
    });
    var RpFilters = {
        toggle: function (btn, open) {
            if (typeof btn === 'string') { btn = document.getElementById(btn); }
            if (!btn) { return; }
            var panel = document.getElementById(btn.getAttribute('aria-controls'));
            var willOpen = open == null ? btn.getAttribute('aria-expanded') !== 'true' : !!open;
            btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            if (panel) {
                panel.hidden = !willOpen;
                if (willOpen) {
                    var f = focusables(panel)[0];
                    if (f && btn.hasAttribute('data-rp-focus-first')) { f.focus(); }
                }
            }
        },
        setCount: function (btn, n) {
            if (typeof btn === 'string') { btn = document.getElementById(btn); }
            if (!btn) { return; }
            n = Math.max(0, Number(n) || 0);
            var badge = btn.querySelector('.rp-filter-count');
            if (badge) { badge.textContent = n ? String(n) : ''; badge.hidden = !n; }
            btn.classList.toggle('rp-filter-toggle-active', n > 0);
            var sr = btn.querySelector('.rp-filter-count-sr');
            if (sr) { sr.textContent = n ? (n === 1 ? ', 1 active' : ', ' + n + ' active') : ''; }
        },
        setChips: function (host, btn, chips, onClear) {
            if (typeof host === 'string') { host = document.getElementById(host); }
            if (typeof btn === 'string') { btn = document.getElementById(btn); }
            if (!host) { return; }
            if (!host._rpClear) {
                host.addEventListener('click', function (e) {
                    var b = e.target.closest('[data-chip-clear]');
                    if (!b) { return; }
                    host._rpClear(b.getAttribute('data-chip-clear'));
                    var next = host.querySelector('button') || btn;
                    if (next) { next.focus(); }
                });
            }
            host._rpClear = onClear;
            host.innerHTML = chips.map(function (c) {
                return '<span class="rp-filter-chip"><span class="rp-filter-chip-text"><b>' + esc(c[1]) + ':</b> ' + esc(c[2]) +
                    '</span><button type="button" data-chip-clear="' + esc(c[0]) + '" aria-label="Remove ' + esc(c[1]) + ' filter">&times;</button></span>';
            }).join('');
        }
    };

    /* ---------------------------------------------------------------
       RpDrawer.open({title, html|node, onClose, footer?, width?}) -> {el, body, close, setContent}
       One drawer at a time; opening a second replaces the first.
       --------------------------------------------------------------- */
    var drawer = null;
    var RpDrawer = {
        open: function (o) {
            o = o || {};
            if (drawer) { drawer.close(true); }
            var opener = document.activeElement;
            var wrap = document.createElement('div');
            wrap.className = 'rp-drawer-wrap';
            var tid = 'rp-drawer-title-' + Math.random().toString(36).slice(2, 9);
            wrap.innerHTML =
                '<div class="rp-drawer-scrim" data-rp-drawer-close></div>' +
                '<aside class="rp-drawer" role="dialog" aria-modal="true" aria-labelledby="' + tid + '" tabindex="-1">' +
                '<header class="rp-drawer-head"><h2 class="rp-drawer-title" id="' + tid + '"></h2>' +
                '<button type="button" class="rp-drawer-close" data-rp-drawer-close aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button></header>' +
                '<div class="rp-drawer-body"></div>' +
                (o.footer ? '<footer class="rp-drawer-foot"></footer>' : '') +
                '</aside>';
            var box = wrap.querySelector('.rp-drawer');
            if (o.width) { box.style.setProperty('--rp-drawer-w', o.width); }
            wrap.querySelector('.rp-drawer-title').textContent = o.title || '';
            var body = wrap.querySelector('.rp-drawer-body');
            function setContent(c) {
                body.innerHTML = '';
                if (c == null) { return; }
                if (typeof c === 'string') { body.innerHTML = c; } else { body.appendChild(c); }
            }
            setContent(o.node || o.html);
            if (o.footer) {
                var ft = wrap.querySelector('.rp-drawer-foot');
                if (typeof o.footer === 'string') { ft.innerHTML = o.footer; } else { ft.appendChild(o.footer); }
            }
            document.body.appendChild(wrap);
            var layer = {
                box: box,
                close: function (silent) {
                    if (!wrap.parentNode) { return; }
                    popLayer(layer);
                    wrap.parentNode.removeChild(wrap);
                    if (drawer === api) { drawer = null; }
                    if (!silent) { refocus(opener); }
                    if (typeof o.onClose === 'function') { o.onClose(); }
                }
            };
            wrap.addEventListener('click', function (e) {
                if (e.target.closest('[data-rp-drawer-close]')) { layer.close(); }
            });
            pushLayer(layer);
            // Next frame so the slide-in transition runs from the off-screen state.
            requestAnimationFrame(function () { wrap.classList.add('rp-drawer-open'); });
            box.focus();
            var api = { el: box, body: body, close: function () { layer.close(); }, setContent: setContent };
            drawer = api;
            return api;
        },
        close: function () { if (drawer) { drawer.close(); } },
        isOpen: function () { return !!drawer; }
    };

    /* ---------------------------------------------------------------
       RpModal.attach(overlay, {initialFocus, onClose, labelledBy, escape})
         -> {open(opener?), close(), isOpen()}
       overlay = the existing .rp-modal-overlay (shown via .rp-open). On open: focus
       initialFocus (selector or element; default first field in .rp-modal-body, else the
       first focusable), trap Tab, Escape closes, focus returns to the opener on close.
       Clicking the overlay backdrop or any [data-rp-modal-close] closes.
       onClose(reason) runs after close: reason 'escape' | 'backdrop' | 'button' | 'api'.
       beforeClose(reason) runs first for everything but 'api'; return false to keep the
       dialog open (e.g. a backdrop click on a half-filled form).

       RpModal.confirm({title, body, bodyHtml, confirmLabel, cancelLabel, danger, onConfirm, onCancel})
       Destructive confirms (danger:true) put initial focus on Cancel.
       --------------------------------------------------------------- */
    var RpModal = {
        attach: function (overlay, o) {
            o = o || {};
            if (typeof overlay === 'string') { overlay = document.getElementById(overlay) || document.querySelector(overlay); }
            if (!overlay) { return null; }
            if (overlay._rpModal) { return overlay._rpModal; }
            var box = overlay.querySelector('.rp-modal') || overlay;
            box.setAttribute('role', box.getAttribute('role') || 'dialog');
            box.setAttribute('aria-modal', 'true');
            if (!box.getAttribute('aria-labelledby')) {
                var h = o.labelledBy ? document.getElementById(o.labelledBy) : box.querySelector('.rp-modal-head h2, .rp-modal-head h3');
                if (h) {
                    if (!h.id) { h.id = 'rp-modal-title-' + Math.random().toString(36).slice(2, 9); }
                    box.setAttribute('aria-labelledby', h.id);
                }
            }
            if (!box.hasAttribute('tabindex')) { box.tabIndex = -1; }
            var opener = null, open = false, reason = 'api', clean = '';
            function dump() {
                var f = box.querySelector('form');
                return f ? new URLSearchParams(new FormData(f)).toString() : '';
            }
            /* guardDirty: Escape asks before dropping typed input; Cancel and × still close. */
            function mayClose(why) {
                if (typeof o.beforeClose === 'function' && o.beforeClose(why) === false) { return false; }
                if (!o.guardDirty || why === 'button' || dump() === clean) { return true; }
                if (why === 'escape') {
                    RpModal.confirm({ title: 'Discard what you\u2019ve entered?', body: 'Nothing has been saved yet.',
                        confirmLabel: 'Discard', cancelLabel: 'Keep editing', danger: true, onConfirm: function () { api.close(); } });
                }
                return false;
            }
            var layer = { box: box, escape: o.escape, close: function () { reason = 'escape'; api.close(); } };

            function initial() {
                var t = resolve(box, o.initialFocus);
                if (!t) {
                    var body = box.querySelector('.rp-modal-body');
                    t = body && focusables(body).filter(function (el) { return /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName); })[0];
                }
                return t || focusables(box)[0] || box;
            }
            var api = {
                open: function (from) {
                    if (open) { return; }
                    open = true; reason = 'api';
                    opener = from || document.activeElement;
                    overlay.classList.add('rp-open');
                    overlay.setAttribute('aria-hidden', 'false');
                    pushLayer(layer);
                    clean = dump();
                    var t = initial();
                    // Let the page finish populating (flatpickr altInput, etc.) before focusing.
                    setTimeout(function () { if (open && t && t.focus) { t.focus(); } }, 0);
                },
                close: function () {
                    if (!open) { return; }
                    if (reason !== 'api' && !mayClose(reason)) {
                        reason = 'api'; return;
                    }
                    open = false;
                    overlay.classList.remove('rp-open');
                    overlay.setAttribute('aria-hidden', 'true');
                    popLayer(layer);
                    var r = reason; reason = 'api';
                    refocus(opener);
                    opener = null;
                    if (typeof o.onClose === 'function') { o.onClose(r); }
                },
                isOpen: function () { return open; },
                snapshot: function () { clean = dump(); },
                setOpener: function (el) { opener = el; }
            };
            overlay.addEventListener('mousedown', function (e) { overlay._rpDownOnBackdrop = e.target === overlay; });
            overlay.addEventListener('click', function (e) {
                if (e.target === overlay && overlay._rpDownOnBackdrop && o.backdrop !== false) { reason = 'backdrop'; api.close(); }
                else if (e.target.closest('[data-rp-modal-close]')) { reason = 'button'; api.close(); }
            });
            overlay._rpModal = api;
            if (overlay.classList.contains('rp-open')) { overlay.classList.remove('rp-open'); api.open(); }
            return api;
        },

        confirm: function (opts) {
            opts = opts || {};
            var ov = document.createElement('div');
            ov.className = 'rp-modal-overlay';
            ov.setAttribute('aria-hidden', 'true');
            var tid = 'rp-confirm-title-' + Math.random().toString(36).slice(2, 9);
            ov.innerHTML =
                '<div class="rp-modal rp-confirm-box" role="' + (opts.danger ? 'alertdialog' : 'dialog') + '" aria-labelledby="' + tid + '">' +
                '<div class="rp-modal-head"><h2 id="' + tid + '"></h2>' +
                '<button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button></div>' +
                '<div class="rp-modal-body"></div>' +
                '<div class="rp-modal-foot">' +
                '<button class="rp-btn" type="button" data-rp-modal-close data-c="cancel"></button>' +
                '<button class="rp-btn" type="button" data-c="ok"></button></div></div>';
            ov.querySelector('h2').textContent = opts.title || 'Confirm';
            var bodyEl = ov.querySelector('.rp-modal-body');
            if (opts.bodyHtml) { bodyEl.innerHTML = opts.bodyHtml; } else { bodyEl.textContent = opts.body || ''; }
            var ok = ov.querySelector('[data-c="ok"]'), cancel = ov.querySelector('[data-c="cancel"]');
            ok.textContent = opts.confirmLabel || 'Confirm';
            cancel.textContent = opts.cancelLabel || 'Cancel';
            ok.className = 'rp-btn ' + (opts.danger ? 'rp-btn-danger' : 'rp-btn-primary');
            document.body.appendChild(ov);
            var confirmed = false;
            var m = RpModal.attach(ov, {
                initialFocus: opts.danger ? cancel : ok,
                onClose: function () {
                    if (ov.parentNode) { ov.parentNode.removeChild(ov); }
                    if (confirmed) { if (typeof opts.onConfirm === 'function') { opts.onConfirm(); } }
                    else if (typeof opts.onCancel === 'function') { opts.onCancel(); }
                }
            });
            ok.addEventListener('click', function () { confirmed = true; m.close(); });
            m.open();
            return m;
        }
    };

    /* ---------------------------------------------------------------
       tnPositionAcFixed(input, dropdown) — the project's positioner for position:fixed
       kn-ac-results dropdowns. Tool pages don't load revised.js, so this is the same
       function for them; when revised.js is present its own copy is used.
       --------------------------------------------------------------- */
    if (typeof window.tnPositionAcFixed !== 'function') {
        window.tnPositionAcFixed = function (inputEl, el, opts) {
            if (!inputEl || !el) { return; }
            opts = opts || {};
            // A transformed ancestor becomes the containing block for position:fixed.
            var frame = { left: 0, top: 0, bottom: window.innerHeight };
            for (var p = el.parentElement; p; p = p.parentElement) {
                var cs = window.getComputedStyle(p);
                if (cs.transform !== 'none' || cs.perspective !== 'none' || cs.filter !== 'none') {
                    var r = p.getBoundingClientRect();
                    frame = { left: r.left + p.clientLeft, top: r.top + p.clientTop, bottom: r.top + p.clientTop + p.clientHeight };
                    break;
                }
            }
            var rect = inputEl.getBoundingClientRect(), seg = segmentOf(rect);
            var w = Math.min(rect.width || opts.width || 300, seg.right - seg.left - 16);
            el.style.width = w + 'px';
            el.style.left  = (Math.max(seg.left + 8, Math.min(rect.left, seg.right - w - 8)) - frame.left) + 'px';
            el.style.right = 'auto';
            var vv = window.visualViewport;
            var viewTop = vv ? vv.offsetTop : 0, viewBottom = vv ? vv.offsetTop + vv.height : window.innerHeight;
            var below = viewBottom - rect.bottom, above = rect.top - viewTop;
            var flip = below < 200 && above > below;
            if (flip) { el.style.top = 'auto'; el.style.bottom = (frame.bottom - rect.top + 2) + 'px'; }
            else { el.style.bottom = 'auto'; el.style.top = (rect.bottom + 2 - frame.top) + 'px'; }
            el.style.maxHeight = Math.max(140, (flip ? above : below) - 12) + 'px';
            el.style.overflowY = 'auto';
        };
    }

    window.RpFmt = RpFmt;
    window.RpTabs = RpTabs;
    window.RpRowMenu = RpRowMenu;
    window.RpFilters = RpFilters;
    window.RpDrawer = RpDrawer;
    window.RpModal = RpModal;
    // phone: the media query behind the phone layout in reports.css (sticky bar, cards, wrapped strip).
    // segmentOf / onWidthChange: for things a page places or draws itself (popovers, charts).
    window.RpToolpage = { version: 3, phone: window.matchMedia('(max-width: 640px)'), segmentOf: segmentOf,
        onWidthChange: function (fn) { widthFns.push(fn); } };
})();
