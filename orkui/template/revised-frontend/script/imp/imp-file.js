/*
 * ImpFile: loading, decoding and saving image files in the browser, shared by
 * Image Studio (imp-studio.js) and Print Studio (imp-print-studio.js,
 * imp-print-export.js).
 *
 *   loadImage(url) -> Promise<HTMLImageElement>
 *   decodeBounded(blob, w, h, edge) -> Promise<ImageBitmap|HTMLImageElement>
 *       The picture, no larger than edge (never over MASTER_EDGE, the
 *       default) on the long side. w, h: its full size. Rejects when it won't decode (out of memory, a bad body);
 *       the caller has the words for that.
 *   blobBytes(blob) -> Promise<Uint8Array>
 *   save(blob, name)   downloads it
 *   markLoader({fallback, onLoad, load?, now?}) -> {want(url, force), settled(), state()}
 *       Keeps one heraldry or logo picture loaded. want() loads url when it
 *       is new, or when its last load failed and force is set or RETRY_MS has
 *       passed. onLoad(img|null, state, url) runs for the newest url only;
 *       state is 'ok', 'fallback' (url failed, img is the fallback) or
 *       'missing' (nothing loaded). An empty url means no mark at all: img null,
 *       state 'ok'. settled() waits for the load under way,
 *       so an export never draws an older mark or none. No promise rejects.
 */
(function (root) {
    'use strict';

    // Safety cap on a decoded master's long edge. Stored masters are already
    // capped server-side (ImpMedia::MAX_EDGE), so this only guards against a
    // future change there; the largest post export is 2560 px.
    var MASTER_EDGE = 6000;

    function loadImage(url) {
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.decoding = 'async';
            img.onload = function () { resolve(img); };
            img.onerror = function () { reject(new Error('image')); };
            img.src = url;
        });
    }

    function decodeBounded(blob, w, h, edge) {
        if (!root.createImageBitmap) {
            var url = URL.createObjectURL(blob);
            return loadImage(url).then(function (img) { URL.revokeObjectURL(url); return img; }, function (e) {
                URL.revokeObjectURL(url);
                throw e;
            });
        }
        // Callers read the decoded width, so the paint scale always matches.
        var long = Math.max(w, h);
        var k = long > 0 ? Math.min(1, Math.min(edge || MASTER_EDGE, MASTER_EDGE) / long) : 1;
        var opts = k < 1 ? { resizeWidth: Math.max(1, Math.round(w * k)), resizeHeight: Math.max(1, Math.round(h * k)), resizeQuality: 'high' } : undefined;
        var p;
        try { p = opts ? root.createImageBitmap(blob, opts) : root.createImageBitmap(blob); } catch (e) { p = Promise.reject(e); }
        return p.catch(function (e) {
            // A browser without the resize options: try plain once more.
            if (opts) return root.createImageBitmap(blob);
            throw e;
        });
    }

    function blobBytes(b) {
        if (b.arrayBuffer) return b.arrayBuffer().then(function (buf) { return new Uint8Array(buf); });
        return new Promise(function (resolve, reject) {
            var fr = new FileReader();
            fr.onload = function () { resolve(new Uint8Array(fr.result)); };
            fr.onerror = reject;
            fr.readAsArrayBuffer(b);
        });
    }

    function save(blob, name) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
    }

    var RETRY_MS = 10000;
    function markLoader(o) {
        var load = o.load || loadImage, now = o.now || Date.now;
        var url = null, seq = 0, state = '', loading = false, triedAt = 0, ready = Promise.resolve();
        function want(next, force) {
            var retry = !loading && (state === 'fallback' || state === 'missing') && (force || now() - triedAt >= RETRY_MS);
            if (next === url && !retry) return ready;
            var mine = ++seq, got = 'ok';
            url = next;
            loading = true;
            triedAt = now();
            ready = (next ? load(next) : Promise.resolve(null)).catch(function () {
                got = 'fallback';
                if (!o.fallback || o.fallback === next) throw new Error('image');
                return load(o.fallback);
            }).catch(function () {
                got = 'missing';
                return null;
            }).then(function (img) {
                if (mine !== seq) return;   // a newer mark was asked for meanwhile
                loading = false;
                state = got;
                o.onLoad(img, got, next);
            });
            return ready;
        }
        function settled() {
            var p = ready;
            return p.then(function () { return p === ready ? undefined : settled(); });
        }
        return { want: want, settled: settled, state: function () { return state; } };
    }

    root.ImpFile = { markLoader: markLoader, loadImage: loadImage, decodeBounded: decodeBounded, blobBytes: blobBytes, save: save };
})(window);
