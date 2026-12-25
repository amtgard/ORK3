/*
 * ImpShellCore: pure helpers for the IMP suite shell (imp-shell.js).
 *
 * URL building, the unsaved-work registry and leave-bar copy, the click and
 * link tests behind the leave guard, a small event bus, the screen-reader
 * waiting suffix and PHP-key-to-camelCase conversion. No DOM, no network:
 * callers pass plain objects (an event's button/modifier fields, a link's
 * href/target/download/current).
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.ImpShellCore = factory();
})(this, function () {
    'use strict';

    // Appends &name=value pairs to base. Never adds '?': ORK routes are
    // index.php?Route=..., so the query string already exists. Skips
    // null, undefined and ''; keeps 0 and false.
    function buildUrl(base, query) {
        var url = String(base == null ? '' : base);
        if (!query || typeof query !== 'object') return url;
        Object.keys(query).forEach(function (name) {
            var v = query[name];
            if (v === null || v === undefined || v === '') return;
            url += '&' + encodeURIComponent(name) + '=' + encodeURIComponent(String(v));
        });
        return url;
    }

    // Registry of unsaved-work probes. Dirty when any probe returns truthy;
    // thing() is the label of the first dirty probe ('' when clean). A probe
    // that throws counts as clean, so a broken page never traps the user.
    function createDirty() {
        var probes = [];

        function probe(p) {
            try {
                return !!p.fn();
            } catch (e) {
                return false;
            }
        }

        function thing() {
            for (var i = 0; i < probes.length; i++) {
                if (probe(probes[i])) return probes[i].thing;
            }
            return '';
        }

        return {
            register: function (label, fn) {
                if (typeof fn !== 'function') return function () {};
                var entry = { thing: String(label), fn: fn };
                probes.push(entry);
                return function () {
                    var at = probes.indexOf(entry);
                    if (at >= 0) probes.splice(at, 1);
                };
            },
            isDirty: function () {
                return thing() !== '';
            },
            thing: thing
        };
    }

    // The leave bar's exact copy.
    function leaveText(moduleLabel, thing) {
        return 'Leave ' + moduleLabel + '? Your unsaved ' + thing + ' will be lost.';
    }

    // A primary-button click with no modifier key (modifier clicks open a
    // new tab or window, which loses nothing, so they are not guarded).
    function isPlainClick(e) {
        if (!e) return false;
        if ((e.button || 0) !== 0) return false;
        return !(e.metaKey || e.ctrlKey || e.shiftKey || e.altKey);
    }

    // Targets that keep the navigation in the current browsing context.
    var SAME_CONTEXT = { '': 1, _self: 1, _top: 1, _parent: 1 };

    // Whether following link = {href, target, download, current} would leave
    // this page. Not guarded: an empty href, '#...', 'javascript:', any target
    // that opens another window (_blank or a named one), a download link
    // (download true or any string, including the empty attribute value)
    // and the current page.
    function shouldGuard(link) {
        if (!link) return false;
        var href = String(link.href == null ? '' : link.href).trim();
        if (href === '' || href.charAt(0) === '#') return false;
        if (/^javascript:/i.test(href)) return false;
        var target = String(link.target == null ? '' : link.target).toLowerCase();
        if (!SAME_CONTEXT[target]) return false;
        if (link.download === true || typeof link.download === 'string') return false;
        if (link.current) return false;
        return true;
    }

    // A tiny event bus. Listeners run in registration order; one that throws
    // is reported to onError (default console.error) and does not stop the
    // rest. emit iterates a snapshot, so off() inside a listener is safe.
    function createBus(onError) {
        var map = {};
        var report = typeof onError === 'function' ? onError : function (err) {
            if (typeof console !== 'undefined' && console.error) console.error(err);
        };
        return {
            on: function (name, fn) {
                if (typeof fn !== 'function') return;
                (map[name] = map[name] || []).push(fn);
            },
            off: function (name, fn) {
                var list = map[name];
                if (!list) return;
                map[name] = list.filter(function (f) { return f !== fn; });
            },
            emit: function (name, detail) {
                var list = (map[name] || []).slice();
                for (var i = 0; i < list.length; i++) {
                    try {
                        list[i](detail);
                    } catch (err) {
                        report(err);
                    }
                }
            }
        };
    }

    // Screen-reader suffix for a waiting count, e.g. "Team, 3 waiting".
    function waitingText(n) {
        return ', ' + n + ' waiting';
    }

    // Shallow copy with the first letter of each key lowercased
    // (BackRoute -> backRoute). Values are not converted.
    function toCamel(obj) {
        var out = {};
        if (!obj || typeof obj !== 'object') return out;
        Object.keys(obj).forEach(function (k) {
            out[k.charAt(0).toLowerCase() + k.slice(1)] = obj[k];
        });
        return out;
    }

    return {
        buildUrl: buildUrl,
        createDirty: createDirty,
        leaveText: leaveText,
        isPlainClick: isPlainClick,
        shouldGuard: shouldGuard,
        createBus: createBus,
        waitingText: waitingText,
        toCamel: toCamel
    };
});
