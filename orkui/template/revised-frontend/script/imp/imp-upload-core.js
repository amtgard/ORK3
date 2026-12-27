/*
 * ImpUploadCore: the upload page's DOM-free logic (imp-upload.js): photo
 * titles for a batch, and the queue that sends a few at a time. Also loaded
 * by the JS tests under Node.
 */
(function (root) {
    'use strict';

    var TITLE_MAX = 120;   // ImpPhoto::TITLE_MAX

    /** 'Rift War' + 7 -> 'Rift War 7', cutting the words, never the number, to fit. */
    function numbered(base, n) {
        var tail = ' ' + n;
        return String(base).trim().slice(0, TITLE_MAX - tail.length).trim() + tail;
    }

    /**
     * The title each photo uploads with.
     *   own    each photo's own title ('' = none), in order
     *   base   the shared title ('' = none)
     *   album  the album's name ('' = none); next = the number its next photo takes
     * A photo's own title wins; else the shared title, else the album's name,
     * numbered when there is more than one photo or the album names it.
     * '' where nothing names the photo.
     */
    function titles(own, base, album, next) {
        base = String(base || '').trim();
        album = String(album || '').trim();
        var many = own.length > 1;
        return own.map(function (t, i) {
            t = String(t || '').trim();
            if (t) return t.slice(0, TITLE_MAX);
            if (base) return many ? numbered(base, (base === album ? next : 1) + i) : base.slice(0, TITLE_MAX);
            return album ? numbered(album, next + i) : '';
        });
    }

    /**
     * Run work(item) for every item, `limit` at a time and in order. work
     * returns a promise; a rejection never stops the others. Once stop() says
     * true, nothing new starts. Resolves when everything started has settled.
     */
    function runQueue(items, limit, work, stop) {
        var at = 0;
        function next() {
            if (at >= items.length || (stop && stop())) return Promise.resolve();
            var item = items[at++];
            return Promise.resolve().then(function () { return work(item); }).then(next, next);
        }
        var lanes = [];
        for (var i = 0; i < Math.min(limit, items.length); i++) lanes.push(next());
        return Promise.all(lanes).then(function () {});
    }

    var api = { titles: titles, numbered: numbered, runQueue: runQueue, TITLE_MAX: TITLE_MAX };
    root.ImpUploadCore = api;
    if (typeof module === 'object' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : this);
