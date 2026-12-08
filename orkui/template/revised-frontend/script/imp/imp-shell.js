/*
 * ImpShell: the Marketing suite shell on every gated IMP page.
 *
 * Imp_header.tpl prints #imp-shell-data and loads imp-shell-core.js, then this
 * file, before the page's own scripts, so window.ImpShell exists for them.
 *
 *   ImpShell.scope                  {token, name, role, isAdmin}
 *   ImpShell.module                 {key, label}
 *   ImpShell.page                   'browse'
 *   ImpShell.config()               {uir, csrf, scope, scopeName, role, isAdmin} for ImpApi.configure()
 *   ImpShell.url(moduleKey, query)  the module's landing URL in this scope + query; '' when not available
 *   ImpShell.context()              null | {kind, id, origin, verb, label, backUrl, backLabel, title, date,
 *                                           channel, eventId, photoId, sizeKey, canAttach}
 *   ImpShell.clearContext()         removes the chip; context() then returns null
 *   ImpShell.registerDirty(thing, fn)  unsaved-work probe; returns an unregister function
 *   ImpShell.isDirty()
 *   ImpShell.go(url)                navigate, through the leave bar when there is unsaved work
 *   ImpShell.confirmLeave()         Promise<boolean>; true at once when clean
 *   ImpShell.setWaiting(n)          every [data-imp-waiting="team"] count (hidden at 0)
 *   ImpShell.on / off / emit        the shell bus ('export', 'designsaved', ...)
 *   ImpShell.openHelp(docKey)       the Help sheet on a topic (default: the page's)
 *
 * Behaviour: the suite nav disclosure (phones), the leave guard on
 * a[data-imp-guard] and on the "Working for" switcher, and the Help sheet
 * (one cached reply per topic). No native dialogs and no beforeunload.
 */
