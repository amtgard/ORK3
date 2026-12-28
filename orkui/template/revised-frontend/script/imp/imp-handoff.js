/*
 * ImpHandoff: the studio-to-studio handoff (suite spec §7.5, print-design
 * §11.2). "Make a flyer from this" (Image Studio to Print Studio) and "Make
 * the matching post" (Print Studio to Image Studio) carry one object in
 * sessionStorage['imp.handoff.v1']:
 *
 *   {v: 1, from: 'studio'|'print', at, scope, photoId, focus, title, eventId,
 *    date, place, font, fill, look}
 *
 * The writer stores it just before navigating; the reader takes it (the key
 * is always removed, used or not) and ignores it when it is over ten minutes
 * old, from the wrong studio, an unknown version, or for another scope or
 * photo. Without a usable handoff the target studio still opens on the same
 * photo and event from its URL.
 *
 * Pure: no DOM, no globals beyond window.ImpHandoff. Storage is passed in
 * (sessionStorage in the browser, a fake in tests); a storage that throws
 * (private mode, quota) reads as "no handoff".
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (!root.ImpHandoff) root.ImpHandoff = api;
})(this, function () {
    'use strict';

    var KEY = 'imp.handoff.v1';
    var MAX_AGE_MS = 600000;   // ten minutes

    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }

    /** The stored string: obj plus v: 1 and at: now (the caller's v and at never win). */
    function pack(obj, now) {
        var out = {};
        if (isObj(obj)) Object.keys(obj).forEach(function (k) { out[k] = obj[k]; });
        out.v = 1;
        out.at = Number(now);
        return JSON.stringify(out);
    }

    /**
     * The handoff, or null. opts: {now, scope, photoId, want} where want is
     * the studio that wrote it ('studio' when Print Studio reads, 'print'
     * when Image Studio reads).
     */
    function accept(raw, opts) {
        if (typeof raw !== 'string' || raw === '') return null;
        var o;
        try { o = JSON.parse(raw); } catch (e) { return null; }
        if (!isObj(o) || o.v !== 1) return null;
        opts = isObj(opts) ? opts : {};
        if (o.from !== opts.want) return null;
        var at = Number(o.at), now = Number(opts.now);
        if (!isFinite(at) || !isFinite(now)) return null;
        var age = now - at;
        if (age < 0 || age > MAX_AGE_MS) return null;
        if (String(o.scope == null ? '' : o.scope) !== String(opts.scope == null ? '' : opts.scope)) return null;
        if (Number(o.photoId) !== Number(opts.photoId)) return null;
        return o;
    }

    /** Stores obj (packed at now). true when it was stored. */
    function write(storage, obj, now) {
        if (!storage) return false;
        try {
            storage.setItem(KEY, pack(obj, now));
            return true;
        } catch (e) {
            return false;
        }
    }

    /** Reads the key, always removes it, then returns accept(raw, opts). */
    function take(storage, opts) {
        if (!storage) return null;
        var raw = null;
        try { raw = storage.getItem(KEY); } catch (e) { raw = null; }
        try { storage.removeItem(KEY); } catch (e) { /* nothing more to do */ }
        return accept(raw, opts);
    }

    return { KEY: KEY, MAX_AGE_MS: MAX_AGE_MS, pack: pack, accept: accept, write: write, take: take };
});
