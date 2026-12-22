/*
 * BgmStore (window.BgmStore): the editor's document, undo history and save queue. No DOM.
 *
 * Rules (spec 10 and the phase 5 plan, Task 7):
 *  - one request in flight at a time; edits made while a save is out are sent right after it, with the
 *    revision (`rev`) that save returned;
 *  - a refused save (status 1 with errors) sets state 'error' with the server's first message, keeps the
 *    local document and does not retry by itself (the next edit tries again);
 *  - stale:true sets state 'stale' and stops all saving until the page is reloaded;
 *  - a network failure sets 'error' with "Could not save. Retry?" and retry() resends the latest document.
 * The clock is the global setTimeout, looked up at call time so tests can mock it.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.BgmStore = factory();
})(this, function () {
    'use strict';

    function create(opts) {
        var core = opts.core;
        var send = opts.send;
        var debounceMs = opts.debounceMs === undefined ? 800 : opts.debounceMs;
        var doc = opts.doc;
        var rev = opts.rev;            // the server's revision counter for this document (review I1)
        var history = core.createHistory();
        var timer = null;
        var inflight = null;           // the promise of the request in flight
        var state = 'saved';
        var message = '';
        var warnings = [];
        var savedJson = JSON.stringify(doc);   // what the server is known to hold
        var listeners = { change: [], status: [] };
        var stale = false;
        var readOnly = false;          // set by the editor once a save went stale: no more edits pile up on a version that cannot be saved

        function emit(name, arg) { listeners[name].forEach(function (fn) { fn(arg); }); }
        function setState(s, msg) {
            state = s;
            message = msg || '';
            emit('status', status());
        }
        function status() { return { state: state, message: message, warnings: warnings.slice(), rev: rev }; }

        function schedule() {
            if (stale) return;
            if (timer !== null) clearTimeout(timer);
            timer = setTimeout(function () { timer = null; save(); }, debounceMs);
        }

        function save() {
            if (stale || inflight) return inflight || Promise.resolve();
            var json = JSON.stringify(doc);
            if (json === savedJson && state !== 'error') { if (state !== 'saved') setState('saved'); return Promise.resolve(); }
            setState('saving');
            var sentRev = rev;
            var request;
            try {
                request = Promise.resolve(send(json, sentRev));
            } catch (e) {
                request = Promise.reject(e);
            }
            inflight = request.then(function (res) {
                inflight = null;
                res = res || {};
                if (res.stale) {
                    stale = true;
                    if (timer !== null) { clearTimeout(timer); timer = null; }
                    setState('stale', res.error || 'This field was changed elsewhere. Reload to see it.');
                    return;
                }
                if (res.status === 0) {
                    savedJson = json;
                    if (typeof res.rev === 'number') rev = res.rev;
                    warnings = res.warnings || [];
                    if (JSON.stringify(doc) !== json) { setState('dirty'); return save(); }   // edited while the request was out
                    setState('saved');
                    return;
                }
                var first = res.errors && res.errors.length ? String(Array.isArray(res.errors) ? res.errors[0] : Object.keys(res.errors)[0]) : '';
                setState('error', res.error ? (first ? res.error + ' (' + first + ')' : res.error) : 'Could not save.');
            }, function () {
                inflight = null;
                setState('error', 'Could not save. Retry?');
            });
            return inflight;
        }

        function changed() {
            emit('change', doc);
            if (stale) return;
            if (state !== 'saving') setState('dirty');
            schedule();
        }

        return {
            doc: function () { return doc; },
            rev: function () { return rev; },
            /** Refuse apply/undo/redo while true (a stale document keeps what it has; the editor offers a download). */
            setReadOnly: function (on) { readOnly = !!on; },
            isReadOnly: function () { return readOnly; },
            apply: function (next, label) {
                if (readOnly) return false;
                var before = JSON.stringify(doc), after = JSON.stringify(next);
                if (before === after) return false;
                history.push(before, after, label || '');
                doc = next;
                changed();
                return true;
            },
            undo: function () {
                if (readOnly) return false;
                var j = history.undo();
                if (j === null) return false;
                doc = JSON.parse(j);
                changed();
                return true;
            },
            redo: function () {
                if (readOnly) return false;
                var j = history.redo();
                if (j === null) return false;
                doc = JSON.parse(j);
                changed();
                return true;
            },
            canUndo: function () { return history.canUndo(); },
            canRedo: function () { return history.canRedo(); },
            undoLabel: function () { return history.undoLabel(); },
            redoLabel: function () { return history.redoLabel(); },
            status: status,
            hasUnsaved: function () { return state !== 'saved' && state !== 'stale' || (state === 'stale' && JSON.stringify(doc) !== savedJson); },
            /** Save now and settle: resolves once nothing is in flight and nothing is waiting. */
            flush: function () {
                if (timer !== null) { clearTimeout(timer); timer = null; }
                var loop = function () {
                    var p = inflight || save();
                    return Promise.resolve(p).then(function () {
                        if (!stale && state !== 'error' && JSON.stringify(doc) !== savedJson) return loop();
                    });
                };
                return loop();
            },
            retry: function () {
                if (stale) return Promise.resolve();
                if (timer !== null) { clearTimeout(timer); timer = null; }
                return save();
            },
            /** Replace the document without touching history or marking it dirty (after a server round trip). */
            adopt: function (next, newRev) {
                doc = next;
                savedJson = JSON.stringify(next);
                if (typeof newRev === 'number') rev = newRev;
                setState('saved');
                emit('change', doc);
            },
            on: function (event, fn) {
                listeners[event].push(fn);
                return function () { listeners[event] = listeners[event].filter(function (f) { return f !== fn; }); };
            }
        };
    }

    return { create: create };
});
