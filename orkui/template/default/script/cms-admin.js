/* ==========================================================================
 * cms-admin.js — shared CMS admin helpers.
 *
 * Single source of truth for the helpers shared across every CMS admin surface
 * (Cms_index / posts / media / nav / sites / dashboard / theme +
 * cms/_block_editor.tpl):
 *
 *   CmsAdmin.esc(s)                  HTML-escape a value for string-built markup
 *   CmsAdmin.toast(msg, kind)        transient status toast
 *   CmsAdmin.undoableToast(msg, fn)  toast with an inline Undo button (soft deletes)
 *   CmsAdmin.modal.open(el)          add .cms-open
 *   CmsAdmin.modal.close(el)         remove .cms-open  (backdrop / [data-close-modal] / Esc handled here)
 *   CmsAdmin.confirm(…)              the shared confirm dialog (cms/_confirm_modal.tpl)
 *   CmsAdmin.confirmClose()          dismiss it; CmsAdmin.confirmBusy(bool) disables its OK
 *   CmsAdmin.post(endpoint, params)  urlencoded POST → JSON, appends window.CMS_SCOPE
 *                                    and the X-CSRF-Token (window.CMS_CSRF) header
 *   CmsAdmin.trash()                 the Trash under the page and post lists
 *   CmsAdmin.installOverflowMenus()  arm the row-action (⋯) dropdown controller
 *   CmsAdmin.bulkSelect(tableSel)    bulk-select plumbing for a DataTables list
 *   CmsAdmin.autosave(opts)          debounced autosave timer (editor hosts)
 *   CmsAdmin.guardUnsaved(isDirty)   beforeunload guard (editor hosts)
 *   CmsAdmin.previewPane(opts)       in-context preview pane (editor hosts)
 *   CmsAdmin.personaSearch(el, opts) shared ORK player autocomplete (body-appended)
 *
 * Loaded ONCE from cms/_shell_top.tpl, which also emits window.CMS_UIR /
 * CMS_SCOPE / CMS_CSRF. Keeping the CSRF-header contract in a single place is
 * what prevents the header from drifting between copies (the root cause of the
 * earlier preview-token bug).
 * ========================================================================== */
