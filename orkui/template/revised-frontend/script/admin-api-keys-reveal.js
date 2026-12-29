/*
 * ApiKeyReveal: the once-only key reveal for the API key admin page (F-23).
 *
 * A freshly issued or rotated secret key is shown exactly once. This module holds it in a
 * closure variable and one text node, and nowhere else: never in a property of the returned
 * object, never in localStorage, sessionStorage, a cookie, an attribute, the console or a URL.
 * The dialog cannot be closed until the admin ticks "I have stored this key"; closing blanks
 * the text node and drops the closure variable, so the key is then in no DOM node and no
 * variable this module can reach. (The copy callback receives the key to put it on the
 * clipboard; what the clipboard keeps is outside the page.)
 *
 * The factory takes the elements and callbacks as arguments, so node tests drive it with
 * plain objects (no DOM): els.key (textContent), els.stored (checked), els.close (disabled),
 * els.copy (disabled), els.dialog (hidden); host.copy(text) -> Promise|void; host.onClosed().
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.ApiKeyReveal = api;
})(this, function () {
    'use strict';

    function create(els, host) {
        host = host || {};
        var secret = null; // the only copy of the key this module keeps

        function sync() {
            var open = secret !== null;
            els.copy.disabled = !open;
            els.close.disabled = !(open && els.stored.checked === true);
        }

        function open(key) {
            secret = String(key);
            els.key.textContent = secret;
            els.stored.checked = false;
            els.dialog.hidden = false;
            sync();
        }

        function copy() {
            if (secret === null) return Promise.resolve(false);
            var r;
            try { r = host.copy ? host.copy(secret) : false; } catch (e) { return Promise.resolve(false); }
            return Promise.resolve(r).then(function (v) { return v !== false; }, function () { return false; });
        }

        // Called when the checkbox changes.
        function storedChanged() { sync(); }

        // Closes only after the confirmation; returns whether it closed.
        function close() {
            if (secret === null || els.stored.checked !== true) return false;
            secret = null;
            els.key.textContent = '';
            els.stored.checked = false;
            els.dialog.hidden = true;
            sync();
            if (host.onClosed) host.onClosed();
            return true;
        }

        function isOpen() { return secret !== null; }

        return { open: open, copy: copy, storedChanged: storedChanged, close: close, isOpen: isOpen };
    }

    return { create: create };
});
