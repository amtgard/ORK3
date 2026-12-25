/*
 * ImpPlanLink: the one attach-to-plan interface (suite spec §7.4, Ruling R18).
 *
 * Image Studio, Print Studio and the Press Kit editor load this when they are
 * opened for a plan item. The page's controller puts
 * Model_ImpPlan::item_handoff() into ImpConfig.plan ({ItemId, Title, Kind,
 * Sizes, Format, EventId, EventDetailId, ReplaceAssetId, Remaining, BackUrl},
 * or null when the item is not attachable from here).
 *
 *   ImpPlanLink.ctx                 ImpConfig.plan or null
 *   ImpPlanLink.active()            -> bool
 *   ImpPlanLink.sizesNeeded()       -> ['ig_portrait', 'landscape'] (handoff order)
 *   ImpPlanLink.backUrl()           -> string ('' without a plan context)
 *   ImpPlanLink.backLink(readyOk)   -> BackUrl + '&kit=1' when the item is ready to post, else BackUrl
 *   ImpPlanLink.attach({blob, kind: 'image'|'pdf', origin: 'studio'|'print', sizeKey, altText,
 *                       photoIds, filename, designId, rev})
 *                                   -> Promise<{asset_id, count, caption_added, ready_ok}>
 *   ImpPlanLink.attachDesign({designId, rev, label, photoIds, formatKey}) -> Promise<{asset_id, ready_ok}>
 *   ImpPlanLink.attachKit({kitItemId, label})                            -> Promise<{kit}>
 *   ImpPlanLink.done(el, n, readyOk)  fills el with "Attached to {Title}" and "Back to the plan"
 *
 * Attaching is always an explicit call from an "Attach to plan" tap: this
 * module never listens for the shell's export event (Ruling R18). The server
 * decides what may be attached (credits, placeable photos, design rev); the
 * local refusals here only save a pointless request.
 *
 * The handoff's ReplaceAssetId (the studio was opened from "Replace") goes
 * with the first attach only; a failed first attach keeps it for the retry.
 *
 * UMD: in the browser window.ImpPlanLink reads window.ImpConfig and
 * window.ImpApi when used; under node the module exports the factory, which
 * takes {config, api}.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory;
    } else if (!root.ImpPlanLink) {
        root.ImpPlanLink = factory({
            get config() { return root.ImpConfig; },
            get api() { return root.ImpApi; }
        });
    }
})(typeof window !== 'undefined' ? window : this, function (deps) {
    'use strict';

    var PDF_MAX = 5242880;   // 5 MB, the plan attachment ceiling
    var E_PDF_SIZE = 'That PDF is over 5 MB. Attach the design instead.';
    var E_DESIGN = 'Save the design first.';
    var E_NO_PLAN = 'This page was not opened for a plan item.';
    var E_NO_FILE = 'There is nothing to attach yet.';
    var E_KIND = 'Only an image or a PDF can be attached.';
    var E_KIT = 'Save the Press Kit item first.';

    var RETURN_MS = 1200;    // long enough to read "Attached to …"
    var replaceSent = false;   // the replace id went out with an attach that is in flight or done

    function ctx() {
        var c = deps && deps.config;
        var p = c && c.plan;
        return p && typeof p === 'object' && Number(p.ItemId) > 0 ? p : null;
    }

    function api() { return deps && deps.api; }

    function posInt(v) {
        var n = Math.floor(Number(v));
        return isFinite(n) && n > 0 ? n : 0;
    }

    function ids(list) {
        var out = [];
        (Array.isArray(list) ? list : []).forEach(function (v) {
            var n = posInt(v);
            if (n > 0 && out.indexOf(n) === -1) out.push(n);
        });
        return out;
    }

    function refuse(message) { return Promise.reject(new Error(message)); }

    function active() { return ctx() !== null; }

    function sizesNeeded() {
        var c = ctx();
        if (!c || !Array.isArray(c.Sizes)) return [];
        var out = [];
        c.Sizes.forEach(function (s) {
            var key = String((s && typeof s === 'object' ? s.Key : s) || '');
            if (key !== '' && out.indexOf(key) === -1) out.push(key);
        });
        return out;
    }

    function backUrl() {
        var c = ctx();
        return c ? String(c.BackUrl || '') : '';
    }

    function backLink(readyOk) {
        var u = backUrl();
        if (u === '') return '';
        return readyOk === true ? u + '&kit=1' : u;
    }

    /** Multipart form fields: arrays as JSON, the rest as strings (ImpApi's encoding). */
    function formOf(fields, blob, filename) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (k) {
            var v = fields[k];
            if (v === null || v === undefined) return;
            fd.append(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
        });
        fd.append('file', blob, filename);
        return fd;
    }

    function attach(o) {
        o = o || {};
        var c = ctx();
        if (!c) return refuse(E_NO_PLAN);
        var kind = o.kind === 'pdf' ? 'pdf' : (o.kind === 'image' || o.kind === undefined ? 'image' : '');
        if (kind === '') return refuse(E_KIND);
        var blob = o.blob;
        if (!blob || typeof blob.size !== 'number' || blob.size <= 0) return refuse(E_NO_FILE);
        if (kind === 'pdf' && blob.size > PDF_MAX) return refuse(E_PDF_SIZE);
        var origin = o.origin === 'print' || o.origin === 'studio' ? o.origin : (kind === 'pdf' ? 'print' : 'studio');
        var designId = posInt(o.designId);
        var rev = posInt(o.rev);
        if (origin === 'print' && (designId === 0 || rev === 0)) return refuse(E_DESIGN);

        var sizeKey = String(o.sizeKey || '');
        var filename = String(o.filename || '');
        if (filename === '') {
            filename = kind === 'pdf' ? 'plan.pdf' : 'plan' + (sizeKey !== '' ? '-' + sizeKey : '') + '.jpg';
        }
        var useReplace = !replaceSent && posInt(c.ReplaceAssetId) > 0;
        var fields = {
            item_id: posInt(c.ItemId),
            kind: kind,
            origin: origin,
            size_key: sizeKey,
            alt_text: String(o.altText || ''),
            photo_ids: ids(o.photoIds),
            replace_asset_id: useReplace ? posInt(c.ReplaceAssetId) : 0
        };
        if (origin === 'print') {
            fields.design_id = designId;
            fields.design_rev = rev;
        }
        var fd;
        try {
            fd = formOf(fields, blob, filename);
        } catch (e) {
            return refuse(E_NO_FILE);
        }
        if (useReplace) replaceSent = true;
        var req;
        try {
            req = Promise.resolve(api().upload('ImpPlanAjax/attach', fd));
        } catch (e) {
            req = Promise.reject(e);
        }
        return req.catch(function (e) {
            if (useReplace) replaceSent = false;   // the retry still replaces
            throw e;
        });
    }

    function attachDesign(o) {
        o = o || {};
        var c = ctx();
        if (!c) return refuse(E_NO_PLAN);
        var designId = posInt(o.designId);
        var rev = posInt(o.rev);
        if (designId === 0 || rev === 0) return refuse(E_DESIGN);
        return api().post('ImpPlanAjax/attachdesign', {
            item_id: posInt(c.ItemId),
            design_id: designId,
            design_rev: rev,
            label: String(o.label || ''),
            photo_ids: ids(o.photoIds),
            format_key: String(o.formatKey || '')
        });
    }

    function attachKit(o) {
        o = o || {};
        var c = ctx();
        if (!c) return refuse(E_NO_PLAN);
        var kitItemId = posInt(o.kitItemId);
        if (kitItemId === 0) return refuse(E_KIT);
        return api().post('ImpPlanAjax/attachkit', {
            item_id: posInt(c.ItemId),
            kit_item_id: kitItemId,
            label: String(o.label || '')
        });
    }

    /** Fills el with the confirmation and the "Back to the plan" link; textContent only. */
    function done(el, n, readyOk) {
        if (!el) return;
        var c = ctx();
        var title = c ? String(c.Title || '') : '';
        var count = Math.floor(Number(n));
        var doc = el.ownerDocument || (typeof document !== 'undefined' ? document : null);
        el.textContent = '';
        var text = doc.createElement('span');
        text.className = 'imp-plan-done-text';
        text.textContent = (count > 1 ? 'Attached ' + count + ' files to ' : 'Attached to ') + title + '. ';
        el.appendChild(text);
        var href = backLink(readyOk === true);
        if (href !== '') {
            var a = doc.createElement('a');
            a.className = 'imp-plan-done-link';
            a.setAttribute('href', href);
            a.setAttribute('data-imp-guard', '');
            a.textContent = 'Back to the plan';
            el.appendChild(a);
        }
        el.hidden = false;
        // The post has everything it needs: go back to it without another tap.
        // Not when something here is unsaved, and the link stays for anyone faster.
        if (readyOk === true && href !== '' && typeof window !== 'undefined' && window.setTimeout) {
            text.textContent += 'Taking you back… ';
            window.setTimeout(function () {
                if (doc.body && doc.body.contains(a)) a.click();
            }, RETURN_MS);
        }
    }

    var link = {
        active: active,
        sizesNeeded: sizesNeeded,
        backUrl: backUrl,
        backLink: backLink,
        attach: attach,
        attachDesign: attachDesign,
        attachKit: attachKit,
        done: done
    };
    Object.defineProperty(link, 'ctx', { enumerable: true, get: ctx });
    return link;
});
