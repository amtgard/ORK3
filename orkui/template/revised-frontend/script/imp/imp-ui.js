/*
 * ImpUi: the small page helpers Marketing's pages share. Imp_header.tpl loads
 * it before every page script; pages without that header (Imp/donate,
 * Imp/myphotos and the public pages) don't have it.
 *
 *   ImpUi.esc(s)                   text -> safe HTML
 *   ImpUi.niceDate(s)              'YYYY-MM-DD hh:mm:ss' -> 'Dec 7, 2026'
 *   ImpUi.say(el, text, icon)      show (or with no text, hide) a .imp-msg box
 *   ImpUi.formError(form, text)    say() in the form's own .imp-msg-error
 *   ImpUi.busy(btn, on, label)     the request is running: spinner and label
 *   ImpUi.copyText(text)           -> Promise; rejects with words to show
 *   ImpUi.inlineRows({cls, dtFor}) one form at a time, in a row under a table row
 */
(function (root) {
    'use strict';

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function niceDate(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(s || ''));
        if (!m) return '';
        var d = new Date(+m[1], +m[2] - 1, +m[3]);
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function say(el, text, icon) {
        if (!el) return;
        if (!text) { el.hidden = true; el.innerHTML = ''; return; }
        var i = icon || (el.classList.contains('imp-msg-error') ? 'fa-circle-exclamation' : 'fa-circle-check');
        el.innerHTML = '<i class="fas ' + i + '" aria-hidden="true"></i><span>' + esc(text) + '</span>';
        el.hidden = false;
    }

    function formError(form, text) { say(form && form.querySelector('.imp-msg-error'), text); }

    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            btn.setAttribute('data-was', btn.innerHTML);
            btn.disabled = true;
            // An icon-only desktop button keeps its words in .imp-btn-label (clipped on desktop, shown on touch).
            var lc = btn.classList.contains('imp-btn-icon-desk') ? ' class="imp-btn-label"' : '';
            btn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i><span' + lc + '>' + esc(label) + '</span>';
        } else {
            btn.disabled = false;
            if (btn.hasAttribute('data-was')) btn.innerHTML = btn.getAttribute('data-was');
            btn.removeAttribute('data-was');
        }
    }

    /** Clipboard write, with a temporary textarea where the browser has no clipboard or refuses. */
    function copyText(text) {
        var t = String(text || '');
        var nav = root.navigator;
        if (nav && nav.clipboard && typeof nav.clipboard.writeText === 'function') {
            return nav.clipboard.writeText(t).catch(function () { return legacyCopy(t); });
        }
        return legacyCopy(t);
    }

    function legacyCopy(t) {
        var doc = root.document;
        return new Promise(function (resolve, reject) {
            var ta = doc.createElement('textarea');
            ta.value = t;
            ta.setAttribute('readonly', '');
            // Fixed at the top: selecting it never scrolls the page.
            ta.style.position = 'fixed';
            ta.style.top = '0';
            ta.style.left = '0';
            ta.style.opacity = '0';
            doc.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = doc.execCommand('copy'); } catch (e) { ok = false; }
            doc.body.removeChild(ta);
            if (ok) resolve(); else reject(new Error("Couldn't copy. Select the text and copy it yourself."));
        });
    }

    /**
     * cls: the class of the box in the row. dtFor(tr): the DataTable that draws
     * tr's table now, or null for a plain table.
     *   open(tr, opener, tplId, onClose)  <template> tplId under tr -> the form inside it, or null
     *   close(refocus)                    remove the row; refocus = back to its opener
     *   isOpen(tr, opener)                that row, from that button; no arguments = any row
     */
    function inlineRows(opts) {
        var doc = root.document;
        var cur = null;   // {tr, opener, row (DataTables row) | null, child (the inline <tr>), onClose}

        function close(refocus) {
            if (!cur) return;
            var was = cur;
            cur = null;
            if (was.onClose) was.onClose();
            if (was.row) was.row.child.remove();
            else if (was.child && was.child.parentNode) was.child.parentNode.removeChild(was.child);
            was.tr.classList.remove('imp-has-child');
            if (was.opener) {
                was.opener.setAttribute('aria-expanded', 'false');
                if (refocus && doc.body.contains(was.opener)) was.opener.focus();
            }
        }

        function open(tr, opener, tplId, onClose) {
            close(false);
            var tpl = doc.getElementById(tplId);
            if (!tpl || !tpl.content) return null;
            var holder = doc.createElement('div');
            holder.className = opts.cls;
            holder.appendChild(tpl.content.cloneNode(true));
            var row = null, child = null, dt = opts.dtFor(tr);
            if (dt) {
                row = dt.row(tr);
                row.child(holder, 'imp-child').show();
                child = tr.nextElementSibling;
            } else {
                child = doc.createElement('tr');
                child.className = 'imp-child';
                var td = doc.createElement('td');
                td.colSpan = tr.cells.length;
                td.appendChild(holder);
                child.appendChild(td);
                tr.parentNode.insertBefore(child, tr.nextSibling);
            }
            tr.classList.add('imp-has-child');
            if (opener) opener.setAttribute('aria-expanded', 'true');
            cur = { tr: tr, opener: opener, row: row, child: child, onClose: onClose };
            return holder.querySelector('form');
        }

        function isOpen(tr, opener) { return !!cur && (!tr || (cur.tr === tr && cur.opener === opener)); }

        return { open: open, close: close, isOpen: isOpen };
    }

    var api = { esc: esc, niceDate: niceDate, say: say, formError: formError, busy: busy, copyText: copyText, inlineRows: inlineRows };
    root.ImpUi = api;
    if (typeof module === 'object' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : globalThis);
