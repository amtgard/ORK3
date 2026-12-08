/*
 * The Planner item page (ImpPlan_item.tpl): the item card edited in place and
 * the post-now kit (spec §5.7 PL-M2, PL-M6–PL-M8, PL-M10, PL-M11, §7.4 item 7;
 * planner-design §8.3).
 *
 * Two parts in one file:
 *
 * 1. ImpPlanItemCore (pure; module.exports under node, for
 *    tests/js/imp-plan-item.test.js):
 *      kitRows(item, channels) -> [{channelId, name, platform, defaultSize, caption, openUrl, state}]
 *          one row per channel of the item (one row in all when it has none).
 *          A channel's own caption wins over the shared one when it is not
 *          blank. `item` is either {caption, overrides: {id: text}, channels:
 *          [{id, state}]} or an Item as ImpPlanItem::get shapes it; names and
 *          links come from the item's channel rows, else from `channels`.
 *      kitImage(assets, defaultSize) -> the usable image of that size, else the first usable image, else null
 *      usableImages(assets) -> count of images neither blocked nor gone
 *      canPostNow(item) -> a social item with a usable image or "Image ready elsewhere", any status
 *      kitFirst(item, openKit) -> a social item that is Ready or Scheduled, or &kit=1
 *      replaceUrl(studioUrl, assetId) -> the studio link with &replace={id} ('' without a link)
 *      fileUrl(uir, assetId, 'thumb'|'full', dl) -> 'ImpPlan/file/{id}.{variant}[&dl=1]'
 *      fileName(title, sizeKey, mime) -> 'spring-war-ig_portrait.jpg'
 *      shareState(row, nav) -> 'preparing' | 'share' | 'download'
 *      kitShare(row, nav) -> nav.share({files: [row.file]}), called at once (no await, no fetch)
 *      dirty(saved, current) -> bool (deep compare; object key order ignored)
 *      counterText(text, platformKey) -> 'Instagram 143 / 2,200 · first 125 show'
 *      counterPlatforms(channelIds, channels) -> the distinct platforms, in the order given
 *
 * 2. The page (browser only, when ImpConfig.planner.page === 'item'): the
 *    card's fields (Flatpickr altInput dates, the Any time toggle, the zone
 *    note), caption counters and warnings (ImpPlanCore), the Insert menu,
 *    Brand's caption helper when ImpBrandUi is loaded, channel chips, the
 *    assignee picker (a .kn-ac-results list over the scope's people), the
 *    status control, Save (also Ctrl/Cmd+S) with the conflict bar, Edit
 *    anyway, Remove image, Copy download link, the Press Kit picker, Delete
 *    behind an in-page confirm row, and the post-now kit.
 *
 *    Share image works from the first tap on an iPhone (Global Constraints,
 *    "Sharing a file on a phone"): when the kit renders, each row's image is
 *    prefetched as a File and kept on the row. While that is pending the
 *    button reads "Preparing…" and is disabled. The click calls
 *    navigator.share({files}) synchronously; a failed prefetch or a browser
 *    that can't share files turns the button into Download (&dl=1).
 *
 *    window.ImpPlanDirty() -> '' or 'plan item'; the same probe is registered
 *    with ImpShell.registerDirty('plan item', fn). No native dialogs.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(require('./imp-plan-core.js'));
    } else {
        root.ImpPlanItemCore = factory(root.ImpPlanCore);
    }
})(this, function (PlanCore) {
    'use strict';

    var hasOwn = Object.prototype.hasOwnProperty;
    var EXT = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/gif': 'gif', 'application/pdf': 'pdf' };

    function str(v) { return v == null ? '' : String(v); }
    function num(v) { var n = Number(v); return isFinite(n) ? n : 0; }
    function truthy(v) { return v === true || v === 1 || v === '1'; }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }

    function channelIndex(channels) {
        var out = {};
        (channels || []).forEach(function (c) {
            if (!c) return;
            var id = num(c.ChannelId != null ? c.ChannelId : c.id);
            if (id > 0) out[id] = c;
        });
        return out;
    }

    /** One row per channel of the item, in the item's order; one row when it has none. */
    function kitRows(item, channels) {
        var it = item || {};
        var byId = channelIndex(channels);
        var shaped = hasOwn.call(it, 'Caption') || hasOwn.call(it, 'Channels');
        var caption = str(shaped ? it.Caption : it.caption);
        var list = shaped ? (it.Channels || []) : (it.channels || []);
        var overrides = shaped ? null : (it.overrides || {});
        if (!list.length) {
            return [{
                channelId: 0, name: '', platform: '', defaultSize: '', caption: caption, openUrl: '',
                state: str(shaped ? it.Status : it.status) === 'posted' ? 'posted' : 'pending'
            }];
        }
        return list.map(function (c) {
            var id = num(shaped ? c.ChannelId : c.id);
            var known = byId[id] || {};
            var own = shaped ? str(c.CaptionOverride) : str(overrides[id]);
            var pick = function (key) { return str(c[key] != null && c[key] !== '' ? c[key] : known[key]); };
            return {
                channelId: id,
                name: pick('Name'),
                platform: pick('Platform'),
                defaultSize: pick('DefaultSize'),
                caption: own.trim() !== '' ? own : caption,
                openUrl: shaped ? str(c.OpenUrl != null ? c.OpenUrl : known.OpenUrl) : str(known.OpenUrl),
                state: str(shaped ? c.State : c.state) || 'pending'
            };
        });
    }

    function usable(a) { return !!a && a.Kind === 'image' && !truthy(a.Blocked) && !truthy(a.Gone); }

    function usableImages(assets) { return (assets || []).filter(usable).length; }

    /** The image a channel's row offers: its default size, else the first usable image. */
    function kitImage(assets, defaultSize) {
        var list = (assets || []).filter(usable);
        if (!list.length) return null;
        var size = str(defaultSize);
        if (size) {
            for (var i = 0; i < list.length; i++) if (str(list[i].SizeKey) === size) return list[i];
        }
        return list[0];
    }

    function canPostNow(item) {
        if (!isObj(item) || item.Type !== 'social') return false;
        return usableImages(item.Assets) > 0 || truthy(item.ImageElsewhere);
    }

    function kitFirst(item, openKit) {
        if (!isObj(item) || item.Type !== 'social') return false;
        return item.Status === 'ready' || item.Status === 'scheduled' || !!openKit;
    }

    /** The studio link with the asset to replace; UIR ends in "?Route=", so it joins with "&". */
    function replaceUrl(studioUrl, assetId) {
        var base = str(studioUrl);
        if (!base) return '';
        base = base.replace(/&replace=[^&]*/g, '');
        var id = Math.trunc(num(assetId));
        return id > 0 ? base + '&replace=' + id : base;
    }

    function fileUrl(uir, assetId, variant, dl) {
        var id = Math.trunc(num(assetId));
        if (id <= 0) return '';
        return str(uir) + 'ImpPlan/file/' + id + '.' + (variant === 'thumb' ? 'thumb' : 'full') + (dl ? '&dl=1' : '');
    }

    function fileName(title, sizeKey, mime) {
        var slug = str(title).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 48).replace(/-+$/, '');
        var size = str(sizeKey).replace(/[^a-z0-9_]/gi, '');
        var base = [slug, size].filter(Boolean).join('-') || 'post';
        return base + '.' + (EXT[str(mime).toLowerCase()] || 'jpg');
    }

    /** What the row's Share image button is: still fetching, a share, or a download. */
    function shareState(row, nav) {
        if (row && row.pending) return 'preparing';
        if (!row || row.failed || !row.file || !nav || typeof nav.share !== 'function' || typeof nav.canShare !== 'function') return 'download';
        try {
            return nav.canShare({ files: [row.file] }) ? 'share' : 'download';
        } catch (e) {
            return 'download';
        }
    }

    // The tap's user activation is spent by any await, fetch or render before
    // the call (WebKit): share the File the row already holds, at once.
    function kitShare(row, nav) {
        return nav.share({ files: [row.file] });
    }

    function canon(v) {
        if (Array.isArray(v)) return v.map(canon);
        if (isObj(v)) {
            var out = {};
            Object.keys(v).sort().forEach(function (k) { out[k] = canon(v[k]); });
            return out;
        }
        return v === undefined ? null : v;
    }

    function dirty(saved, current) {
        return JSON.stringify(canon(saved)) !== JSON.stringify(canon(current));
    }

    function thousands(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }

    function counterText(text, platformKey) {
        var p = PlanCore && PlanCore.PLATFORMS && hasOwn.call(PlanCore.PLATFORMS, platformKey) ? PlanCore.PLATFORMS[platformKey] : null;
        if (!p) return '';
        var c = PlanCore.captionCount(text, platformKey);
        var out = p.label + ' ' + thousands(c.count);
        if (c.limit > 0) out += ' / ' + thousands(c.limit);
        if (c.foldAt > 0) out += ' · first ' + c.foldAt + ' show';
        return out;
    }

    function counterPlatforms(channelIds, channels) {
        var byId = channelIndex(channels), out = [];
        (channelIds || []).forEach(function (id) {
            var c = byId[num(id)];
            var p = c ? str(c.Platform) : '';
            if (p && out.indexOf(p) < 0) out.push(p);
        });
        return out;
    }

    return {
        kitRows: kitRows,
        kitImage: kitImage,
        usableImages: usableImages,
        canPostNow: canPostNow,
        kitFirst: kitFirst,
        replaceUrl: replaceUrl,
        fileUrl: fileUrl,
        fileName: fileName,
        shareState: shareState,
        kitShare: kitShare,
        dirty: dirty,
        counterText: counterText,
        counterPlatforms: counterPlatforms
    };
});

