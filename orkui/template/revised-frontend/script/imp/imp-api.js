/*
 * ImpApi: the one way IMP pages talk to their Ajax controllers.
 *
 *   ImpApi.configure({uir, csrf})
 *   ImpApi.post(action, fields)          -> Promise<json>   (x-www-form-urlencoded)
 *   ImpApi.upload(action, formData, fn)  -> Promise<json>   (multipart, fn(fraction) progress)
 *   ImpApi.get(action, query)            -> Promise<json>   (GET, no token: tagsuggest)
 *   ImpApi.routeFor(action)              -> string          (the URL an action posts to)
 *
 * A bare action ('search') targets Controller_ImpAjax: uir + 'ImpAjax/search'.
 * An action containing '/' is a full route ('ImpPlanAjax/itemsave'), so every
 * sub-module's Ajax controller shares this one client.
 *
 * Every POST carries the X-CSRF-Token header. A promise resolves only on
 * {status:0}; anything else rejects with an Error whose message is ready to
 * show. A stale session answers with a 302 to the Login page (HTML), so any
 * reply that is not JSON reads as "signed out".
 *
 * Field values: arrays and plain objects are sent as JSON strings, booleans
 * as '1'/'0', null/undefined are left out.
 */
(function (root) {
    'use strict';

    var SIGNED_OUT = "You've been signed out — reload the page to sign in again.";
    var OFFLINE = "Couldn't reach the ORK. Check your connection and try again.";
    var FAILED = 'Something went wrong. Please try again.';

    var cfg = { uir: '', csrf: '' };

    function configure(c) {
        cfg.uir = String((c && c.uir) || '');
        cfg.csrf = String((c && c.csrf) || '');
    }

    /** 'search' -> uir + 'ImpAjax/search'; 'ImpPlanAjax/itemsave' -> uir + 'ImpPlanAjax/itemsave'. */
    function routeFor(action) {
        var a = String(action == null ? '' : action);
        return cfg.uir + (a.indexOf('/') !== -1 ? a : 'ImpAjax/' + a);
    }

    function error(message, extra) {
        var e = new Error(message);
        if (extra) {
            for (var k in extra) {
                if (Object.prototype.hasOwnProperty.call(extra, k)) e[k] = extra[k];
            }
        }
        return e;
    }

    function encode(v) {
        if (v === true) return '1';
        if (v === false) return '0';
        if (typeof v === 'object') return JSON.stringify(v);
        return String(v);
    }

    function appendAll(target, fields) {
        if (!fields) return target;
        Object.keys(fields).forEach(function (k) {
            var v = fields[k];
            if (v === null || v === undefined) return;
            target.append(k, encode(v));
        });
        return target;
    }

    /** A parsed reply -> the payload, or a thrown, displayable Error. */
    function settle(data) {
        if (!data || typeof data !== 'object' || typeof data.status !== 'number') {
            throw error(SIGNED_OUT, { signedOut: true });
        }
        if (data.status === 0) return data;
        if (data.status === 5) throw error(SIGNED_OUT, { signedOut: true, status: 5 });
        throw error(data.error || FAILED, { status: data.status, csrf: !!data.csrf, data: data });
    }

    function isJson(contentType) {
        return String(contentType || '').toLowerCase().indexOf('application/json') !== -1;
    }

    function fromResponse(res) {
        if (!isJson(res.headers.get('Content-Type'))) {
            throw error(SIGNED_OUT, { signedOut: true });
        }
        return res.json().then(settle, function () {
            throw error(SIGNED_OUT, { signedOut: true });
        });
    }

    function offline(e) {
        // A settle() error has already been made displayable: pass it on.
        if (e && (e.status !== undefined || e.signedOut)) throw e;
        throw error(OFFLINE, { offline: true });
    }

    function post(action, fields) {
        var body = appendAll(new URLSearchParams(), fields);
        return fetch(routeFor(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': cfg.csrf,
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        }).then(fromResponse, offline);
    }

    function get(action, query) {
        var qs = '';
        if (query) {
            Object.keys(query).forEach(function (k) {
                if (query[k] === null || query[k] === undefined) return;
                qs += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(String(query[k]));
            });
        }
        // UIR ends in "index.php?Route=", so extra parameters join with "&", never "?".
        return fetch(routeFor(action) + qs, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(fromResponse, offline);
    }

    /** Multipart POST through XHR, for upload progress. */
    function upload(action, formData, onProgress) {
        return new Promise(function (resolve, reject) {
            var xhr = new XMLHttpRequest();
            xhr.open('POST', routeFor(action));
            xhr.setRequestHeader('X-CSRF-Token', cfg.csrf);
            xhr.setRequestHeader('Accept', 'application/json');
            if (onProgress && xhr.upload) {
                xhr.upload.addEventListener('progress', function (e) {
                    if (e.lengthComputable && e.total > 0) onProgress(e.loaded / e.total);
                });
            }
            xhr.onload = function () {
                if (!isJson(xhr.getResponseHeader('Content-Type'))) {
                    reject(error(SIGNED_OUT, { signedOut: true }));
                    return;
                }
                var data;
                try { data = JSON.parse(xhr.responseText); } catch (e) {
                    reject(error(SIGNED_OUT, { signedOut: true }));
                    return;
                }
                try { resolve(settle(data)); } catch (e) { reject(e); }
            };
            xhr.onerror = function () { reject(error(OFFLINE, { offline: true })); };
            xhr.send(formData);
        });
    }

    var api = {
        configure: configure,
        routeFor: routeFor,
        post: post,
        get: get,
        upload: upload,
        appendAll: appendAll,
        SIGNED_OUT: SIGNED_OUT
    };
    root.ImpApi = api;
    if (typeof module === 'object' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : this);
