/*
 * BgmDialog (window.BgmDialog): themed modal dialogs for the map pages (never alert, confirm or prompt).
 * modal({title, body (a node), buttons, cancelValue}) returns a Promise of the clicked button's value (Escape and
 * a click on a Cancel button resolve cancelValue). A button's validate() may return a message to keep the dialog
 * open. Focus is trapped inside the dialog and restored to the opener on close. Text only ever goes through
 * textContent or value.
 */
(function (root, factory) {
    root.BgmDialog = factory();
})(this, function () {
    'use strict';

    function el(tag, attrs, kids) {
        var e = document.createElement(tag);
        if (attrs) Object.keys(attrs).forEach(function (k) {
            var v = attrs[k];
            if (v === null || v === undefined || v === false) return;
            if (k === 'text') e.textContent = v;
            else if (k === 'class') e.className = v;
            else if (k === 'value') e.value = v;
            else if (k.slice(0, 2) === 'on' && typeof v === 'function') e.addEventListener(k.slice(2), v);
            else e.setAttribute(k, v === true ? '' : String(v));
        });
        (kids || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return e;
    }

    function modal(opts) {
        return new Promise(function (resolve) {
            var prev = document.activeElement;
            var overlay = el('div', { 'class': 'bgm-modal-overlay' });
            var box = el('div', { 'class': 'bgm-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': opts.title });
            var title = el('h2', { 'class': 'bgm-modal-title', text: opts.title });
            var body = el('div', { 'class': 'bgm-modal-body' }, opts.body ? [opts.body] : []);
            var err = el('p', { 'class': 'bgm-modal-error', role: 'alert' });
            var buttons = el('div', { 'class': 'bgm-modal-buttons' });
            function close(v) {
                document.removeEventListener('keydown', onKey, true);
                if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
                if (prev && prev.focus) prev.focus();
                resolve(v);
            }
            function onKey(e) {
                if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); close(opts.cancelValue === undefined ? null : opts.cancelValue); return; }
                if (e.key === 'Tab') {
                    var f = box.querySelectorAll('button, input, select, textarea, [tabindex]:not([tabindex="-1"])');
                    if (!f.length) return;
                    var first = f[0], last = f[f.length - 1];
                    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
                }
            }
            (opts.buttons || [{ label: 'OK', value: true, primary: true }]).forEach(function (b) {
                var btn = el('button', { type: 'button', 'class': 'bgl-btn' + (b.primary ? ' bgl-btn-primary' : '') + (b.danger ? ' bgl-btn-danger' : ''), text: b.label });
                btn.addEventListener('click', function () {
                    if (b.validate) {
                        var msg = b.validate();
                        if (msg) { err.textContent = msg; return; }
                    }
                    close(typeof b.value === 'function' ? b.value() : b.value);
                });
                buttons.appendChild(btn);
            });
            box.appendChild(title); box.appendChild(body); box.appendChild(err); box.appendChild(buttons);
            overlay.appendChild(box);
            document.body.appendChild(overlay);
            document.addEventListener('keydown', onKey, true);
            var focusEl = box.querySelector('input, select, textarea') || buttons.querySelector('button');
            if (focusEl) focusEl.focus();
        });
    }

    /** A yes or no question. Uses the site's orkConfirm when the page has it. Resolves true or false. */
    function confirm(o) {
        if (typeof window.orkConfirm === 'function') return window.orkConfirm(o);
        return modal({ title: o.title, body: el('p', { text: o.body || '' }), cancelValue: false,
            buttons: [{ label: 'Cancel', value: false }, { label: o.confirmLabel || 'OK', value: true, primary: !o.danger, danger: !!o.danger }] });
    }

    /** One line of text. Resolves the string, or null when cancelled. o: {title, label, value, max, multiline, required} */
    function askText(o) {
        var input = o.multiline
            ? el('textarea', { 'class': 'bgm-input', maxlength: o.max || 300, rows: 4, 'aria-label': o.label, text: o.value || '' })
            : el('input', { type: 'text', 'class': 'bgm-input', maxlength: o.max || 80, value: o.value || '', 'aria-label': o.label });
        var body = el('label', { 'class': 'bgm-field' }, [el('span', { text: o.label }), input]);
        if (!o.multiline) input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); var ok = body.parentNode.parentNode.querySelector('.bgl-btn-primary'); if (ok) ok.click(); }
        });
        return modal({ title: o.title, body: body, cancelValue: null, buttons: [{ label: 'Cancel', value: null }, {
            label: o.okLabel || 'OK', primary: true, danger: !!o.danger, value: function () { return input.value; },
            validate: o.required ? function () { return input.value.trim() ? '' : (o.requiredMessage || 'This is required.'); } : null
        }] });
    }

    return { modal: modal, confirm: confirm, askText: askText, el: el };
});