(function () {
    'use strict';

    /* ---- toast ----
     * Every CMS surface renders exactly one `.cms-toast` element; resolved by
     * class so the markup stays owned by the page and one helper serves them
     * all. */
    var toastTimer = null;
    function toast(msg, kind) {
        var el = document.querySelector('.cms-toast');
        if (!el) { return; }
        el.textContent = msg;
        el.className = 'cms-toast cms-show' + (kind ? ' cms-toast-' + kind : '');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { el.className = 'cms-toast'; }, 3200);
    }

    /* ---- HTML escape ----
     * Every CMS surface builds some markup as a string (list rows, media cards,
     * trash tables), so the escaper lives here rather than being re-declared per
     * page. */
    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    /* ---- undoable toast ----
     * Deletes on the list surfaces are SOFT (deleted_at), so the row can be
     * brought back. This variant renders an inline Undo button and dwells longer
     * than a plain toast. Styled inline so it needs no extra CSS class.
     * Shares `toastTimer` with toast() above, so a later plain toast cancels
     * this one's dwell rather than racing it for the same element. */
    function undoableToast(msg, undoFn) {
        var el = document.querySelector('.cms-toast');
        if (!el) { return; }
        el.innerHTML = '';
        var span = document.createElement('span');
        span.textContent = msg + ' ';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = 'Undo';
        btn.style.cssText = 'background:none;border:none;color:inherit;text-decoration:underline;cursor:pointer;font:inherit;padding:0;margin-left:4px;';
        btn.addEventListener('click', function () {
            clearTimeout(toastTimer);
            el.className = 'cms-toast';
            if (typeof undoFn === 'function') { undoFn(); }
        });
        el.appendChild(span);
        el.appendChild(btn);
        el.className = 'cms-toast cms-show cms-toast-ok';
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { el.className = 'cms-toast'; }, 7000);
    }

    /* ---- modal controller ----
     * open/close toggle `.cms-open`. A single document-level delegate closes on
     * [data-close-modal] clicks, backdrop clicks, and Esc — installed once. */
    var FOCUSABLE = 'a[href],area[href],button:not([disabled]),input:not([disabled]),'
        + 'select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"]),'
        + 'iframe,object,embed,[contenteditable="true"]';

    // Visible, focusable descendants in DOM order.
    function focusables(el) {
        return Array.prototype.filter.call(el.querySelectorAll(FOCUSABLE), function (n) {
            return n.offsetWidth > 0 || n.offsetHeight > 0 || n.getClientRects().length > 0;
        });
    }

    // opts.preferTextInput — defer focus one tick and prefer the first text input.
    // OPT-IN on purpose: only a search-led dialog (the block editor's add-block
    // chooser) wants to land in a text field, and a modal that opens on a plain
    // action must not steal focus into whatever input happens to be first.
    // Without the flag: synchronous focus on the first focusable, else the dialog.
    function openModal(el, opts) {
        if (!el) { return; }
        // Remember the opener so focus can be restored on close.
        el._cmsOpener = document.activeElement;
        el.classList.add('cms-open');
        if (opts && opts.preferTextInput) {
            // Focus on a short tick so the overlay is laid out (and its contents
            // therefore focusable) before a target is chosen.
            setTimeout(function () {
                var f = focusables(el);
                var target = null;
                for (var i = 0; i < f.length; i++) {
                    if (f[i].tagName === 'INPUT' && (!f[i].type || f[i].type === 'text')) {
                        target = f[i];
                        break;
                    }
                }
                target = target || f[0];
                if (target) {
                    try { target.focus(); } catch (e) {}
                    return;
                }
                if (!el.hasAttribute('tabindex')) { el.setAttribute('tabindex', '-1'); }
                el.focus();
            }, 30);
            return;
        }
        var f = focusables(el);
        if (f.length) {
            f[0].focus();
        } else {
            // No focusable content — park focus on the dialog container itself.
            if (!el.hasAttribute('tabindex')) { el.setAttribute('tabindex', '-1'); }
            el.focus();
        }
    }
    function closeModal(el) {
        if (!el) { return; }
        el.classList.remove('cms-open');
        var opener = el._cmsOpener;
        el._cmsOpener = null;
        if (opener && typeof opener.focus === 'function' && document.contains(opener)) {
            opener.focus();
        }
    }

    document.addEventListener('click', function (e) {
        var closer = e.target.closest('[data-close-modal]');
        if (closer) { closeModal(closer.closest('.cms-modal-overlay')); return; }
        if (e.target.classList && e.target.classList.contains('cms-modal-overlay')) {
            closeModal(e.target);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.cms-modal-overlay.cms-open').forEach(closeModal);
            return;
        }
        // Trap Tab / Shift+Tab within the topmost open overlay.
        if (e.key === 'Tab') {
            var open = document.querySelectorAll('.cms-modal-overlay.cms-open');
            if (!open.length) { return; }
            var overlay = open[open.length - 1];
            var f = focusables(overlay);
            if (!f.length) {
                // Nothing tabbable — keep focus pinned to the dialog container.
                e.preventDefault();
                if (!overlay.hasAttribute('tabindex')) { overlay.setAttribute('tabindex', '-1'); }
                overlay.focus();
                return;
            }
            var first = f[0], last = f[f.length - 1], active = document.activeElement;
            if (e.shiftKey) {
                if (active === first || !overlay.contains(active)) {
                    e.preventDefault();
                    last.focus();
                }
            } else if (active === last || !overlay.contains(active)) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    /* ==================================================================
     * Confirm dialog — the one destructive-action prompt for every CMS surface
     * (native confirm() is banned). The markup is cms/_confirm_modal.tpl, which
     * each surface includes; the elements are resolved LAZILY on first use so a
     * page can call confirm() from a script that runs before or after the
     * include.
     *
     *   confirm(title, message, okLabel, onOk)      the destructive case
     *   confirm({title, message, okLabel, okKind,   the same dialog with an
     *            extraHtml, onOk})                  optional detail region;
     *                                               omit onOk for an info-only
     *                                               dialog (primary button
     *                                               hidden, Cancel reads Close)
     *   confirmClose()      dismiss it (e.g. once the POST it guarded resolved)
     *   confirmBusy(bool)   disable/enable the primary button while that runs
     * ================================================================== */
    var confirmEls = null;
    var confirmAction = null;

    function confirmElements() {
        if (confirmEls) { return confirmEls.overlay ? confirmEls : null; }
        confirmEls = {
            overlay: document.getElementById('cmsConfirmModal'),
            title:   document.getElementById('cmsConfirmTitle'),
            body:    document.getElementById('cmsConfirmBody'),
            extra:   document.getElementById('cmsConfirmExtra'),
            ok:      document.getElementById('cmsConfirmOk'),
            cancel:  document.getElementById('cmsConfirmCancel')
        };
        if (!confirmEls.overlay) { return null; }
        if (confirmEls.ok) {
            // Armed once. The action is cleared before it runs so a double-click
            // cannot fire the same delete twice.
            confirmEls.ok.addEventListener('click', function () {
                var fn = confirmAction;
                confirmAction = null;
                if (typeof fn === 'function') { fn(); }
            });
        }
        return confirmEls;
    }

    function confirmDialog(opts, message, okLabel, onOk) {
        if (typeof opts === 'string') {
            opts = { title: opts, message: message, okLabel: okLabel, onOk: onOk };
        }
        opts = opts || {};
        var els = confirmElements();
        if (!els) { return; }
        if (els.title) { els.title.textContent = opts.title || 'Please confirm'; }
        if (els.body) { els.body.textContent = opts.message || ''; }
        // extraHtml is caller-built markup (a usage list, a filename); the hosts
        // escape their own values before handing it over.
        if (els.extra) { els.extra.innerHTML = opts.extraHtml || ''; }
        if (els.ok) {
            els.ok.style.display = opts.onOk ? '' : 'none';
            els.ok.disabled = false;
            els.ok.textContent = opts.okLabel || 'Delete';
            els.ok.className = 'cms-btn ' + (opts.okKind || 'cms-btn-danger');
        }
        if (els.cancel) { els.cancel.textContent = opts.onOk ? 'Cancel' : 'Close'; }
        confirmAction = (typeof opts.onOk === 'function') ? opts.onOk : null;
        openModal(els.overlay);
    }

    function confirmClose() {
        var els = confirmElements();
        if (els) { closeModal(els.overlay); }
    }

    function confirmBusy(busy) {
        var els = confirmElements();
        if (els && els.ok) { els.ok.disabled = !!busy; }
    }

    /* ---- urlencoded POST → JSON ----
     * Appends the active scope selector (window.CMS_SCOPE) and the CSRF header
     * (window.CMS_CSRF) that CmsAjax mutations require. */
    function post(endpoint, params) {
        var base = (window.CMS_UIR || '') + 'CmsAjax/';
        var body = new URLSearchParams();
        params = params || {};
        Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
        return fetch(base + endpoint + (window.CMS_SCOPE ? '&scope=' + encodeURIComponent(window.CMS_SCOPE) : ''), {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': (window.CMS_CSRF || '') },
            credentials: 'same-origin',
            body: body.toString()
        }).then(function (r) { return r.json(); });
    }

    /* ==================================================================
     * Row-action overflow menu (⋯) — lightweight dropdown, keyboard-reachable.
     *
     * Opt-in (installOverflowMenus()) rather than always-on: only the list
     * surfaces render `[data-overflow-toggle]`, and the scroll listener below
     * is capture-phase, so there is no reason to arm it everywhere.
     * ================================================================== */
    var overflowInstalled = false;

    function closeAllOverflow(except) {
        document.querySelectorAll('.cms-overflow.cms-open').forEach(function (o) {
            if (o !== except) {
                o.classList.remove('cms-open');
                var b = o.querySelector('[data-overflow-toggle]');
                if (b) { b.setAttribute('aria-expanded', 'false'); }
            }
        });
    }

    // Menu is position:fixed (escapes the table-wrap overflow:hidden clip); anchor it
    // to the trigger and flip upward when it would run past the viewport bottom.
    function positionOverflowMenu(toggle, menu) {
        var r = toggle.getBoundingClientRect();
        menu.style.visibility = 'hidden';
        menu.style.display = 'block';
        var mh = menu.offsetHeight, mw = menu.offsetWidth;
        var left = r.right - mw;                // right-align to the trigger
        if (left < 6) { left = 6; }
        if (left + mw > window.innerWidth - 6) { left = window.innerWidth - 6 - mw; }
        var top = r.bottom + 4;
        if (top + mh > window.innerHeight - 6 && r.top - 4 - mh > 6) {
            top = r.top - 4 - mh;              // flip upward
        }
        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
        menu.style.display = '';
        menu.style.visibility = '';
    }

    function installOverflowMenus() {
        if (overflowInstalled) { return; }
        overflowInstalled = true;
        document.addEventListener('click', function (e) {
            var toggle = e.target.closest('[data-overflow-toggle]');
            if (toggle) {
                var wrap = toggle.closest('.cms-overflow');
                var willOpen = !wrap.classList.contains('cms-open');
                closeAllOverflow(wrap);
                wrap.classList.toggle('cms-open', willOpen);
                toggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                if (willOpen) {
                    var menu = wrap.querySelector('.cms-overflow-menu');
                    if (menu) { positionOverflowMenu(toggle, menu); }
                }
                return;
            }
            // Clicking a real menu item, or anywhere outside a menu, closes any open menu.
            // A click on some other control hosted inside a menu is deliberately left alone.
            if (e.target.closest('.cms-overflow-item') || !e.target.closest('.cms-overflow-menu')) {
                closeAllOverflow(null);
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { closeAllOverflow(null); }
        });
        // A fixed-positioned menu would strand on scroll/resize — just close it.
        // (It closes; it does NOT re-anchor.)
        window.addEventListener('scroll', function () { closeAllOverflow(null); }, true);
        window.addEventListener('resize', function () { closeAllOverflow(null); });
    }

    /* ---- The Trash under the page and post lists (cms/_trash.tpl) ----
     * Read again on every open, so something just deleted is there. */
    function trash() {
        var box = document.getElementById('cmsTrash');
        if (!box) { return; }
        var kind = box.getAttribute('data-kind');
        var toggle = box.querySelector('[data-trash-toggle]');
        var list = document.getElementById('cmsTrashList');

        function row(item) {
            var li = document.createElement('li');
            var what = document.createElement('div');
            var small = document.createElement('small');
            var back = document.createElement('button');
            what.className = 'cms-history-what';
            what.textContent = item.title || '(untitled)';
            small.textContent = '/' + item.slug;
            what.appendChild(small);
            back.type = 'button';
            back.className = 'cms-btn cms-btn-sm';
            back.textContent = 'Restore';
            back.setAttribute('aria-label', 'Restore ' + (item.title || 'this ' + kind));
            back.addEventListener('click', function () {
                var data = {};
                data[kind + '_id'] = item[kind + '_id'];
                back.disabled = true;
                post('restore' + kind, data).then(function (res) {
                    if (res && res.ok) { window.location.reload(); return; }
                    back.disabled = false;
                    toast((res && res.error) || 'Could not restore it.', 'error');
                }).catch(function () { back.disabled = false; toast('Could not reach the server.', 'error'); });
            });
            li.append(what, back);
            return li;
        }

        toggle.addEventListener('click', function () {
            list.hidden = !list.hidden;
            toggle.setAttribute('aria-expanded', String(!list.hidden));
            if (list.hidden) { return; }
            list.textContent = 'Loading…';
            post('listtrashed' + kind + 's', {}).then(function (res) {
                if (!res || !res.ok) { list.textContent = (res && res.error) || 'Could not load the Trash.'; return; }
                var items = res[kind + 's'];
                list.replaceChildren.apply(list, items.map(row));
                if (!items.length) { list.textContent = 'The Trash is empty.'; }
            }).catch(function () { list.textContent = 'Could not reach the server.'; });
        });
    }

    /* ==================================================================
     * Bulk select plumbing for the DataTables list surfaces.
     *
     * The only thing that differs between them is the table selector, so the
     * caller passes it and gets the four helpers back. Element ids are shared
     * (cmsBulkBar / cmsBulkCount / cmsCheckAll) and resolved lazily so the
     * helper is order-independent relative to the markup.
     * ================================================================== */
    function bulkSelect(tableSelector) {
        var bulkBar = document.getElementById('cmsBulkBar');
        var bulkCount = document.getElementById('cmsBulkCount');
        var checkAll = document.getElementById('cmsCheckAll');

        // Only checkboxes present in the live DOM tbody (= current DataTables page).
        function visibleRowChecks() {
            return Array.prototype.slice.call(
                document.querySelectorAll(tableSelector + ' tbody .cms-row-check')
            );
        }
        function checkedIds() {
            return visibleRowChecks().filter(function (c) { return c.checked; })
                .map(function (c) { return c.value; });
        }
        function refreshBulkBar() {
            if (!bulkBar) { return; }
            var n = checkedIds().length;
            if (bulkCount) { bulkCount.innerHTML = '<i class="fas fa-check-square"></i>' + n + ' selected'; }
            bulkBar.classList.toggle('cms-open', n > 0);
        }
        function syncSelectAll() {
            if (!checkAll) { return; }
            var boxes = visibleRowChecks();
            var checked = boxes.filter(function (c) { return c.checked; }).length;
            checkAll.checked = boxes.length > 0 && checked === boxes.length;
            checkAll.indeterminate = checked > 0 && checked < boxes.length;
        }
        if (checkAll) {
            checkAll.addEventListener('change', function () {
                visibleRowChecks().forEach(function (c) { c.checked = checkAll.checked; });
                refreshBulkBar();
            });
        }
        // Delegate per-row checkbox changes (rows can re-render on DataTables redraw).
        document.addEventListener('change', function (e) {
            if (e.target.classList && e.target.classList.contains('cms-row-check')) {
                syncSelectAll();
                refreshBulkBar();
            }
        });

        return {
            visibleRowChecks: visibleRowChecks,
            checkedIds: checkedIds,
            refreshBulkBar: refreshBulkBar,
            syncSelectAll: syncSelectAll
        };
    }

    /* ==================================================================
     * Editor-host helpers — Cms_edit.tpl (pages) + Cms_editpost.tpl (posts).
     *
     * NOUN-FREE plumbing only. Each host keeps its own meta form, save params,
     * response handling and markup: those are genuinely disjoint (a page has
     * type/meta_description/reserved-slug rules and renders its meta into the
     * RAIL; a post has excerpt/hero/tags and renders meta inline).
     * ================================================================== */

    /* Debounced autosave. schedule() restarts the timer, cancel() stops it.
     * `enabled` is consulted at schedule time so a host can veto. */
    function autosave(opts) {
        opts = opts || {};
        var delay = opts.delay || 3000;
        var timer = null;
        function cancel() { clearTimeout(timer); }
        function schedule() {
            cancel();
            if (typeof opts.enabled === 'function' && !opts.enabled()) { return; }
            timer = setTimeout(function () {
                if (typeof opts.save === 'function') { opts.save(); }
            }, delay);
        }
        return { schedule: schedule, cancel: cancel };
    }

    /* Warn on unload while the host reports unsaved changes. */
    function guardUnsaved(isDirty) {
        window.addEventListener('beforeunload', function (e) {
            if (typeof isDirty === 'function' && isDirty()) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
    }

    /* In-context preview pane: iframe load/refresh, open/close, and the
     * Desktop/Mobile device-width buttons. Element ids are shared by both hosts.
     * opts:
     *   url()         -> the (cache-busted) preview URL to load  (SAVED state)
     *   live()        -> Promise<html> for the editor's CURRENT, UNSAVED state
     *                    The pane renders what the author is typing rather
     *                    than the last save.
     *   liveDelay     -> debounce, ms, for schedule() (default 600)
     *   ready()       -> true once previewing is possible at all
     *   notReadyMsg   -> toast text when the author opens it before that
     *   onBlock(i)    -> the reader clicked the section drawn by block i (live mode)
     *   openPrefKey   -> localStorage key remembering "pane open?" per browser
     */
    function previewPane(opts) {
        opts = opts || {};
        var toggle     = document.getElementById('cmsPreviewToggle');
        var pane       = document.getElementById('cmsPreviewPane');
        var iframe     = document.getElementById('cmsPreviewIframe');
        var wrap       = document.getElementById('cmsPreviewFrameWrap');
        var noteEl     = document.getElementById('cmsPreviewNote');
        var closeBtn   = document.getElementById('cmsPreviewClose');
        var refreshBtn = document.getElementById('cmsPreviewRefresh');
        var grid       = document.getElementById('cmsEditorGrid');
        var loaded     = false;
        var liveFn     = (typeof opts.live === 'function') ? opts.live : null;
        var liveSeq    = 0;      // guards against an older response landing last
        var liveTimer  = null;

        function ready() { return typeof opts.ready === 'function' ? !!opts.ready() : true; }
        function isOpen() { return !!(pane && pane.classList.contains('cms-preview-open')); }

        /* A status line inside the pane. The preview must never be able to block
         * editing, so a failure is reported HERE and the form is left alone —
         * no toast storm, no disabled buttons, and the last good frame stays on
         * screen rather than being blanked. */
        function setNote(msg, kind) {
            if (!noteEl) { return; }
            noteEl.textContent = msg || '';
            noteEl.className = 'cms-preview-note' + (kind ? ' cms-preview-note-' + kind : '');
            noteEl.style.display = msg ? '' : 'none';
        }

        /* Carrying the reader's scroll offset across a reload. Without it every
         * debounced update yanks the author back to the top of the page they
         * were looking at, which on a sixteen-block page makes the live preview
         * unusable.
         *
         * The frame is sandboxed WITHOUT allow-same-origin (see the iframe in
         * Cms_edit.tpl), so it has a null origin and the parent can no longer
         * read iframe.contentWindow.scrollY or call scrollTo on it — those now
         * throw SecurityError. The offset therefore travels the only way a null
         * origin allows: the frame reports its own scroll by postMessage, and
         * the next document is built carrying the offset to restore. Same
         * behaviour, no same-origin reach.
         *
         * The listener is deliberately paranoid: it is the one thing inside the
         * admin page that the sandboxed document can talk to, so it accepts a
         * message only from THIS frame, only in the expected shape, and does
         * nothing with it but remember a number of pixels or open the block with
         * that position in the list. */
        var frameY = 0;
        function onFrameScrollMessage(e) {
            if (!iframe || !e || e.source !== iframe.contentWindow) { return; }
            var i = e.data && e.data.cmsPreviewBlock;
            if (typeof i === 'number' && i >= 0 && i % 1 === 0 && opts.onBlock) { opts.onBlock(i); return; }
            var y = e.data && e.data.cmsPreviewScrollY;
            if (typeof y !== 'number' || !isFinite(y)) { return; }
            frameY = y > 0 ? (y | 0) : 0;
        }
        window.addEventListener('message', onFrameScrollMessage);

        /* The parent-controlled tail appended to every preview document: restore
         * the offset, then keep reporting it. Appended AFTER the rendered page,
         * so nothing an author writes can reach around it. */
        function scrollBridge(y) {
            return '<script>(function(){var y=' + (y > 0 ? (y | 0) : 0) + ',p=0;'
                + 'function r(){try{window.scrollTo(0,y);}catch(e){}}'
                + 'if(y){r();window.addEventListener("load",r);}'
                + 'window.addEventListener("scroll",function(){if(p){return;}p=1;'
                + 'requestAnimationFrame(function(){p=0;'
                + 'try{parent.postMessage({cmsPreviewScrollY:window.scrollY||0},"*");}catch(e){}});'
                + '},{passive:true});'
                // A click opens the block that drew the section instead of
                // following a link: walk the block markers up to the click.
                + 'document.addEventListener("click",function(e){'
                + 'var w=document.createTreeWalker(document.body,128),n,i=-1,m;'
                + 'while((n=w.nextNode())){'
                + 'if(!(e.target.compareDocumentPosition(n)&2)){break;}'
                + 'm=/^cms-block:(\\d+)$/.exec(n.data);if(m){i=+m[1];}}'
                + 'if(e.target.closest("a")){e.preventDefault();}'
                + 'if(i>=0){parent.postMessage({cmsPreviewBlock:i},"*");}'
                + '},true);})();<\/script>';
        }

        function loadLive() {
            var seq = ++liveSeq;
            var y = frameY;
            setNote(loaded ? 'Updating\u2026' : 'Building preview\u2026');
            // Promise.resolve().then(liveFn) rather than liveFn(): a host callback
            // that throws SYNCHRONOUSLY must land in the .catch below like any
            // other failure, not escape as an uncaught TypeError that leaves the
            // pane stuck on "Updating…".
            Promise.resolve().then(liveFn).then(function (html) {
                if (seq !== liveSeq || !iframe) { return; }   // superseded by a newer edit
                // srcdoc, not src: a POST cannot be an iframe URL, and a fresh
                // document (rather than an injected fragment) is what lets the
                // public stylesheets cascade and frontdoor.js — a parse-time
                // IIFE with no re-init hook — actually run for each preview.
                // The scroll bridge rides along on the end; `y` was read before
                // the request went out, so a slow render cannot lose the offset.
                iframe.srcdoc = html + scrollBridge(y);
                loaded = true;
                setNote('');
            }).catch(function (err) {
                if (seq !== liveSeq) { return; }
                setNote((err && err.message)
                    || 'Preview could not update. Your edits are safe \u2014 they are still in the form.', 'error');
            });
        }

        function load() {
            if (!ready() || !iframe) { return; }
            if (liveFn) { loadLive(); return; }
            iframe.src = opts.url();
            loaded = true;
        }
        // Only reload when the pane is open (or, in the saved-URL mode, already
        // loaded) — avoids fetching a preview the editor never opened, and in
        // live mode avoids re-rendering into a pane nobody is looking at.
        function refresh() {
            if (!ready() || !iframe) { return; }
            if (isOpen() || (!liveFn && loaded)) { load(); }
        }
        /* Debounced refresh, for a host that wants the preview to follow typing.
         * No-ops when there is nothing on screen to update, so an unopened pane
         * costs nothing per keystroke. */
        function schedule() {
            // Closed pane -> nothing on screen to update, so no request. (open()
            // re-renders on the way in, so reopening never shows stale content.)
            if (!liveFn || !ready() || !isOpen()) { return; }
            if (liveTimer) { clearTimeout(liveTimer); }
            liveTimer = setTimeout(function () { liveTimer = null; load(); },
                (typeof opts.liveDelay === 'number') ? opts.liveDelay : 600);
        }
        function rememberOpen(isOpenNow) {
            if (!opts.openPrefKey) { return; }
            try { localStorage.setItem(opts.openPrefKey, isOpenNow ? '1' : '0'); } catch (e) {}
        }
        function open(remember) {
            if (!ready()) { toast(opts.notReadyMsg || 'Save first to preview.', 'error'); return; }
            if (pane) { pane.classList.add('cms-preview-open'); pane.setAttribute('aria-hidden', 'false'); }
            if (grid) { grid.classList.add('cms-preview-active'); }
            if (toggle) { toggle.classList.add('cms-btn-active'); }
            if (remember !== false) { rememberOpen(true); }
            // Live mode always re-renders on open: the pane may have been closed
            // through a dozen edits, and schedule() deliberately skipped them.
            if (liveFn || !loaded) { load(); }
        }
        function close(remember) {
            if (pane) { pane.classList.remove('cms-preview-open'); pane.setAttribute('aria-hidden', 'true'); }
            if (grid) { grid.classList.remove('cms-preview-active'); }
            if (toggle) { toggle.classList.remove('cms-btn-active'); }
            if (remember !== false) { rememberOpen(false); }
        }

        if (toggle) {
            toggle.addEventListener('click', function () {
                if (toggle.disabled) { return; }
                if (isOpen()) { close(); return; }
                open();
                // Stacked under the form on a narrow screen: go to it.
                if (pane && window.matchMedia('(max-width: 1100px)').matches) { pane.scrollIntoView({ block: 'start' }); }
            });
        }
        if (closeBtn) { closeBtn.addEventListener('click', close); }
        if (refreshBtn) { refreshBtn.addEventListener('click', function () { load(); }); }

        /* "Computer" shows the page as wide as a computer shows it, scaled down
         * to fit, so its phone layout never appears by accident. */
        function fit() {
            if (!wrap || !iframe) { return; }
            var scale = wrap.getAttribute('data-device') === 'desktop' ? Math.min(1, wrap.clientWidth / 1280) : 1;
            iframe.style.width = scale < 1 ? '1280px' : '';
            iframe.style.height = scale < 1 ? (wrap.clientHeight / scale) + 'px' : '';
            iframe.style.transform = scale < 1 ? 'scale(' + scale + ')' : '';
        }
        if (wrap && window.ResizeObserver) { new ResizeObserver(fit).observe(wrap); }

        // Desktop / Mobile device-width toggle.
        Array.prototype.forEach.call(document.querySelectorAll('.cms-devbtn'), function (btn) {
            btn.addEventListener('click', function () {
                var dev = btn.getAttribute('data-device') || 'desktop';
                Array.prototype.forEach.call(document.querySelectorAll('.cms-devbtn'), function (b) {
                    b.classList.toggle('cms-devbtn-active', b === btn);
                });
                if (wrap) { wrap.setAttribute('data-device', dev); fit(); }
            });
        });

        /* Open by default on a window wide enough for two columns: the rendered
         * result is PRESENT, not something the author has to go and ask for.
         * 1100px is the editor's own two-column threshold (see the
         * cms-editor-haspreview media query): the
         * blocks column needs ~430px before its two-up field rows collapse, the
         * pane declares minmax(360px, .95fr), and the rail takes 220-258px.
         * Below that the pane is a toggle that stacks under the form.
         * An author who closes it keeps it closed, per browser. */
        if (liveFn && opts.openPrefKey && window.matchMedia
            && window.matchMedia('(min-width: 1100px)').matches) {
            var pref = null;
            try { pref = localStorage.getItem(opts.openPrefKey); } catch (e) {}
            // Deferred a tick ON PURPOSE. Both hosts construct the pane BEFORE
            // they boot the block engine, so opening synchronously would post an
            // empty block list and paint a blank page the author then has to
            // trigger a refresh out of. A macrotask lets the rest of the host
            // script — CmsBlockEditor.init() included — finish first.
            if (pref !== '0') {
                setTimeout(function () { if (ready()) { open(false); } }, 0);
            }
        }

        return {
            load: load, refresh: refresh, schedule: schedule,
            open: open, close: close, isOpen: isOpen
        };
    }

    /* Swap a broken <img> for a real placeholder.
     *
     * The browser's broken-image glyph is the problem this exists to solve: it
     * looks the same whether the file is genuinely gone from the media library
     * (and therefore broken on the PUBLIC site too) or merely failed to reach
     * this one request. The placeholder says "missing" and keeps the element's
     * footprint, so nothing below it jumps.
     *
     * Lifted out of Cms_media.tpl, which now delegates here, so the block
     * editor's image fields get the same treatment instead of a second copy.
     *
     *   img   the <img> that errored
     *   cls   the size/shape class of the thumbnail it replaces
     *   opts  {icon, tip} — icon defaults to fa-image; tip becomes data-tip
     * Returns the placeholder node, or null when one was already applied.
     */
    function thumbFallback(img, cls, opts) {
        if (!img || img.dataset.fbApplied) { return null; }
        img.dataset.fbApplied = '1';
        opts = opts || {};
        var ph = document.createElement('div');
        ph.className = (cls || 'cms-media-thumb') + ' cms-empty-thumb cms-missing-thumb';
        var icon = document.createElement('i');
        icon.className = 'fas ' + (opts.icon || 'fa-image');
        icon.setAttribute('aria-hidden', 'true');
        ph.appendChild(icon);
        if (opts.tip) { ph.setAttribute('data-tip', opts.tip); }
        if (img.parentNode) { img.parentNode.replaceChild(ph, img); }
        return ph;
    }

    /* ==================================================================
       personaSearch — the shared ORK player autocomplete for CMS admin
       surfaces.

       ONE body-appended dropdown for the whole page. The body append is
       required so the dropdown can be position:fixed out of any modal or
       overflow context that would otherwise clip it (see the standing rule
       about autocompletes inside modals); it is created once and repositioned
       per input, so wiring several fields does not leak a node apiece.

       Scoping: KingdomAjax/playersearch's `scope` parameter is the SEARCH
       scope — 'own' | 'exclude' | 'all' — NOT the CMS site selector. Passing
       the site selector into it (as the staff-roster picker still does) yields
       an empty result set, because neither 'k:5' nor '' is a valid value.

       A positive kingdomId searches that kingdom's roster ('own'); 0 searches
       every player ('all'). The CALLER decides which, because only it knows
       the page's context — see the project rule that every player search is
       scoped to its context unless it is one of the documented site-wide
       exceptions.

         personaSearch(inputEl, { kingdomId, onPick, minChars })
           onPick(row)  row = {MundaneId, Persona, KAbbr, PAbbr, …}

       Returns { destroy() } so a caller can unwire a field it rebuilds.
       ================================================================== */

    var personaDd = null;

    function personaDropdown() {
        if (!personaDd || !personaDd.parentNode) {
            personaDd = document.createElement('div');
            personaDd.className = 'kn-ac-results cms-persona-ac';
            personaDd.style.display = 'none';
            document.body.appendChild(personaDd);
        }
        return personaDd;
    }

    // The input the singleton dropdown is currently anchored to, and a ONE-TIME
    // scroll/resize hook that keeps it there. Both live at module scope because
    // the dropdown does.
    var activeInput = null;
    var repositionArmed = false;

    function armReposition() {
        if (repositionArmed) { return; }
        repositionArmed = true;
        var onReposition = function () {
            var dd = personaDropdown();
            if (activeInput && dd.classList.contains('kn-ac-open')) {
                positionDropdown(activeInput, dd);
            }
        };
        window.addEventListener('scroll', onReposition, true);
        window.addEventListener('resize', onReposition);
    }

    function positionDropdown(input, dd) {
        var r = input.getBoundingClientRect();
        dd.style.position = 'fixed';
        dd.style.left = r.left + 'px';
        dd.style.top = (r.bottom + 2) + 'px';
        dd.style.width = r.width + 'px';
        dd.style.zIndex = '99999';
    }

    function personaSearch(input, opts) {
        if (!input) { return { destroy: function () {} }; }
        opts = opts || {};
        var minChars = opts.minChars || 2;
        var timer = null;
        var ctrl = null;

        function close() {
            var dd = personaDropdown();
            dd.classList.remove('kn-ac-open');
            dd.style.display = 'none';
        }
        function open() {
            var dd = personaDropdown();
            activeInput = input;
            positionDropdown(input, dd);
            dd.style.display = 'block';
            dd.classList.add('kn-ac-open');
        }
        function cancel() {
            if (timer) { clearTimeout(timer); timer = null; }
            if (ctrl) { ctrl.abort(); ctrl = null; }
        }

        function search(term) {
            cancel();
            ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;

            var kid = parseInt(opts.kingdomId, 10) || 0;
            // A kingdom site searches its own roster; everything else searches
            // all players. Note `&`, never `?` — UIR already ends in '?Route='.
            var url = (window.CMS_UIR || '') + 'KingdomAjax/playersearch/' + kid
                + '&scope=' + (kid > 0 ? 'own' : 'all')
                + '&q=' + encodeURIComponent(term);

            fetch(url, ctrl ? { signal: ctrl.signal } : undefined)
                .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); })
                .then(function (rows) {
                    var dd = personaDropdown();
                    dd.innerHTML = '';
                    if (!rows || !rows.length) {
                        var none = document.createElement('div');
                        none.className = 'kn-ac-item kn-ac-none';
                        none.textContent = 'No matches';
                        dd.appendChild(none);
                        open();
                        return;
                    }
                    rows.forEach(function (row) {
                        var loc = [row.KAbbr, row.PAbbr].filter(Boolean).join(':');
                        var item = document.createElement('div');
                        item.className = 'kn-ac-item';
                        item.innerHTML = esc(row.Persona)
                            + (loc ? ' <span class="kn-ac-meta">' + esc(loc) + '</span>' : '');
                        // mousedown, not click: the input's own blur would close
                        // the dropdown before a click ever landed.
                        item.addEventListener('mousedown', function (e) {
                            e.preventDefault();
                            close();
                            if (opts.onPick) { opts.onPick(row); }
                        });
                        dd.appendChild(item);
                    });
                    open();
                })
                .catch(function () { /* aborted or failed — leave the field as typed */ });
        }

        function onInput() {
            var term = input.value.trim();
            if (timer) { clearTimeout(timer); }
            if (term.length < minChars) { cancel(); close(); return; }
            timer = setTimeout(function () { search(term); }, 220);
        }
        function onBlur() { cancel(); setTimeout(close, 120); }
        function onFocus() { activeInput = input; }

        input.setAttribute('autocomplete', 'off');
        input.addEventListener('input', onInput);
        input.addEventListener('focus', onFocus);
        input.addEventListener('blur', onBlur);
        // Scroll/resize repositioning is armed ONCE for the page, not per field:
        // the dropdown is a singleton, so per-field handlers would all fire on
        // every scroll and reposition it under whichever input ran last.
        armReposition();

        return {
            close: close,
            destroy: function () {
                cancel();
                close();
                if (activeInput === input) { activeInput = null; }
                input.removeEventListener('input', onInput);
                input.removeEventListener('focus', onFocus);
                input.removeEventListener('blur', onBlur);
            }
        };
    }

    window.CmsAdmin = {
        thumbFallback: thumbFallback,
        personaSearch: personaSearch,
        esc: esc,
        toast: toast,
        undoableToast: undoableToast,
        post: post,
        modal: { open: openModal, close: closeModal },
        confirm: confirmDialog,
        confirmClose: confirmClose,
        confirmBusy: confirmBusy,
        installOverflowMenus: installOverflowMenus,
        trash: trash,
        bulkSelect: bulkSelect,
        autosave: autosave,
        guardUnsaved: guardUnsaved,
        previewPane: previewPane
    };
})();