(function (root) {
    'use strict';

    var doc = root.document;
    var Core = root.ImpShellCore;
    if (!doc || !Core) return;

    function byId(id) { return doc.getElementById(id); }

    function readData() {
        var el = byId('imp-shell-data');
        if (!el) return {};
        try {
            var d = JSON.parse(el.textContent || '{}');
            return d && typeof d === 'object' ? d : {};
        } catch (e) {
            return {};
        }
    }

    var D = readData();
    var scope = D.scope || { token: '', name: '', role: 'member', isAdmin: false };
    var module = D.module || { key: 'home', label: 'Marketing' };
    var urls = D.urls || {};
    var help = D.help || { doc: 'imp', title: '', release: true };
    var ctx = D.context && typeof D.context === 'object' ? D.context : null;

    var dirty = Core.createDirty();
    var bus = Core.createBus();
    var rootEl = doc.querySelector('.imp-root') || doc.body;

    // -----------------------------------------------------------------------
    // Leave guard
    // -----------------------------------------------------------------------

    var bar = byId('imp-leave');
    var barText = byId('imp-leave-text');
    var stayBtn = byId('imp-leave-stay');
    var goBtn = byId('imp-leave-go');
    var asking = null;      // {resolve, focusBack} while the bar is up
    var leaving = false;    // Leave was chosen: never guard again on this page

    function navigate(url) {
        if (!url) return;
        leaving = true;
        root.location.assign(url);
    }

    function settle(ok) {
        var a = asking;
        if (!a) return;
        asking = null;
        if (bar) bar.hidden = true;
        if (!ok && a.focusBack && typeof a.focusBack.focus === 'function') a.focusBack.focus();
        a.resolve(ok);
    }

    /** Resolves true when there is nothing to lose or the viewer chose Leave. */
    function askLeave(focusBack) {
        if (leaving || !dirty.isDirty()) return Promise.resolve(true);
        // Without the bar's markup there is no way to ask: keep the work.
        if (!bar || !barText || !stayBtn || !goBtn) return Promise.resolve(false);
        if (asking) settle(false);
        return new Promise(function (resolve) {
            asking = { resolve: resolve, focusBack: focusBack || null };
            barText.textContent = Core.leaveText(module.label, dirty.thing());
            bar.hidden = false;
            stayBtn.focus();
        });
    }

    if (stayBtn) stayBtn.addEventListener('click', function () { settle(false); });
    if (goBtn) goBtn.addEventListener('click', function () { settle(true); });

    // One delegated listener for every guarded link on the page.
    rootEl.addEventListener('click', function (e) {
        if (e.defaultPrevented || leaving) return;
        var a = e.target && e.target.closest ? e.target.closest('a[data-imp-guard]') : null;
        if (!a || !Core.isPlainClick(e)) return;
        var link = {
            href: a.getAttribute('href'),
            target: a.getAttribute('target'),
            download: a.hasAttribute('download') ? a.getAttribute('download') : undefined,
            current: a.getAttribute('aria-current') === 'page'
        };
        if (!Core.shouldGuard(link) || !dirty.isDirty()) return;
        e.preventDefault();
        askLeave(a).then(function (ok) { if (ok) navigate(a.href); });
    });

    // "Working for": the same path; Stay puts the previous group back.
    var scopeSel = byId('imp-scope-select');
    if (scopeSel) {
        var lastIndex = scopeSel.selectedIndex;
        scopeSel.addEventListener('change', function () {
            var url = scopeSel.value;
            askLeave(scopeSel).then(function (ok) {
                if (ok) {
                    navigate(url);
                } else {
                    scopeSel.selectedIndex = lastIndex;
                }
            });
        });
    }

    // -----------------------------------------------------------------------
    // Suite nav disclosure (only visible as a disclosure under 600px)
    // -----------------------------------------------------------------------

    var nav = byId('imp-suite-nav');
    var toggle = byId('imp-suite-toggle');

    function navOpen() { return !!nav && nav.hasAttribute('data-open'); }

    function setNav(open, focusToggle) {
        if (!nav || !toggle) return;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) nav.setAttribute('data-open', '');
        else nav.removeAttribute('data-open');
        if (!open && focusToggle) toggle.focus();
    }

    if (nav && toggle) {
        nav.classList.add('imp-js');
        toggle.addEventListener('click', function () { setNav(!navOpen(), false); });
        doc.addEventListener('click', function (e) {
            if (navOpen() && !nav.contains(e.target)) setNav(false, false);
        });
    }

    // -----------------------------------------------------------------------
    // Help sheet
    // -----------------------------------------------------------------------

    var helpBtn = byId('imp-help-btn');
    var helpBox = byId('imp-help');
    var helpBody = byId('imp-help-body');
    var helpClose = byId('imp-help-close');
    var helpTitle = byId('imp-help-title');
    var helpRelease = byId('imp-help-release');
    var helpOverview = byId('imp-help-overview');
    var helpCache = {};     // requested topic -> {html, key, title, release}
    var helpWant = '';      // the topic the sheet is showing or loading
    var helpOpener = null;

    function helpMsg(text, isError) {
        if (!helpBody) return;
        helpBody.innerHTML = '';
        var p = doc.createElement('p');
        p.className = isError ? 'imp-msg imp-msg-error' : 'imp-muted';
        if (isError) p.setAttribute('role', 'alert');
        p.textContent = text;
        helpBody.appendChild(p);
    }

    function helpRender(d) {
        helpBody.innerHTML = String(d.html || '');
        helpBody.scrollTop = 0;
        if (helpTitle && d.title) helpTitle.textContent = String(d.title);
        if (helpRelease) helpRelease.hidden = !d.release;
        if (helpOverview) helpOverview.hidden = d.key === 'imp';
    }

    function helpLoad(key) {
        helpWant = key;
        if (helpCache[key]) {
            helpRender(helpCache[key]);
            return;
        }
        helpMsg('Loading the guide…', false);
        root.fetch((D.uir || '') + 'ImpAjax/help', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'Accept': 'application/json',
                'X-CSRF-Token': D.csrf || ''
            },
            body: 'Doc=' + encodeURIComponent(key)
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (d && d.status === 0) {
                helpCache[key] = { html: d.html, key: d.key, title: d.title, release: !!d.release };
                if (helpWant === key) helpRender(helpCache[key]);
                return;
            }
            if (helpWant !== key) return;
            helpMsg(d && d.status === 5 ? 'You’ve been signed out — reload the page to sign in again.'
                : ((d && d.error) || 'Couldn’t load the guide. Try again.'), true);
        }).catch(function () {
            if (helpWant === key) helpMsg('Couldn’t load the guide. Check your connection and try again.', true);
        });
    }

    function openHelp(docKey) {
        if (!helpBox || !helpBody) return;
        var key = String(docKey || help.doc || 'imp');
        if (helpBox.hidden) helpOpener = doc.activeElement;
        helpBox.hidden = false;
        doc.documentElement.style.overflow = 'hidden'; // clamp <html>, never body (house rule)
        if (helpBtn) helpBtn.setAttribute('aria-expanded', 'true');
        if (helpWant !== key || !helpCache[key]) helpLoad(key);
        if (helpClose) helpClose.focus();
    }

    function shutHelp() {
        if (!helpBox) return;
        helpBox.hidden = true;
        doc.documentElement.style.overflow = '';
        if (helpBtn) helpBtn.setAttribute('aria-expanded', 'false');
        var back = helpOpener && helpOpener !== doc.body ? helpOpener : helpBtn;
        helpOpener = null;
        if (back && typeof back.focus === 'function') back.focus();
    }

    if (helpBox && helpBody) {
        if (helpBtn) helpBtn.addEventListener('click', function () { openHelp(help.doc); });
        if (helpClose) helpClose.addEventListener('click', shutHelp);
        if (helpOverview) {
            helpOverview.addEventListener('click', function () {
                helpLoad('imp');
                helpBody.focus();
            });
        }
        helpBox.addEventListener('click', function (e) { if (e.target === helpBox) shutHelp(); });
        helpBox.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                shutHelp();
                return;
            }
            if (e.key !== 'Tab') return;
            // Keep Tab inside the sheet.
            var f = Array.prototype.filter.call(
                helpBox.querySelectorAll('button, a[href], [tabindex="-1"]'),
                function (el) { return !el.hidden && el.offsetParent !== null; }
            );
            if (!f.length) return;
            var first = f[0];
            var last = f[f.length - 1];
            if (e.shiftKey && doc.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && doc.activeElement === last) { e.preventDefault(); first.focus(); }
        });
    }

    // Escape: the leave bar first (Stay), then the open nav list.
    doc.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (asking) {
            e.preventDefault();
            settle(false);
            return;
        }
        if (navOpen()) {
            e.preventDefault();
            setNav(false, true);
        }
    });

    // -----------------------------------------------------------------------
    // Counts
    // -----------------------------------------------------------------------

    function setWaiting(n) {
        n = Math.max(0, parseInt(n, 10) || 0);
        D.waiting = n;
        var els = doc.querySelectorAll('[data-imp-waiting="team"]');
        for (var i = 0; i < els.length; i++) {
            els[i].hidden = n < 1;
            els[i].innerHTML = '<span aria-hidden="true">' + n + '</span><span class="rp-sr-only">'
                + Core.waitingText(n) + '</span>';
        }
    }

    // -----------------------------------------------------------------------
    // Public interface
    // -----------------------------------------------------------------------

    root.ImpShell = {
        scope: scope,
        module: module,
        page: String(D.page || ''),
        config: function () {
            return {
                uir: String(D.uir || ''),
                csrf: String(D.csrf || ''),
                scope: String(scope.token || ''),
                scopeName: String(scope.name || ''),
                role: String(scope.role || 'member'),
                isAdmin: !!scope.isAdmin
            };
        },
        url: function (moduleKey, query) {
            var base = Object.prototype.hasOwnProperty.call(urls, moduleKey) ? urls[moduleKey] : '';
            return base ? Core.buildUrl(base, query) : '';
        },
        context: function () {
            if (!ctx) return null;
            var copy = {};
            Object.keys(ctx).forEach(function (k) { copy[k] = ctx[k]; });
            return copy;
        },
        clearContext: function () {
            ctx = null;
            var chip = byId('imp-context');
            if (chip && chip.parentNode) chip.parentNode.removeChild(chip);
        },
        registerDirty: function (thing, fn) { return dirty.register(thing, fn); },
        isDirty: function () { return dirty.isDirty(); },
        go: function (url) {
            askLeave(doc.activeElement).then(function (ok) { if (ok) navigate(url); });
        },
        confirmLeave: function () { return askLeave(doc.activeElement); },
        setWaiting: setWaiting,
        on: bus.on,
        off: bus.off,
        emit: bus.emit,
        openHelp: openHelp
    };
})(window);
