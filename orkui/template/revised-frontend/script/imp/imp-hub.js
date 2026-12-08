/*
 * Marketing home page (Imp_home.tpl): the four things the hub does in place
 * (shell-design §7.3). Needs ImpApi; reads window.ImpConfig
 * {uir, csrf, scope, scopeName, role} (ImpShell.config() is the fallback).
 *
 *   [data-hub-post]      "Did this go out? Mark posted" on an Overdue row:
 *                        posts ImpAjax/hubmarkposted {scope, item_id}; on
 *                        success the button becomes the returned status label
 *                        and the week's role="status" line says so; on failure
 *                        the row shows the error with an "Open" link (the
 *                        row's data-open URL).
 *   [data-hub-dismiss]   "Got it" / "Hide this list": posts ImpAjax/hubdismiss
 *                        {scope, what}; on success the block is removed and
 *                        focus moves to the next block's heading.
 *   .imp-hub-swatch      copies its data-hex (Clipboard API, else a temporary
 *                        <textarea> + execCommand) and announces "Copied #hex".
 *   #imp-hub-week-more   "Show n more": toggles aria-expanded and .is-open on
 *                        the week list (CSS folds rows only at 600px and under).
 *
 * No native dialogs; every message is in the page.
 */
(function () {
    'use strict';

    var hub = document.getElementById('imp-hub');
    if (!hub || !window.ImpApi) return;

    var C = window.ImpConfig || (window.ImpShell && window.ImpShell.config ? window.ImpShell.config() : {}) || {};
    window.ImpApi.configure(C);
    var scope = String(C.scope || '');

    function closest(el, sel) {
        while (el && el.nodeType === 1) {
            if (el.matches(sel)) return el;
            el = el.parentElement;
        }
        return null;
    }

    function say(id, text) {
        var el = document.getElementById(id);
        if (!el) return;
        // Clear first so a repeated message is announced again.
        el.textContent = '';
        window.setTimeout(function () { el.textContent = text; }, 30);
    }

    /** Show an error in a row's or block's inline message, with an optional "Open" link. */
    function showError(host, message, openUrl) {
        var msg = host ? host.querySelector('.imp-hub-row-msg') : null;
        if (!msg) return;
        msg.textContent = '';
        msg.appendChild(document.createTextNode(String(message || 'Something went wrong. Please try again.') + ' '));
        if (openUrl) {
            var a = document.createElement('a');
            a.href = openUrl;
            a.className = 'imp-hub-link';
            a.textContent = 'Open';
            msg.appendChild(a);
        }
        msg.hidden = false;
    }

    function clearError(host) {
        var msg = host ? host.querySelector('.imp-hub-row-msg') : null;
        if (msg) {
            msg.hidden = true;
            msg.textContent = '';
        }
    }

    function busy(btn, on) {
        btn.disabled = on;
        btn.setAttribute('aria-busy', on ? 'true' : 'false');
    }

    // -- Mark posted ---------------------------------------------------------

    function markPosted(btn) {
        var row = closest(btn, '.imp-hub-row');
        var itemId = parseInt(btn.getAttribute('data-hub-post'), 10) || 0;
        if (!row || itemId <= 0 || btn.disabled) return;
        var titleEl = row.querySelector('.imp-hub-title');
        var title = titleEl ? titleEl.textContent : '';
        clearError(row);
        busy(btn, true);
        window.ImpApi.post('hubmarkposted', { scope: scope, item_id: itemId }).then(function (r) {
            var label = String(r.status_label || 'Posted');
            var done = document.createElement('span');
            done.className = 'imp-hub-posted-done';
            var icon = document.createElement('i');
            icon.className = 'fas fa-circle-check';
            icon.setAttribute('aria-hidden', 'true');
            done.appendChild(icon);
            done.appendChild(document.createTextNode(label));
            btn.parentNode.replaceChild(done, btn);
            row.classList.add('is-posted');
            say('imp-hub-week-status', (title ? '“' + title + '”: ' : '') + label + '.');
        }, function (e) {
            busy(btn, false);
            showError(row, e && e.message, row.getAttribute('data-open') || '');
        });
    }

    // -- Dismiss a block -----------------------------------------------------

    /** The next block's heading (or the next block itself) to take focus after one is removed. */
    function nextFocus(block) {
        var el = block.nextElementSibling;
        while (el) {
            var h = el.querySelector('h2[tabindex]');
            if (h) return h;
            var a = el.querySelector('a[href], button:not([disabled])');
            if (a) return a;
            el = el.nextElementSibling;
        }
        var prev = block.previousElementSibling;
        while (prev) {
            var ph = prev.querySelector('h2[tabindex]');
            if (ph) return ph;
            prev = prev.previousElementSibling;
        }
        return null;
    }

    function dismiss(btn) {
        var block = closest(btn, '.imp-hub-block');
        var what = String(btn.getAttribute('data-hub-dismiss') || '');
        if (!block || !what || btn.disabled) return;
        clearError(block);
        busy(btn, true);
        window.ImpApi.post('hubdismiss', { scope: scope, what: what }).then(function () {
            var target = nextFocus(block);
            block.parentNode.removeChild(block);
            if (target) target.focus();
        }, function (e) {
            busy(btn, false);
            showError(block, e && e.message, '');
        });
    }

    // -- Swatch copy ---------------------------------------------------------

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(function () { return fallbackCopy(text); });
        }
        return fallbackCopy(text);
    }

    function fallbackCopy(text) {
        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.top = '0';
            ta.style.left = '0';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            document.body.removeChild(ta);
            if (ok) resolve(); else reject(new Error('copy'));
        });
    }

    function copySwatch(btn) {
        var hex = String(btn.getAttribute('data-hex') || '');
        if (!/^#[0-9a-f]{6}$/i.test(hex)) return;
        copyText(hex).then(function () {
            say('imp-hub-brand-status', 'Copied ' + hex);
            btn.classList.add('is-copied');
            window.setTimeout(function () { btn.classList.remove('is-copied'); }, 1500);
        }, function () {
            say('imp-hub-brand-status', 'Couldn’t copy. The color is ' + hex + '.');
        });
        btn.focus();
    }

    // -- Show n more ---------------------------------------------------------

    function toggleMore(btn) {
        var list = document.getElementById(btn.getAttribute('aria-controls') || 'imp-hub-week-list');
        if (!list) return;
        if (!btn.hasAttribute('data-more-label')) btn.setAttribute('data-more-label', btn.textContent);
        var open = btn.getAttribute('aria-expanded') !== 'true';
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        list.classList.toggle('is-open', open);
        btn.textContent = open ? 'Show fewer' : btn.getAttribute('data-more-label');
        if (open) {
            var first = list.querySelector('.imp-hub-row-more a[href], .imp-hub-row-more button');
            if (first) first.focus();
        }
    }

    // -- In-page jumps (the Needs-you strip, "N events coming up") ------------

    function jump(link) {
        var id = (link.getAttribute('href') || '').slice(1);
        var target = id ? document.getElementById(id) : null;
        var heading = target ? target.querySelector('h2[tabindex]') : null;
        if (heading) window.setTimeout(function () { heading.focus(); }, 0);
    }

    hub.addEventListener('click', function (e) {
        var t = e.target;
        var el;
        if ((el = closest(t, '[data-hub-post]'))) {
            e.preventDefault();
            markPosted(el);
        } else if ((el = closest(t, '[data-hub-dismiss]'))) {
            e.preventDefault();
            dismiss(el);
        } else if ((el = closest(t, '.imp-hub-swatch[data-hex]'))) {
            e.preventDefault();
            copySwatch(el);
        } else if ((el = closest(t, '#imp-hub-week-more'))) {
            e.preventDefault();
            toggleMore(el);
        } else if ((el = closest(t, 'a[href^="#imp-"]'))) {
            jump(el);
        }
    });
})();