// ===========================================================================
// The page
// ===========================================================================
(function (root) {
    'use strict';

    if (typeof document === 'undefined') return;
    var C = root.ImpConfig || {};
    var P = C.planner;
    if (!P || P.page !== 'item') return;

    var doc = document;
    var Core = root.ImpPlanItemCore;
    var Plan = root.ImpPlanCore;
    var Api = root.ImpApi;
    var Shell = root.ImpShell || null;
    var FLASH = 'impl.item.flash';

    var rootEl = doc.getElementById('imp-plan-item');
    if (!rootEl || !Core || !Plan || !Api) return;

    var item = P.item || null;
    var itemId = item ? Number(item.ItemId) || 0 : 0;
    var isNew = itemId === 0;
    var canEdit = P.access === 'edit';
    var unlocked = false;
    var viewerTz = '';
    try { viewerTz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { viewerTz = ''; }

    if (Shell && typeof Shell.config === 'function') Api.configure(Shell.config());
    else Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });

    function $(id) { return doc.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || doc).querySelectorAll(sel)); }
    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }
    function icon(cls) { var i = el('i', cls); i.setAttribute('aria-hidden', 'true'); return i; }
    function btn(cls, iconCls, text) {
        var b = el('button', cls);
        b.type = 'button';
        if (iconCls) b.appendChild(icon(iconCls));
        b.appendChild(el('span', '', text));
        return b;
    }
    function setLabel(b, iconCls, text) {
        b.textContent = '';
        if (iconCls) b.appendChild(icon(iconCls));
        b.appendChild(el('span', '', text));
    }
    function busy(b, on) {
        if (!b) return;
        b.disabled = !!on;
        if (on) b.setAttribute('aria-busy', 'true');
        else b.removeAttribute('aria-busy');
    }
    function errText(e) { return (e && e.message) || 'Something went wrong. Please try again.'; }
    function planUrl() {
        var u = Shell && typeof Shell.url === 'function' ? Shell.url('planner', item ? { date: item.Date } : null) : '';
        return u || (String(C.uir || '') + 'ImpPlan/index/' + String(C.scope || ''));
    }
    function itemUrl(id, kit) {
        return String(C.uir || '') + 'ImpPlan/item/' + String(C.scope || '') + '&id=' + id + (kit ? '&kit=1' : '');
    }

    // -------------------------------------------------------------------
    // Messages and the live region
    // -------------------------------------------------------------------

    var msgOk = $('imp-plan-msg'), msgErr = $('imp-plan-error'), live = $('imp-plan-live');
    function say(text) {
        if (msgErr) msgErr.hidden = true;
        if (!msgOk) return;
        msgOk.textContent = String(text || '');
        msgOk.hidden = !text;
    }
    function fail(text) {
        if (msgOk) msgOk.hidden = true;
        if (!msgErr) return;
        msgErr.textContent = String(text || '');
        msgErr.hidden = !text;
        if (text && msgErr.scrollIntoView) msgErr.scrollIntoView({ block: 'nearest' });
    }
    var liveTimer = 0;
    function announce(text) {
        if (!live) return;
        live.textContent = '';
        root.clearTimeout(liveTimer);
        liveTimer = root.setTimeout(function () { live.textContent = String(text || ''); }, 30);
    }
    function setFlash(text) { try { root.sessionStorage.setItem(FLASH, String(text || '')); } catch (e) { /* private mode */ } }
    try {
        var flash = root.sessionStorage.getItem(FLASH);
        root.sessionStorage.removeItem(FLASH);
        if (flash) say(flash);
    } catch (e) { /* private mode */ }

    /** Clipboard write with a textarea fallback; resolves when copied. */
    function copyText(text) {
        var t = String(text || '');
        if (root.navigator && root.navigator.clipboard && typeof root.navigator.clipboard.writeText === 'function') {
            return root.navigator.clipboard.writeText(t).catch(function () { return legacyCopy(t); });
        }
        return legacyCopy(t);
    }
    function legacyCopy(t) {
        return new Promise(function (resolve, reject) {
            var ta = el('textarea', 'rp-sr-only');
            ta.value = t;
            ta.setAttribute('readonly', '');
            doc.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = doc.execCommand('copy'); } catch (e) { ok = false; }
            doc.body.removeChild(ta);
            if (ok) resolve(); else reject(new Error("Couldn't copy. Select the text and copy it yourself."));
        });
    }
    function copied(button, text, spoken) {
        return copyText(text).then(function () {
            announce(spoken || 'Copied');
            if (button) {
                var was = button.getAttribute('data-label') || button.textContent;
                button.setAttribute('data-label', was);
                button.classList.add('impl-kit-done');
                var span = button.querySelector('span');
                if (span) span.textContent = 'Copied';
                root.setTimeout(function () {
                    button.classList.remove('impl-kit-done');
                    if (span) span.textContent = was;
                }, 1800);
            }
        }, function (e) { fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Fields
    // -------------------------------------------------------------------

    function field(name) { return rootEl.querySelector('[data-field="' + name + '"]'); }
    function val(name) {
        var f = field(name);
        if (!f) return null;
        if (f.type === 'checkbox') return !!f.checked;
        return String(f.value || '').replace(/\r\n?/g, '\n');
    }
    function type() {
        var t = field('Type');
        return t ? String(t.value || 'social') : String((item && item.Type) || (P.newDefaults && P.newDefaults.Type) || 'social');
    }
    function chosenChannels() {
        return qa('[data-channel]', rootEl).filter(function (c) { return c.checked; }).map(function (c) { return Number(c.value) || 0; });
    }
    // Detail keys the card does not edit (the suggested size, template hints,
    // Print Studio's format) ride along unchanged; the lib drops the rest.
    var KEEP = ['size', 'hint', 'assign_hint', 'format'];
    function detailsFor(t) {
        var out = {};
        var had = item && item.Details && typeof item.Details === 'object' ? item.Details : {};
        KEEP.forEach(function (k) { if (hasKey(had, k)) out[k] = had[k]; });
        qa('[data-detail]', rootEl).forEach(function (f) {
            if (f.closest('[data-type-body]') && f.closest('[data-type-body]').getAttribute('data-type-body') !== t) return;
            var key = f.getAttribute('data-detail');
            if (f.type === 'checkbox') {
                if (!Array.isArray(out[key])) out[key] = [];
                if (f.checked) out[key].push(f.value);
                return;
            }
            out[key] = f.type === 'number' ? (f.value === '' ? 0 : Number(f.value) || 0) : String(f.value || '').trim();
        });
        return out;
    }
    function hasKey(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }

    /** The editable state, shaped as itemsave's `item` JSON. */
    function current() {
        var t = type();
        var anyTime = val('AnyTime');
        var s = {
            Type: t,
            Title: String(val('Title') || '').trim(),
            Date: String(val('Date') || ''),
            Time: anyTime ? '' : String(val('Time') || ''),
            Caption: t === 'social' ? String(val('Caption') || '') : (item ? String(item.Caption || '') : ''),
            Notes: String(val('Notes') || ''),
            Details: detailsFor(t),
            ChannelIds: chosenChannels(),
            CampaignId: Number(val('CampaignId')) || 0,
            Private: !!val('Private')
        };
        if (field('ImageElsewhere')) s.ImageElsewhere = !!val('ImageElsewhere');
        if (field('FollowupDate')) s.FollowupDate = String(val('FollowupDate') || '');
        return s;
    }

    var saved = canEdit ? current() : null;
    var editing = false;   // a field changed since the last save
    function isDirty() { return canEdit && (editing || Core.dirty(saved, current())); }
    function refreshDirty() { editing = Core.dirty(saved, current()); }
    root.ImpPlanDirty = function () { return isDirty() ? 'plan item' : ''; };
    if (Shell && typeof Shell.registerDirty === 'function') {
        Shell.registerDirty('plan item', function () { return isDirty(); });
    }

    // Dates (Flatpickr altInput, "Thu, Mar 5, 2026") and the time.
    qa('[data-date-field]', rootEl).forEach(function (f) {
        if (typeof root.flatpickr !== 'function') { if (!f.disabled) f.type = 'date'; return; }
        root.flatpickr(f, {
            altInput: true, altFormat: 'D, M j, Y', dateFormat: 'Y-m-d', allowInput: false, disableMobile: true,
            onChange: function () { refreshDirty(); zone(); }
        });
    });
    var timeEl = field('Time'), anyEl = field('AnyTime');
    if (timeEl && typeof root.flatpickr === 'function') {
        root.flatpickr(timeEl, {
            enableTime: true, noCalendar: true, dateFormat: 'H:i', altInput: true, altFormat: 'h:i K', disableMobile: true,
            onChange: function () { refreshDirty(); zone(); }
        });
    }
    function syncAnyTime() {
        if (!timeEl || !anyEl) return;
        var off = anyEl.checked || anyEl.disabled;
        timeEl.disabled = off;
        if (timeEl._flatpickr && timeEl._flatpickr.altInput) timeEl._flatpickr.altInput.disabled = off;
    }
    if (anyEl) anyEl.addEventListener('change', function () { syncAnyTime(); zone(); refreshDirty(); });
    // Flatpickr's visible input follows the real one (a locked item starts disabled).
    qa('[data-date-field]', rootEl).forEach(function (f) {
        if (f._flatpickr && f._flatpickr.altInput) f._flatpickr.altInput.disabled = f.disabled;
    });
    syncAnyTime();

    var zoneEl = $('imp-plan-zone');
    function zone() {
        if (!zoneEl) return;
        var itemTz = item && item.Tz ? item.Tz : viewerTz;
        var note = anyEl && anyEl.checked ? '' : Plan.zoneNote(itemTz, viewerTz, String(val('Date') || ''), String(val('Time') || ''));
        zoneEl.textContent = note ? 'Times are ' + note : '';
        zoneEl.hidden = !note;
    }
    zone();

    // The type body follows the type picker (only offered while Draft / To do).
    var typeEl = field('Type');
    function showType() {
        var t = type();
        qa('[data-type-body]', rootEl).forEach(function (b) { b.hidden = b.getAttribute('data-type-body') !== t; });
        qa('[data-social-only]', rootEl).forEach(function (b) { b.hidden = t !== 'social'; });
        counters();
    }
    if (typeEl) typeEl.addEventListener('change', function () { showType(); refreshDirty(); });

    rootEl.addEventListener('input', function (e) {
        if (e.target && e.target.closest && e.target.closest('[data-field],[data-detail],[data-channel]')) {
            refreshDirty();
            if (e.target.getAttribute('data-field') === 'Caption') counters();
        }
    });
    rootEl.addEventListener('change', function (e) {
        if (!e.target || !e.target.closest) return;
        if (e.target.hasAttribute('data-channel')) counters();
        if (e.target.getAttribute('data-field') === 'ImageElsewhere') postNowState();
        if (e.target.closest('[data-field],[data-detail],[data-channel]')) refreshDirty();
    });

    // -------------------------------------------------------------------
    // Caption: counters, warnings, Insert menu, Brand's helper
    // -------------------------------------------------------------------

    var captionEl = field('Caption');
    var countersEl = $('imp-plan-counters'), warningsEl = $('imp-plan-warnings');
    var allChannels = (P.channels || []).concat((item && item.Channels) || []);

    function counters() {
        if (!captionEl || !countersEl) return;
        var text = String(captionEl.value || '');
        var platforms = Core.counterPlatforms(chosenChannels(), allChannels);
        countersEl.textContent = '';
        platforms.forEach(function (p) {
            var c = Plan.captionCount(text, p);
            var li = el('li', 'impl-item-counter' + (c.over ? ' impl-item-counter-over' : ''), Core.counterText(text, p));
            countersEl.appendChild(li);
        });
        countersEl.hidden = !platforms.length;
        if (warningsEl) {
            warningsEl.textContent = '';
            Plan.captionWarnings(text, platforms).forEach(function (w) {
                var li = el('li', 'impl-item-warn');
                li.appendChild(icon(w.kind === 'link' ? 'fas fa-link' : 'fas fa-triangle-exclamation'));
                li.appendChild(el('span', '', w.text));
                warningsEl.appendChild(li);
            });
            warningsEl.hidden = !warningsEl.childNodes.length;
        }
        if (helper && typeof helper.update === 'function') helper.update({ platform: platforms[0] || 'instagram' });
    }

    function campaignNow() {
        var id = Number(val('CampaignId')) || 0;
        if (item && id && id === Number(item.CampaignId)) return { Hashtags: item.CampaignHashtags || [] };
        return null;
    }
    var insertBtn = $('imp-plan-insert'), insertMenu = $('imp-plan-insert-menu');
    function closeInsert() {
        if (!insertMenu) return;
        insertMenu.hidden = true;
        if (insertBtn) insertBtn.setAttribute('aria-expanded', 'false');
    }
    function openInsert() {
        if (!insertMenu || !captionEl) return;
        var choices = Plan.insertChoices(P.eventFacts || null, root.ImpBrand || null, campaignNow());
        insertMenu.textContent = '';
        if (!choices.length) {
            insertMenu.appendChild(el('p', 'impl-item-menu-empty', 'Link an event, or add hashtags in Brand, to insert them here.'));
        }
        choices.forEach(function (ch) {
            var b = el('button', 'impl-item-menu-item');
            b.type = 'button';
            b.setAttribute('role', 'menuitem');
            b.appendChild(el('span', 'impl-item-menu-label', ch.label));
            if (ch.value !== ch.label) b.appendChild(el('span', 'impl-item-menu-value', ch.value));
            b.addEventListener('click', function () {
                var r = Plan.insertAt(captionEl.value, captionEl.selectionStart, captionEl.selectionEnd, ch.value);
                captionEl.value = r.text;
                captionEl.focus();
                try { captionEl.setSelectionRange(r.caret, r.caret); } catch (e) { /* not focusable */ }
                closeInsert();
                counters();
                refreshDirty();
            });
            insertMenu.appendChild(b);
        });
        insertMenu.hidden = false;
        if (insertBtn) insertBtn.setAttribute('aria-expanded', 'true');
        var first = insertMenu.querySelector('button');
        if (first) first.focus();
    }
    if (insertBtn) {
        insertBtn.addEventListener('click', function () { if (insertMenu && insertMenu.hidden) openInsert(); else closeInsert(); });
    }
    doc.addEventListener('click', function (e) {
        if (insertMenu && !insertMenu.hidden && !insertMenu.contains(e.target) && e.target !== insertBtn && !(insertBtn && insertBtn.contains(e.target))) closeInsert();
    });
    doc.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && insertMenu && !insertMenu.hidden) { closeInsert(); if (insertBtn) insertBtn.focus(); }
    });

    var helper = null;
    var helperHost = $('imp-plan-brandcap');
    if (helperHost && captionEl && root.ImpBrandUi && typeof root.ImpBrandUi.captionHelper === 'function' && root.ImpBrand) {
        helper = root.ImpBrandUi.captionHelper(helperHost, {
            brand: root.ImpBrand,
            platform: 'instagram',
            getText: function () { return captionEl.value; },
            setText: function (t) { captionEl.value = t; counters(); refreshDirty(); }
        });
    }
    if (captionEl) {
        var grow = function () { captionEl.style.height = 'auto'; captionEl.style.height = Math.max(captionEl.scrollHeight, 96) + 'px'; };
        captionEl.addEventListener('input', grow);
        grow();
    }

    // -------------------------------------------------------------------
    // Assignee picker: a .kn-ac-results list over the scope's people
    // -------------------------------------------------------------------

    (function picker() {
        var input = $('imp-plan-assignee');
        var clearBtn = $('imp-plan-assignee-clear');
        if (!input || input.disabled) return;
        var people = Array.isArray(P.people) ? P.people : [];
        var list = el('div', 'kn-ac-results imp-ac');
        list.id = 'imp-plan-assignee-results';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', 'People on the team');
        input.parentNode.appendChild(list);
        if (typeof root.acKeyNav === 'function') root.acKeyNav(input, list, 'kn-ac-open', '.kn-ac-item');
        var assigned = Number(input.getAttribute('data-assignee')) || 0;
        var name = input.value;

        function openList() { list.classList.add('kn-ac-open'); input.setAttribute('aria-expanded', 'true'); }
        function closeList() { list.classList.remove('kn-ac-open'); input.setAttribute('aria-expanded', 'false'); }
        function render() {
            var q = String(input.value || '').trim().toLowerCase();
            var found = people.filter(function (p) { return !q || String(p.Persona || '').toLowerCase().indexOf(q) !== -1; }).slice(0, 20);
            list.textContent = '';
            if (!found.length) {
                list.appendChild(el('div', 'imp-ac-empty', 'Nobody on the team matches.'));
            }
            found.forEach(function (p) {
                var row = el('div', 'kn-ac-item');
                row.setAttribute('role', 'option');
                row.tabIndex = -1;
                row.setAttribute('data-id', String(p.MundaneId));
                row.appendChild(el('span', '', p.Persona));
                if (p.Role === 'manager') row.appendChild(el('span', 'imp-ac-uses', 'Officer'));
                list.appendChild(row);
            });
            openList();
        }
        function choose(id, persona) {
            var prev = assigned, prevName = name;
            assigned = id;
            name = persona;
            input.value = persona;
            input.setAttribute('data-assignee', String(id));
            closeList();
            if (clearBtn) clearBtn.hidden = !id;
            if (isNew) return;
            Api.post('ImpPlanAjax/itemassign', { item_id: itemId, assignee_id: id }).then(function (r) {
                name = String(r.assignee_persona || persona);
                input.value = name;
                say(id ? 'Assigned to ' + name + '.' : 'Nobody is assigned now.');
                return reloadQuiet();
            }, function (e) {
                assigned = prev; name = prevName;
                input.value = prevName;
                input.setAttribute('data-assignee', String(prev));
                if (clearBtn) clearBtn.hidden = !prev;
                fail(errText(e));
            });
        }
        input.addEventListener('focus', render);
        input.addEventListener('input', render);
        input.addEventListener('blur', function () {
            root.setTimeout(function () {
                if (doc.activeElement && list.contains(doc.activeElement)) return;
                closeList();
                input.value = name;
            }, 150);
        });
        list.addEventListener('mousedown', function (e) { e.preventDefault(); });
        list.addEventListener('click', function (e) {
            var row = e.target.closest && e.target.closest('.kn-ac-item');
            if (row) choose(Number(row.getAttribute('data-id')) || 0, row.querySelector('span').textContent);
        });
        list.addEventListener('keydown', function (e) {
            var row = e.target.closest && e.target.closest('.kn-ac-item');
            if (row && e.key === 'Enter') { e.preventDefault(); choose(Number(row.getAttribute('data-id')) || 0, row.querySelector('span').textContent); }
        });
        if (clearBtn) clearBtn.addEventListener('click', function () { choose(0, ''); input.focus(); });
        P.assigneeOf = function () { return assigned; };
    })();

    // -------------------------------------------------------------------
    // Status control (icon + word + color; never color alone)
    // -------------------------------------------------------------------

    var statusPill = $('imp-plan-status'), statusNext = $('imp-plan-status-next');
    function paintStatus(key) {
        var s = Plan.STATUS[key] || { label: key, icon: 'fas fa-circle' };
        if (statusPill) {
            statusPill.className = 'impl-status impl-status-' + key;
            statusPill.textContent = '';
            statusPill.appendChild(icon(s.icon));
            statusPill.appendChild(el('span', '', s.label));
        }
        if (!statusNext) return;
        statusNext.textContent = '';
        var next = isNew ? [] : Plan.nextStatuses(item.Type, key);
        next.forEach(function (n) {
            var b = btn('imp-btn imp-btn-secondary impl-item-next impl-status-' + n.key, n.icon, n.key === 'posted' && item.Type === 'social' ? 'Mark posted' : n.label);
            b.setAttribute('data-to', n.key);
            statusNext.appendChild(b);
        });
        statusNext.hidden = !next.length;
    }
    if (statusNext) {
        statusNext.addEventListener('click', function (e) {
            var b = e.target.closest && e.target.closest('[data-to]');
            if (!b) return;
            var to = b.getAttribute('data-to');
            // Mark posted on a post with channels goes through the kit: Posted is recorded per channel.
            if (to === 'posted' && item.Type === 'social' && (item.Channels || []).length) { openKit(true); return; }
            busy(b, true);
            var go = function () {
                return Api.post('ImpPlanAjax/itemstatus', { item_id: itemId, to: to, unlock: unlocked });
            };
            (isDirty() ? save(false).then(function (ok) { if (!ok) throw new Error(''); return go(); }) : go()).then(function (r) {
                var now = String(r.item_status || to);
                say(r.awaiting_ok ? 'Sent to an officer for their OK.' : 'Now ' + ((Plan.STATUS[now] || {}).label || now) + '.');
                return reloadQuiet();
            }, function (e) { if (e && e.message) fail(errText(e)); }).then(function () { busy(b, false); });
        });
    }
    if (item) paintStatus(String(item.Status));

    // -------------------------------------------------------------------
    // Save, conflict, Edit anyway, Delete
    // -------------------------------------------------------------------

    var saveBtn = rootEl.querySelector('[data-act="save"]');
    var conflictBar = $('imp-plan-conflict'), conflictText = $('imp-plan-conflict-text');
    var conflictVersion = 0;

    function payload(force) {
        var s = current();
        var body = Object.assign({}, s);
        if (isNew) {
            if (P.newDefaults && Number(P.newDefaults.EventDetailId) > 0) body.EventDetailId = Number(P.newDefaults.EventDetailId);
            if (P.assigneeOf && P.assigneeOf() > 0) body.AssigneeId = P.assigneeOf();
        }
        // A changed date or time is a wall-clock time in this browser's zone.
        if (isNew || !saved || saved.Date !== s.Date || saved.Time !== s.Time) body.Tz = viewerTz;
        return {
            scope: String(C.scope || ''),
            item_id: itemId,
            version: force ? conflictVersion : (item ? Number(item.Version) || 0 : 0),
            force: !!force,
            unlock: unlocked,
            item: body
        };
    }

    /** Save the card; resolves true when stored. */
    function save(force) {
        if (!canEdit) return Promise.resolve(false);
        if (conflictBar) conflictBar.hidden = true;
        busy(saveBtn, true);
        return Api.post('ImpPlanAjax/itemsave', payload(force)).then(function (r) {
            busy(saveBtn, false);
            if (isNew) {
                saved = current();
                editing = false;
                setFlash('Saved to the plan.');
                root.location.href = itemUrl(Number(r.item_id) || 0, false);
                return true;
            }
            item.Version = Number(r.version) || item.Version;
            saved = current();
            editing = false;
            say('Saved.');
            return reloadQuiet().then(function () { return true; });
        }, function (e) {
            busy(saveBtn, false);
            var d = e && e.data;
            if (d && d.conflict) {
                conflictVersion = Number(d.version) || 0;
                if (conflictText) conflictText.textContent = String(d.error || e.message);
                if (conflictBar) {
                    conflictBar.hidden = false;
                    var first = conflictBar.querySelector('button');
                    if (first) first.focus();
                }
                return false;
            }
            fail(errText(e));
            return false;
        });
    }
    if (saveBtn) saveBtn.addEventListener('click', function () { save(false); });
    doc.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key).toLowerCase() === 's' && canEdit && saveBtn && !saveBtn.disabled) {
            e.preventDefault();
            save(false);
        }
    });
    rootEl.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('[data-act]');
        if (!a || !rootEl.contains(a)) return;
        var act = a.getAttribute('data-act');
        if (act === 'conflict-reload') { saved = current(); editing = false; root.location.reload(); }
        else if (act === 'conflict-keep') save(true);
        else if (act === 'unlock') unlock(a);
        else if (act === 'delete') toggleConfirm(true);
        else if (act === 'delete-keep') toggleConfirm(false);
        else if (act === 'delete-go') remove(a);
        else if (act === 'asset-remove') removeAsset(a);
        else if (act === 'copy-link') copied(a, a.getAttribute('data-copy'), 'Download link copied');
        else if (act === 'postnow') openKit(true);
        else if (act === 'kit-add') addKit(a);
        else if (act === 'kit-remove') removeKit(a);
    });

    function unlock(link) {
        unlocked = true;
        qa('[data-lockable]', rootEl).forEach(function (f) { f.disabled = false; });
        syncAnyTime();
        qa('[data-date-field]', rootEl).forEach(function (f) {
            if (f._flatpickr && f._flatpickr.altInput) f._flatpickr.altInput.disabled = false;
        });
        if (saveBtn) saveBtn.hidden = false;
        if (link) link.hidden = true;
        var first = field('Title');
        if (first) first.focus();
    }

    var confirmRow = $('imp-plan-confirm-delete');
    function toggleConfirm(on) {
        if (!confirmRow) return;
        confirmRow.hidden = !on;
        var opener = rootEl.querySelector('[data-act="delete"]');
        if (opener) opener.setAttribute('aria-expanded', on ? 'true' : 'false');
        var target = on ? confirmRow.querySelector('[data-act="delete-go"]') : opener;
        if (target) target.focus();
    }
    function remove(b) {
        busy(b, true);
        Api.post('ImpPlanAjax/itemdelete', { item_id: itemId }).then(function () {
            saved = current();
            editing = false;
            setFlash('Deleted from the plan.');
            root.location.href = planUrl();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Attachments and the Press Kit
    // -------------------------------------------------------------------

    function removeAsset(b) {
        var id = Number(b.getAttribute('data-asset')) || 0;
        if (!id) return;
        var tile = b.closest('[data-asset-tile]');
        var confirm = tile && tile.querySelector('[data-asset-confirm]');
        if (confirm && confirm.hidden) {
            confirm.hidden = false;
            var go = confirm.querySelector('[data-act="asset-remove"]');
            if (go) go.focus();
            return;
        }
        busy(b, true);
        Api.post('ImpPlanAjax/assetremove', { asset_id: id }).then(function () {
            if (tile && tile.parentNode) tile.parentNode.removeChild(tile);
            say('Removed from this item.');
            return reloadQuiet();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }
    rootEl.addEventListener('click', function (e) {
        var k = e.target.closest && e.target.closest('[data-asset-keep]');
        if (!k) return;
        var c = k.closest('[data-asset-confirm]');
        if (c) c.hidden = true;
    });

    function kitList() { return ((item && item.Kit) || []).map(function (k) { return { Id: Number(k.Id) || 0, Label: String(k.Label || '') }; }); }
    function sendKit(list, b, done) {
        busy(b, true);
        return Api.post('ImpPlanAjax/kitlink', { item_id: itemId, kit: list }).then(function () {
            setFlash(done);
            saved = current();
            editing = false;
            root.location.reload();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }
    function addKit(b) {
        var sel = $('imp-plan-kit-pick');
        var id = sel ? Number(sel.value) || 0 : 0;
        if (!id) { fail('Choose something from the press kit first.'); return; }
        if (isDirty()) { fail('Save your changes first, then link the press kit item.'); return; }
        var label = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : '';
        var list = kitList().filter(function (k) { return k.Id !== id; });
        list.push({ Id: id, Label: label });
        sendKit(list, b, 'Linked “' + label + '”.');
    }
    function removeKit(b) {
        var id = Number(b.getAttribute('data-kit')) || 0;
        if (isDirty()) { fail('Save your changes first, then unlink the press kit item.'); return; }
        sendKit(kitList().filter(function (k) { return k.Id !== id; }), b, 'Unlinked from this item.');
    }

    // -------------------------------------------------------------------
    // Quiet reload: version, status, channel states and attachments
    // -------------------------------------------------------------------

    function reloadQuiet() {
        if (isNew) return Promise.resolve();
        return Api.post('ImpPlanAjax/item', { item_id: itemId }).then(function (r) {
            if (!r.item) return;
            var fresh = r.item;
            item.Version = fresh.Version;
            item.Status = fresh.Status;
            item.Locked = fresh.Locked;
            item.Channels = fresh.Channels;
            item.Assets = fresh.Assets;
            item.Kit = fresh.Kit;
            item.Caption = fresh.Caption;
            if (!isDirty() && captionEl && captionEl.value !== fresh.Caption) {
                // The server may have added a credit line, or someone posted from the kit.
                captionEl.value = String(fresh.Caption || '');
                saved = current();
                counters();
            }
            paintStatus(String(item.Status));
            postNowState();
            if (kitBuilt) renderKit();
        }, function () { /* the next save reports any problem */ });
    }

    // -------------------------------------------------------------------
    // The post-now kit
    // -------------------------------------------------------------------

    var kitEl = $('imp-plan-kit'), kitRowsEl = $('imp-plan-kit-rows'), postNowBtn = $('imp-plan-postnow');
    var kitBuilt = false;
    var prefetched = {};   // assetId -> {pending, failed, file, promise}

    function postNowState() {
        if (!postNowBtn || !item) return;
        var probe = Object.assign({}, item, { ImageElsewhere: field('ImageElsewhere') ? !!val('ImageElsewhere') : item.ImageElsewhere });
        postNowBtn.hidden = !Core.canPostNow(probe);
    }

    function openKit(focus) {
        if (!kitEl) return;
        kitEl.hidden = false;
        renderKit();
        if (focus) {
            if (kitEl.scrollIntoView) kitEl.scrollIntoView({ block: 'start', behavior: 'smooth' });
            var h = kitEl.querySelector('h2');
            if (h) { h.tabIndex = -1; h.focus({ preventScroll: true }); }
        }
    }

    function prefetch(asset) {
        var id = Number(asset.AssetId) || 0;
        if (prefetched[id]) return prefetched[id];
        var slot = { pending: true, failed: false, file: null };
        prefetched[id] = slot;
        var url = Core.fileUrl(C.uir || '', id, 'full', false);
        if (typeof root.fetch !== 'function' || typeof root.File !== 'function') {
            slot.pending = false;
            slot.failed = true;
            slot.promise = Promise.resolve(slot);
            return slot;
        }
        slot.promise = root.fetch(url, { cache: 'no-store', credentials: 'same-origin' }).then(function (res) {
            if (!res.ok) throw new Error('not ok');
            return res.blob();
        }).then(function (blob) {
            var t = blob.type || 'image/jpeg';
            slot.file = new root.File([blob], Core.fileName(item.Title, asset.SizeKey, t), { type: t });
            slot.pending = false;
        }, function () {
            slot.pending = false;
            slot.failed = true;
        }).then(function () { return slot; });
        return slot;
    }

    function shareButton(row, asset) {
        var b = btn('imp-btn imp-btn-secondary impl-kit-btn', 'fas fa-share-from-square', 'Share image');
        b.setAttribute('data-kit-share', String(asset.AssetId));
        var a = el('a', 'imp-btn imp-btn-secondary impl-kit-btn');
        a.href = Core.fileUrl(C.uir || '', asset.AssetId, 'full', true);
        a.setAttribute('download', '');
        a.appendChild(icon('fas fa-download'));
        a.appendChild(el('span', '', 'Download'));
        var slot = prefetch(asset);
        function paint() {
            var state = Core.shareState(slot, root.navigator);
            b.hidden = state === 'download';
            a.hidden = state !== 'download';
            if (state === 'preparing') { b.disabled = true; setLabel(b, 'fas fa-spinner', 'Preparing…'); }
            else { b.disabled = false; setLabel(b, 'fas fa-share-from-square', 'Share image'); }
        }
        paint();
        if (slot.pending) slot.promise.then(paint);
        b.addEventListener('click', function () {
            if (Core.shareState(slot, root.navigator) !== 'share') return;
            var p;
            try {
                p = Core.kitShare(slot, root.navigator);
            } catch (e) {
                b.hidden = true;
                a.hidden = false;
                return;
            }
            if (p && typeof p.then === 'function') {
                p.then(function () { announce('Shared'); }, function (e) {
                    if (e && e.name === 'AbortError') return;
                    b.hidden = true;
                    a.hidden = false;
                });
            }
        });
        var frag = doc.createDocumentFragment();
        frag.appendChild(b);
        frag.appendChild(a);
        return frag;
    }

    function stateText(r, ch) {
        if (r.state === 'posted') {
            var who = ch && ch.PostedByPersona ? ' by ' + ch.PostedByPersona : '';
            return 'Posted' + who + '.';
        }
        if (r.state === 'skipped') return 'Skipped.';
        return '';
    }

    function renderKit() {
        if (!kitRowsEl || !item) return;
        kitBuilt = true;
        var rows = Core.kitRows(item, P.channels || []);
        var chById = {};
        (item.Channels || []).forEach(function (c) { chById[Number(c.ChannelId)] = c; });
        kitRowsEl.textContent = '';
        rows.forEach(function (r) {
            var ch = chById[r.channelId] || null;
            var li = el('li', 'impl-kit-row');
            li.setAttribute('data-kit-row', String(r.channelId));
            li.setAttribute('data-state', r.state);
            var head = el('div', 'impl-kit-head');
            if (r.channelId) {
                var meta = Plan.PLATFORMS[r.platform];
                head.appendChild(icon(meta ? meta.icon : 'fas fa-bullhorn'));
                head.appendChild(el('h3', 'impl-kit-name', r.name));
            } else {
                head.appendChild(el('h3', 'impl-kit-name', 'This post'));
            }
            var done = stateText(r, ch);
            if (done) {
                var tag = el('span', 'impl-status impl-status-' + (r.state === 'posted' ? 'posted' : 'skipped'));
                tag.appendChild(icon(r.state === 'posted' ? 'fas fa-check-double' : 'fas fa-forward'));
                tag.appendChild(el('span', '', done));
                head.appendChild(tag);
            }
            li.appendChild(head);

            var asset = Core.kitImage(item.Assets, r.defaultSize);
            var acts = el('div', 'impl-kit-actions');
            var copyBtn = btn('imp-btn imp-btn-primary impl-kit-btn', 'fas fa-copy', 'Copy caption');
            copyBtn.disabled = r.caption.trim() === '';
            copyBtn.addEventListener('click', function () { copied(copyBtn, r.caption, 'Caption copied'); });
            acts.appendChild(copyBtn);
            if (asset) {
                acts.appendChild(shareButton(r, asset));
                if (String(asset.AltText || '').trim() !== '') {
                    var altBtn = btn('imp-btn imp-btn-secondary impl-kit-btn', 'fas fa-universal-access', 'Copy alt text');
                    altBtn.addEventListener('click', function () { copied(altBtn, asset.AltText, 'Alt text copied'); });
                    acts.appendChild(altBtn);
                }
            }
            if (r.openUrl) {
                var open = el('a', 'imp-btn imp-btn-secondary impl-kit-btn');
                open.href = r.openUrl;
                open.target = '_blank';
                open.rel = 'noopener';
                open.appendChild(icon('fas fa-arrow-up-right-from-square'));
                open.appendChild(el('span', '', 'Open ' + r.name));
                acts.appendChild(open);
            }
            li.appendChild(acts);
            if (asset) {
                var thumb = el('img', 'impl-kit-thumb');
                thumb.src = Core.fileUrl(C.uir || '', asset.AssetId, 'thumb', false);
                thumb.alt = String(asset.AltText || '');
                thumb.loading = 'lazy';
                li.insertBefore(thumb, acts);
            }
            var cap = el('p', 'impl-kit-caption', r.caption || 'No caption yet.');
            li.insertBefore(cap, acts);

            if (canEdit && r.state === 'pending') {
                var mark = el('div', 'impl-kit-mark');
                var inId = 'impl-kit-url-' + r.channelId;
                var lab = el('label', 'imp-label', 'Link to the live post (optional)');
                lab.setAttribute('for', inId);
                var url = el('input', 'imp-input impl-kit-url');
                url.type = 'url';
                url.id = inId;
                url.maxLength = 500;
                url.placeholder = 'https://';
                url.setAttribute('inputmode', 'url');
                var markBtn = btn('imp-btn imp-btn-primary impl-kit-btn', 'fas fa-check-double', r.channelId ? 'Mark posted on ' + r.name : 'Mark posted');
                markBtn.addEventListener('click', function () { markRow(r, 'posted', url.value, markBtn); });
                mark.appendChild(lab);
                mark.appendChild(url);
                var row2 = el('div', 'impl-kit-actions');
                row2.appendChild(markBtn);
                if (r.channelId) {
                    var skip = btn('imp-btn imp-btn-link impl-kit-btn', 'fas fa-forward', 'Skip this channel');
                    skip.addEventListener('click', function () { markRow(r, 'skipped', '', skip); });
                    row2.appendChild(skip);
                }
                mark.appendChild(row2);
                li.appendChild(mark);
            } else if (ch && ch.PostUrl) {
                var live = el('a', 'impl-kit-live', 'See the live post');
                live.href = ch.PostUrl;
                live.target = '_blank';
                live.rel = 'noopener';
                li.appendChild(live);
            }
            kitRowsEl.appendChild(li);
        });
    }

    function markRow(r, state, url, b) {
        busy(b, true);
        var call = r.channelId
            ? Api.post('ImpPlanAjax/itemchannel', { item_id: itemId, channel_id: r.channelId, state: state, url: String(url || '').trim(), via: 'kit' })
            : Api.post('ImpPlanAjax/itemstatus', { item_id: itemId, to: 'posted', unlock: unlocked, via: 'kit' });
        call.then(function (res) {
            var now = String(res.item_status || '');
            var where = r.channelId ? ' on ' + r.name : '';
            say(state === 'posted' ? 'Marked posted' + where + '.' : 'Skipped' + where + '.');
            announce(now === 'posted' ? 'Every channel is done. The post is Posted.' : 'Saved');
            return reloadQuiet();
        }, function (e) { busy(b, false); fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Start
    // -------------------------------------------------------------------

    showType();
    postNowState();
    if (kitEl && !kitEl.hidden) renderKit();
    if (P.openKit && kitEl) openKit(true);
    qa('[data-replace-asset]', rootEl).forEach(function (a) {
        var u = Core.replaceUrl(P.studioUrl, a.getAttribute('data-replace-asset'));
        if (u) a.href = u;
    });
})(typeof window !== 'undefined' ? window : this);
