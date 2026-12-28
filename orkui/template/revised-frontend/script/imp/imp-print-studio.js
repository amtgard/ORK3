/*
 * Print Studio (ImpPrint_index.tpl): flyers, posters, handbills and signs,
 * made in the browser (spec §5.5; print-design §8.1, §8.8, §9.11).
 *
 * Two parts in one file:
 *
 * 1. ImpPrintStudioCore (pure; module.exports under node, for
 *    tests/js/imp-print-studio.test.js): the local-draft key and record,
 *    where the page starts (pickStart), the conflict and notice sentences, the ppi
 *    line, a design's default name, doc comparison, the QR target the
 *    server is asked for, and the Ajax payloads mapped to the shapes
 *    ImpPrintCore reads (photoOf, eventOf, parkOf).
 *
 * 2. The page (browser only, when #impp-root is present): the job chooser,
 *    then the studio. One doc (ImpPrintCore's design document) is the only
 *    state that is saved; every control changes it through change(), which
 *    also records history (ImpCore.createHistory). The preview is
 *    ImpPrintCore.layout() painted by ImpPrintPaint.paint() once per frame.
 *    Every text on the canvas edits in place (#impp-editor), structured
 *    values (date and time, place, fee, schedule, claims, arrow) in the
 *    in-place editor #impp-pop; the Details panel reaches every one of them
 *    without a pointer. Photos come only from the library (no file control),
 *    the badge only from the group's heraldry, Brand marks or the event's
 *    heraldry. Save is explicit, with a `rev` conflict bar; a local draft per
 *    design is kept in localStorage. Download opens the download sheet
 *    (#impp-dl): Home or Print-shop PDF, n-up for handbills, a 300 dpi PNG,
 *    Share / Share now where the phone can share files; every file goes
 *    through ImpPrintExport.prepare(), then the printing instructions show.
 *
 *    Second wave (print-design §9.11, §11.2; spec §5.5 SHOULD):
 *    - A template opens as an unsaved copy (&template=, or a template from
 *      above by &design=); the chooser links to them (#impp-templates).
 *    - "See it photocopied" paints the preview through the copier curve
 *      (ImpPrintPaint photocopy: true) and lists what turns gray on gray
 *      (ImpPrintCore.photocopyFindings) in #impp-copy-notes.
 *    - The download sheet: "Crop marks" for a Print-shop PDF (remembered in
 *      localStorage 'imp.print.out'), and "Download for screens", one JPEG
 *      1080 px wide (ImpPrintExport.screens) through the same prepare().
 *    - "Make the matching post" writes the studio handoff (ImpHandoff,
 *      from 'print', ImpPrintCore.toHandoff) once leaving is settled, then
 *      ImpShell.go(ImpShell.url('image', {photo, event, from: 'print'})).
 *      Shown only when Image Studio is shipped.
 *
 *    window.ImpPrint = {doc(), setDoc(doc), layout(), save(), exportFile(out),
 *                       lastExport(), slot(), designId(), rev(), photoIds(), title()}
 *    for seam tasks. rev() is the rev of the last save or load.
 *
 *    Opened for a plan item (ImpConfig.plan, imp-plan-link.js loaded): a new
 *    design starts from SC.planPrefill(), and "Attach to plan" (a design
 *    reference) and "Attach this PDF to the plan" (the last PDF, 5 MB or
 *    less, while the flyer is unchanged since it was exported) go through
 *    ImpPlanLink, enabled only while the flyer is saved.
 *    ImpShell.registerDirty('flyer', fn); ImpShell.emit('designsaved', {...}).
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(require('./imp-print-core.js'), root);
    } else {
        root.ImpPrintStudioCore = factory(root.ImpPrintCore, root);
    }
})(this, function (PrintCore, root) {
    'use strict';

    var NAVY = '#14285a';
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    function pc() { return PrintCore || (root && root.ImpPrintCore) || null; }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function str(v) { return v === null || v === undefined ? '' : String(v); }
    function posInt(v) {
        var n = typeof v === 'number' ? v : (typeof v === 'string' && /^\d{1,10}$/.test(v.trim()) ? Number(v) : NaN);
        return isFinite(n) && n > 0 ? Math.floor(n) : 0;
    }
    function jobKeys() { var P = pc(); return P ? P.JOB_KEYS : ['recruit', 'event_poster', 'event_handbill', 'table_sign', 'site_sign', 'custom']; }
    function productKeys() { var P = pc(); return P ? P.PRODUCT_KEYS : []; }

    /** localStorage key of the draft for a design in a scope: 'imp.print.draft.v1.<scope>.<id|new>'. */
    function draftKey(scope, designId) {
        var id = posInt(designId);
        return 'imp.print.draft.v1.' + str(scope) + '.' + (id ? String(id) : 'new');
    }

    /**
     * Where the page starts: a design or a template wins, then a job (an
     * event alone starts an event poster), else the chooser. A job or
     * product the engine doesn't know is dropped.
     * -> {mode: 'chooser'|'design'|'job', job, product}
     */
    function pickStart(open) {
        var o = isObj(open) ? open : {};
        if (posInt(o.design) || posInt(o.template)) return { mode: 'design', job: '', product: '' };
        var job = jobKeys().indexOf(o.job) >= 0 ? o.job : '';
        if (!job && (posInt(o.event) || posInt(o.detail))) job = 'event_poster';
        var product = productKeys().indexOf(o.product) >= 0 ? o.product : '';
        if (!job) return { mode: 'chooser', job: '', product: '' };
        return { mode: 'job', job: job, product: product };
    }

    /**
     * What a new design opened for a plan item starts with (spec §7.4 item 4):
     * title, date, event and product from the Planner's handoff object
     * (ImpConfig.plan) when it has them, else from the shell's chip context
     * (ImpShell.context(), kind 'plan'); an event in the URL fills first.
     * The handoff's Format wins over &format= (they agree when the Planner
     * built the link). -> {title, date, eventId, detailId, product}; all
     * empty / 0 without a plan.
     */
    function planPrefill(open, plan, chip) {
        var o = isObj(open) ? open : {};
        var h = isObj(plan) && posInt(plan.ItemId) ? plan : null;
        var c = isObj(chip) && chip.kind === 'plan' ? chip : null;
        var iso = function (v) { var s = str(v); return /^\d{4}-\d{2}-\d{2}$/.test(s) ? s : ''; };
        var urlEvent = posInt(o.event);
        var urlDetail = urlEvent ? 0 : posInt(o.detail);   // an occurrence alone names its event
        var hEvent = h ? posInt(h.EventId) : 0;
        var eventId = urlEvent || (urlDetail ? 0 : hEvent || (c ? posInt(c.eventId) : 0));
        var detailId = urlDetail || (urlEvent ? posInt(o.detail) : (hEvent ? posInt(h.EventDetailId) : 0));
        var keys = productKeys();
        var fmt = h && keys.indexOf(str(h.Format)) >= 0 ? str(h.Format) : '';
        return {
            title: (h ? str(h.Title).trim() : '') || (c ? str(c.title).trim() : ''),
            date: (h ? iso(h.Date) : '') || (c ? iso(c.date) : ''),
            eventId: eventId,
            detailId: detailId,
            product: fmt || (keys.indexOf(str(o.product)) >= 0 ? str(o.product) : '')
        };
    }

    /** The save-conflict sentence. */
    function conflictText(who, when) {
        var w = str(who).trim() || 'Someone';
        var t = str(when).trim() || 'just now';
        return w + ' saved this design ' + t + '. Save yours as a copy, or reload theirs.';
    }

    /** How long ago, from milliseconds: 'just now', '5 minutes ago', '2 hours ago', 'earlier today', 'earlier'. */
    function agoText(ms) {
        var m = Math.floor((+ms || 0) / 60000);
        if (!(m > 0)) return 'just now';
        if (m < 60) return m + (m === 1 ? ' minute ago' : ' minutes ago');
        var h = Math.floor(m / 60);
        if (h < 24) return h + (h === 1 ? ' hour ago' : ' hours ago');
        return 'earlier';
    }

    /** The reopen notice for photos the server took out of a design. */
    function droppedText(ids) {
        var n = Array.isArray(ids) ? ids.length : 0;
        if (!n) return '';
        return n === 1 ? '1 photo was taken down and removed from this design.' : n + ' photos were taken down and removed from this design.';
    }

    /** The live line under the canvas: '244 ppi at this size · Sharp'. */
    function ppiLine(ppi, band) {
        var v = Math.round(+ppi || 0);
        var label = pc().PPI_LABELS[band];
        if (!(v > 0) || !label) return '';
        return label + ' at this size (' + v + ' ppi)';
    }

    function jobLabel(job) {
        var P = pc();
        return P && P.JOBS && P.JOBS[job] ? P.JOBS[job].label : '';
    }
    function shortDate(iso) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(str(iso));
        if (!m || +m[2] < 1 || +m[2] > 12) return '';
        return MONTHS[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1];
    }

    /** A new design's name: its title, else the job and today's date ('Site sign, Dec 8, 2026'), else 'Flyer'. */
    function defaultName(doc, today) {
        var d = isObj(doc) ? doc : {};
        var t = isObj(d.text) ? str(d.text.title).replace(/\s+/g, ' ').trim() : '';
        if (t) return t.length > 120 ? t.slice(0, 120) : t;
        var label = jobLabel(d.job);
        if (!label) return 'Flyer';
        var day = shortDate(today);
        return day ? label + ', ' + day : label;
    }

    // JSON with object keys sorted, so equal docs compare equal whatever their key order.
    function canon(v) {
        if (Array.isArray(v)) return '[' + v.map(canon).join(',') + ']';
        if (isObj(v)) return '{' + Object.keys(v).sort().map(function (k) { return JSON.stringify(k) + ':' + canon(v[k]); }).join(',') + '}';
        return JSON.stringify(v === undefined ? null : v);
    }
    /** True when two docs hold the same content. */
    function sameDoc(a, b) { return canon(a) === canon(b); }

    /** The localStorage draft record. */
    function draftRecord(doc, designId, rev, name, at) {
        return { doc: doc, designId: posInt(designId), rev: Math.max(0, Math.floor(+rev || 0)), name: str(name), at: str(at) };
    }
    /** A stored draft, or null when it is missing or not a draft. */
    function readDraft(raw) {
        if (typeof raw !== 'string' || !raw) return null;
        var o;
        try { o = JSON.parse(raw); } catch (e) { return null; }
        if (!isObj(o) || !isObj(o.doc)) return null;
        return draftRecord(o.doc, o.designId, o.rev, o.name, o.at);
    }
    /**
     * The rev a restored draft saves against. A draft keeps the rev its work
     * started from; when the design was saved again since (draftRev below
     * serverRev) the editor goes back to the draft's rev, so the next Save
     * gets the server's conflict answer instead of quietly overwriting the
     * newer save. A draft with no rev, or one ahead of the server, never
     * moves it.
     */
    function restoreRev(draftRev, serverRev) {
        var d = Math.floor(+draftRev || 0);
        var s = Math.max(0, Math.floor(+serverRev || 0));
        return d > 0 && d < s ? d : s;
    }

    /**
     * What the draft timer does with the stored draft (print-design §8.8, P13):
     * 'write' dirty work; 'remove' only a draft this session wrote once the doc
     * is back at its saved state; else 'none'. A clean start never touches a
     * draft left by an earlier visit, and an open Restore / Discard offer
     * (held) holds every write until the person answers it.
     */
    function draftStep(dirty, held, owned) {
        if (held) return 'none';
        if (dirty) return 'write';
        return owned ? 'remove' : 'none';
    }
    /**
     * True when ImpPrintAjax/get's design opens as an unsaved copy: a copy,
     * a template opened with &template=, or a design the server says this
     * person may not save (a member opening a template by &design=).
     */
    function opensAsCopy(design, asTemplate) {
        if (!isObj(design)) return false;
        return !!(asTemplate || design.is_copy || (isObj(design.can) && design.can.save === false));
    }

    /**
     * The doc's QR choice as ImpPrintAjax/qr's target, or null when there is
     * nothing to encode (ImpPrintCore.qrTargetComplete decides, the same
     * check preflight's qr_target block uses).
     */
    function qrTarget(qr) {
        var q = isObj(qr) ? qr : {};
        if (!pc().qrTargetComplete(q)) return null;
        switch (q.kind) {
            case 'event': {
                var id = posInt(q.eventId);
                return id ? { kind: 'event', event_id: id } : null;
            }
            case 'scope': return { kind: 'scope' };
            case 'website': return { kind: 'website' };
            case 'url': {
                var u = str(q.url).trim();
                return u ? { kind: 'url', url: u } : null;
            }
            case 'vcard': {
                var v = isObj(q.vcard) ? q.vcard : {};
                var out = { org: str(v.org).trim(), email: str(v.email).trim(), phone: str(v.phone).trim(), url: str(v.url).trim() };
                return out.org && (out.email || out.phone || out.url) ? { kind: 'vcard', vcard: out } : null;
            }
            default: return null;
        }
    }

    function pick(o, a, b) { return o[a] !== undefined ? o[a] : o[b]; }
    function numOr(v, def) { var n = Number(v); return isFinite(n) ? n : def; }

    /** A photo from the photos action ({id, w, h, …}) or ImpPhoto::get ({PhotoId, Width, …}) in one shape; null without an id. */
    function photoOf(row) {
        if (!isObj(row)) return null;
        var id = posInt(pick(row, 'PhotoId', 'id'));
        if (!id) return null;
        var cr = pick(row, 'CreditRequired', 'credit_required');
        return {
            PhotoId: id,
            Title: str(pick(row, 'Title', 'title')),
            Credit: str(pick(row, 'Credit', 'credit')),
            CreditRequired: cr === true || cr === 1 || cr === '1',
            Width: numOr(pick(row, 'Width', 'w'), 0),
            Height: numOr(pick(row, 'Height', 'h'), 0),
            FocalX: numOr(pick(row, 'FocalX', 'focal_x'), 0.5),
            FocalY: numOr(pick(row, 'FocalY', 'focal_y'), 0.5),
            Thumb: str(pick(row, 'Thumb', 'thumb'))
        };
    }

    /** ImpPrintAjax/event's {id, detail_id, start_time, …} in the camelCase applyEvent reads; null without an id. */
    function eventOf(e) {
        if (!isObj(e)) return null;
        var id = posInt(e.id);
        if (!id) return null;
        var host = isObj(e.host) ? e.host : {};
        var fee = e.fee === null || e.fee === undefined || e.fee === '' ? null : numOr(e.fee, null);
        return {
            eventId: id,
            detailId: posInt(e.detail_id),
            name: str(e.name),
            draft: e.draft === true,
            past: e.past === true,
            start: str(e.start),
            end: str(e.end),
            startTime: str(e.start_time),
            endTime: str(e.end_time),
            place: isObj(e.place) ? e.place : {},
            fee: fee !== null && fee > 0 ? fee : null,
            host: { line: str(host.line) },
            heraldry: str(e.heraldry),
            qrUrl: str(e.qr_url),
            next: isObj(e.next) ? { detailId: posInt(e.next.detail_id), start: str(e.next.start) } : null,
            snapshot: isObj(e.snapshot) ? e.snapshot : null
        };
    }

    /** ImpPrintAjax/park's {id, days:[{week_day, …}]} in the shape applyPark reads; null without an id. */
    function parkOf(p) {
        if (!isObj(p)) return null;
        var id = posInt(p.id);
        if (!id) return null;
        return {
            parkId: id,
            name: str(p.name), address: str(p.address), city: str(p.city), province: str(p.province),
            website: str(p.website), orkUrl: str(p.ork_url),
            days: (Array.isArray(p.days) ? p.days : []).filter(isObj).map(function (d) {
                return {
                    id: posInt(d.id),
                    recurrence: str(d.recurrence),
                    weekDay: str(d.week_day),
                    weekOfMonth: numOr(d.week_of_month, 0),
                    monthDay: numOr(d.month_day, 0),
                    weekInterval: numOr(d.week_interval, 0),
                    time: str(d.time),
                    purpose: str(d.purpose),
                    description: str(d.description),
                    online: d.online === true,
                    alternate: d.alternate === true,
                    place: str(d.place)
                };
            })
        };
    }

    /** The value at a dotted doc path ('text.sign.word'), or undefined. */
    function getPath(obj, path) {
        var parts = str(path).split('.');
        var o = obj;
        for (var i = 0; i < parts.length; i++) {
            if (!isObj(o)) return undefined;
            o = o[parts[i]];
        }
        return o;
    }
    /** Sets a dotted doc path in place, making the objects on the way; returns obj. */
    function setPath(obj, path, value) {
        var parts = str(path).split('.');
        var o = obj;
        for (var i = 0; i < parts.length - 1; i++) {
            if (!isObj(o[parts[i]])) o[parts[i]] = {};
            o = o[parts[i]];
        }
        o[parts[parts.length - 1]] = value;
        return obj;
    }

    return {
        NAVY: NAVY,
        draftKey: draftKey,
        pickStart: pickStart,
        planPrefill: planPrefill,
        conflictText: conflictText,
        agoText: agoText,
        droppedText: droppedText,
        ppiLine: ppiLine,
        defaultName: defaultName,
        shortDate: shortDate,
        sameDoc: sameDoc,
        draftRecord: draftRecord,
        readDraft: readDraft,
        restoreRev: restoreRev,
        draftStep: draftStep,
        opensAsCopy: opensAsCopy,
        qrTarget: qrTarget,
        photoOf: photoOf,
        eventOf: eventOf,
        parkOf: parkOf,
        getPath: getPath,
        setPath: setPath
    };
});

/* ===================================================================== */
/* The page                                                              */
/* ===================================================================== */
(function (root) {
    'use strict';
    if (typeof module === 'object' && module.exports) return;   // node: the pure core only
    if (typeof document === 'undefined' || !document.getElementById('impp-root')) return;
    var SC = root.ImpPrintStudioCore, PC = root.ImpPrintCore, Paint = root.ImpPrintPaint, Core = root.ImpCore, Api = root.ImpApi, ImpFile = root.ImpFile;
    var Fonts = root.ImpFonts || null, BC = root.ImpBrandCore || null, Shell = root.ImpShell || null;
    var C = root.ImpConfig || {};
    var P = C.print && typeof C.print === 'object' ? C.print : {};
    var OPEN = P.Open && typeof P.Open === 'object' ? P.Open : {};
    var PRE = { title: '', date: '', eventId: 0, detailId: 0, product: '' };   // the plan prefill (boot)

    function $(id) { return document.getElementById(id); }
    var esc = root.ImpUi.esc;
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function clone(v) { return JSON.parse(JSON.stringify(v)); }
    function int(v) { var n = parseInt(v, 10); return isFinite(n) && n > 0 ? n : 0; }

    var notices = $('impp-notices');
    if (!SC || !PC || !Paint || !Core || !Api) {
        if (notices) notices.innerHTML = '<div class="imp-msg imp-msg-error"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><p>Flyers couldn\'t start. Reload the page to try again.</p></div>';
        return;
    }
    Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });
    if (Fonts && C.fontsUrl) Fonts.configure({ fontsUrl: C.fontsUrl });

    var SCOPE = String(C.scope || 'a');
    var LEVEL = ['park', 'kingdom', 'amtgard'].indexOf(P.Level) >= 0 ? P.Level : (SCOPE.charAt(0) === 'p' ? 'park' : (SCOPE.charAt(0) === 'k' ? 'kingdom' : 'amtgard'));
    var MANAGER = C.role === 'manager';
    var WM = isObj(P.Wordmark) ? P.Wordmark : {};
    var WORDMARK = { rank: String(WM.Rank || ''), name: String(WM.Name || C.scopeName || '') };
    var BRAND = isObj(root.ImpBrand) ? root.ImpBrand : null;
    var FILE = String(C.uir || '') + 'Imp/file/';
    var LOOKS = [['none', 'Original'], ['sepia', 'Sepia'], ['bw', 'Black & white'], ['tint', 'One-color wash'], ['duotone', 'Two-color photo']];
    var ARROW_LABELS = { '': 'No arrow', left: 'Left', right: 'Right', up: 'Up', down: 'Down', up_left: 'Up and left', up_right: 'Up and right' };
    var QR_LABELS = { event: "This event's page", scope: 'Our ORK page', website: 'Our website', url: 'Any web address', vcard: 'Contact card', none: 'No code' };
    var TAGLINE_OWN = '__own__';

    var els = {
        root: $('impp-root'), chooser: $('impp-chooser'), studio: $('impp-studio'),
        canvas: $('impp-canvas'), box: $('impp-canvas-box'), area: $('impp-canvas-area'),
        editor: $('impp-editor'), pop: $('impp-pop'), popH: $('impp-pop-h'), popBody: $('impp-pop-body'),
        ppi: $('impp-ppi'), sizesRow: $('impp-sizes-row'), toolbar: $('impp-toolbar'),
        save: $('impp-save'), saveStatus: $('impp-save-status'), saveName: $('impp-save-name'), name: $('impp-name'),
        conflict: $('impp-conflict'), conflictText: $('impp-conflict-text'),
        preflightBtn: $('impp-preflight-btn'), preflight: $('impp-preflight'), preflightList: $('impp-preflight-list'),
        preflightOk: $('impp-preflight-ok'), preflightCount: $('impp-preflight-count'),
        stripList: $('impp-strip-list'), stripNote: $('impp-strip-note'), stripPick: $('impp-strip-pick'), stripQ: $('impp-strip-q'), fitOnly: $('impp-fit-only'),
        draft: $('impp-draft'), draftText: $('impp-draft-text')
    };
    var cctx = els.canvas.getContext('2d');
    var mctx = document.createElement('canvas').getContext('2d');

    var S = {
        doc: null,
        startJson: '',           // the doc the studio opened on (Reset all)
        savedJson: '',           // the doc as last saved or loaded (dirty check)
        draftHeld: false,        // a Restore / Discard offer is open: the stored draft is left alone
        colorLive: null,         // the panel's color input whose native picker is being dragged (refreshPanel leaves its panel alone)
        draftOwned: false,       // this session wrote the stored draft of the current design
        design: { id: 0, name: '', rev: 0, templateSourceId: 0 },
        photos: {},              // id -> SC.photoOf record: the photo map layout, reconcile and preflight read
        photoImgs: {}, sel: 0, spare: [],
        badgeImg: null, badgeDims: null, badgePalette: [], badgeFile: null,
        // short: the counted codes as they print, by target; codes: those made before the first save
        qr: { cache: {}, errors: {}, timer: 0, want: '', inflight: '', short: {}, codes: [] },
        scans: null,             // visits to this design's codes; null before it has one
        event: null, events: null, park: null, eventChanges: [],
        L: null, editing: null, popKey: '', openTool: '', guides: false, gray: false
    };
    var hist = Core.createHistory({ limit: 100, window: 900 });

    // ---- small UI helpers ----

    function isSheet() { return window.matchMedia('(max-width: 700px)').matches; }
    function reduceMotion() { return window.matchMedia('(prefers-reduced-motion: reduce)').matches; }
    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function status(text) { if (els.saveStatus) els.saveStatus.textContent = text || ''; }

    /** One notice in #impp-notices: kind info|warning|error|success, actions [{label, fn, primary}]. -> the element. */
    function notice(key, text, kind, actions) {
        clearNotice(key);
        var div = document.createElement('div');
        div.className = 'imp-msg imp-msg-' + (kind || 'info') + ' impp-notice';
        div.setAttribute('data-notice', key);
        var icon = kind === 'error' || kind === 'warning' ? 'fa-triangle-exclamation' : (kind === 'success' ? 'fa-circle-check' : 'fa-circle-info');
        div.innerHTML = '<i class="fas ' + icon + '" aria-hidden="true"></i><p class="impp-notice-text"></p><span class="impp-notice-actions"></span>'
            + '<button type="button" class="impp-notice-x" aria-label="Dismiss" data-tip="Dismiss"><i class="fas fa-xmark" aria-hidden="true"></i></button>';
        div.querySelector('.impp-notice-text').textContent = text;
        var acts = div.querySelector('.impp-notice-actions');
        (actions || []).forEach(function (a) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'imp-btn imp-btn-sm ' + (a.primary ? 'imp-btn-primary' : 'imp-btn-secondary');
            b.textContent = a.label;
            b.addEventListener('click', function () { a.fn(div); });
            acts.appendChild(b);
        });
        div.querySelector('.impp-notice-x').addEventListener('click', function () { clearNotice(key); });
        notices.appendChild(div);
        return div;
    }
    function clearNotice(key) {
        var old = notices.querySelector('[data-notice="' + key + '"]');
        if (old) old.parentNode.removeChild(old);
        // Answering or dismissing a draft offer lets this session's work be kept again.
        if (old && key === 'draft' && S.draftHeld) { S.draftHeld = false; scheduleDraft(); }
    }
    function failNotice(key, e) { notice(key, (e && e.message) || 'Something went wrong. Please try again.', 'error'); }

    // ---- the doc: one way in (normalize), one way to change (change) ----

    // The photo being worked on (S.sel: its place in doc.photos). With one photo, that one.
    function sel() { return S.doc ? Math.max(0, Math.min(S.sel, S.doc.photos.length - 1)) : 0; }
    function photoRef() { return S.doc && S.doc.photos[sel()] || null; }
    function photoRec() { var r = photoRef(); return r ? S.photos[r.id] || null : null; }
    function multi() { return PC.isMulti(S.doc.layout); }
    function maxPhotos() { return PC.LAYOUTS[S.doc.layout].max || 1; }
    /** The loaded images of doc.photos, by place (null while one loads). */
    function photoImages(doc) { return (doc || S.doc).photos.map(function (p) { return S.photoImgs[p.id] || null; }); }
    function geom() { return PC.pageGeom(S.doc.product, S.doc.orient); }

    /**
     * Changes the doc: mut(copy) edits a copy (or returns a new doc), which is
     * normalized and recorded as one undo step (steps with the same key inside
     * the history window merge, so typing is one step). -> true when it changed.
     */
    function change(mut, key) {
        if (!S.doc) return false;
        var before = JSON.stringify(S.doc);
        var d = clone(S.doc);
        var r = mut(d);
        var next = PC.normalizeDoc(r && typeof r === 'object' ? r : d);
        var after = JSON.stringify(next);
        if (after === before) return false;
        S.doc = next;
        hist.record(before, after, key || null, Date.now());
        afterChange();
        return true;
    }
    function afterChange(keepPanel) {
        syncHistory();
        saveState();
        dlStale();
        scheduleDraft();
        qrSync();
        badgeSync();
        photoSync();
        fontSync();
        redraw();
        if (!keepPanel) refreshPanel();
        planSync();
        publishSync();
    }
    function setDoc(doc, record) {
        var next = PC.normalizeDoc(doc);
        if (record && S.doc) hist.record(JSON.stringify(S.doc), JSON.stringify(next), null, Date.now());
        S.doc = next;
        afterChange();
    }
    function syncHistory() {
        $('impp-undo').disabled = !hist.canUndo();
        $('impp-redo').disabled = !hist.canRedo();
    }
    function undo() {
        var prev = hist.undo(JSON.stringify(S.doc));
        if (prev === null) return;
        S.doc = JSON.parse(prev);
        afterChange();
    }
    function redo() {
        var next = hist.redo(JSON.stringify(S.doc));
        if (next === null) return;
        S.doc = JSON.parse(next);
        afterChange();
    }
    function isDirty() { return !!S.doc && JSON.stringify(S.doc) !== S.savedJson && !SC.sameDoc(S.doc, JSON.parse(S.savedJson || 'null')); }

    // ---- drawing ----

    var view = { key: '', cssW: 0, cssH: 0, k: 1, T: null };
    var rafId = 0;

    function layoutCtx(doc) {
        var t = SC.qrTarget((doc || S.doc).qr);
        return {
            level: LEVEL, wordmark: WORDMARK, badge: S.badgeDims, photos: S.photos,
            qr: t ? S.qr.short[JSON.stringify(t)] || S.qr.cache[JSON.stringify(t)] || null : null
        };
    }
    function layoutOf(doc) { return PC.layout(doc, layoutCtx(doc), Paint.measurer(mctx, doc.style)); }

    function footH() { var f = els.area.querySelector('.impp-canvas-foot'); return f ? f.offsetHeight : 0; }

    function fitCanvas() {
        var g = geom(), T = g.trim;
        var cs = getComputedStyle(els.area);
        var areaW = els.area.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
        var top = els.box.getBoundingClientRect().top;
        var maxH = phone.on() ? phone.room() - (footH() ? footH() + 6 : 0) : Math.max(380, Math.min(window.innerHeight - Math.max(top, 0) - 56, 1400));
        var w = Math.max(160, Math.min(areaW, 1400));
        var h = w * T.h / T.w;
        if (h > maxH) { h = maxH; w = h * T.w / T.h; }
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        view.cssW = Math.round(w);
        view.cssH = Math.round(h);
        els.canvas.style.width = view.cssW + 'px';
        els.canvas.style.height = view.cssH + 'px';
        els.canvas.width = Math.round(view.cssW * dpr);
        els.canvas.height = Math.round(view.cssH * dpr);
        view.k = els.canvas.width / T.w;
        view.T = T;
        view.key = S.doc.product + '|' + S.doc.orient + '|' + Math.round(areaW) + '|' + (isSheet() ? 1 : 0);
    }

    function draw() {
        rafId = 0;
        if (!S.doc || els.studio.hidden) return;
        var g = geom();
        if (view.key.indexOf(S.doc.product + '|' + S.doc.orient + '|') !== 0 || !view.T) fitCanvas();
        var L = layoutOf(S.doc);
        S.L = L;
        var T = view.T;
        cctx.setTransform(1, 0, 0, 1, 0, 0);
        cctx.clearRect(0, 0, els.canvas.width, els.canvas.height);
        var fd = Paint.forDoc(S.doc,
            { photo: photoImages(), badge: S.badgeImg },
            { scale: view.k, view: { x: 0, y: 0, w: T.w, h: T.h }, qr: 'draw', look: true, guides: S.guides, photocopy: S.gray });
        Paint.paint(cctx, L, fd.assets, fd.opts);
        drawPlaces(L);
        if (S.editing) placeEditor();
        if (S.popKey) placePop();
        els.canvas.setAttribute('aria-label', 'Flyer preview, ' + PC.PRODUCTS[g.product].label + ', ' + g.orient + ': ' + PC.words(L).join(' · '));
        syncPpi(L);
        syncPreflight(L);
        syncCopyNotes(L);
        syncToolValues();
        syncJob();
        scheduleSizes();
        stripSync();
    }
    function redraw() { if (!rafId) rafId = window.requestAnimationFrame(draw); }

    // On the preview only: "+ Add a photo" on an empty place, and a ring round
    // the photo being worked on while the Photo tool is open.
    function drawPlaces(L) {
        if (!multi()) return;
        var k = view.k, u = Math.min(els.canvas.width, els.canvas.height) / 100;
        L.items.forEach(function (it) {
            if (it.kind !== 'photo') return;
            var x = Math.max(it.x, 0) * k, y = Math.max(it.y, 0) * k;
            var w = Math.min(it.x + it.w, L.trim.w) * k - x, h = Math.min(it.y + it.h, L.trim.h) * k - y;
            cctx.save();
            if (it.print) {   // about its own centre, as it is painted
                cctx.translate(it.print.cx * k, it.print.cy * k);
                cctx.rotate(it.print.angle * Math.PI / 180);
                cctx.translate(-it.print.cx * k, -it.print.cy * k);
            }
            if (it.empty) {
                if (!it.print && !it.mask) {   // a loose print or a cut-out already shows as blank
                    cctx.fillStyle = '#ffffff';
                    cctx.fillRect(x, y, w, h);
                    cctx.strokeStyle = '#5b6472';
                    cctx.lineWidth = Math.max(1, u * 0.4);
                    cctx.setLineDash([u * 1.6, u * 1.2]);
                    cctx.strokeRect(x + u * 1.5, y + u * 1.5, w - u * 3, h - u * 3);
                }
                cctx.fillStyle = '#3b4351';
                cctx.textAlign = 'center';
                cctx.textBaseline = 'middle';
                var px = Math.max(12 * els.canvas.width / view.cssW, u * 4), words = '+ Add a photo';
                cctx.font = '600 ' + px + 'px "Open Sans", sans-serif';
                if (cctx.measureText(words).width > w - u * 5) words = '+';
                cctx.fillText(words, x + w / 2, y + h / 2);
            } else if (S.openTool === 'photo' && it.ref === sel()) {
                var lw = Math.max(2, u * 0.6);
                cctx.lineWidth = lw * 2;
                cctx.strokeStyle = '#ffffff';
                cctx.strokeRect(x + lw, y + lw, w - 2 * lw, h - 2 * lw);
                cctx.lineWidth = lw;
                cctx.strokeStyle = '#2563eb';
                cctx.strokeRect(x + lw / 2, y + lw / 2, w - lw, h - lw);
            }
            cctx.restore();
        });
    }

    // The live resolution line (PS-11): the least sharp of the photos.
    function syncPpi(L) {
        var worst = null;
        (L.items || []).forEach(function (it) {
            if (it.kind !== 'photo') return;
            var ref = S.doc.photos[it.ref], rec = ref ? S.photos[ref.id] : null;
            var ppi = rec ? PC.effectivePpi(rec, ref, { w: it.w, h: it.h }) : 0;
            if (ppi && (!worst || ppi < worst.ppi)) worst = { ppi: ppi, ref: it.ref };
        });
        var text = '';
        if (worst) {
            var band = PC.ppiBand(worst.ppi, L.cls);
            text = (S.doc.photos.length > 1 ? 'Photo ' + (worst.ref + 1) + ': ' : '') + SC.ppiLine(worst.ppi, band);
            els.ppi.setAttribute('data-band', band);
        } else {
            els.ppi.removeAttribute('data-band');
        }
        if (els.ppi.textContent !== text) els.ppi.textContent = text;
        els.ppi.hidden = !text;
    }

    // "Ready to print?" (PS-20): the count on the button and the list.
    var lastFlightKey = '';
    function preflightList(L) {
        return PC.preflight(S.doc, L, {
            today: today(), photos: S.photos, qr: layoutCtx().qr, badge: S.badgeFile || S.badgeDims, badgeState: badgeLoader.state(), eventChanges: S.eventChanges
        });
    }
    function syncPreflight(L) {
        var list = preflightList(L);
        var key = JSON.stringify(list);
        if (key === lastFlightKey) return;
        lastFlightKey = key;
        var blocks = list.filter(function (f) { return f.level === 'block'; }).length;
        els.preflightCount.hidden = !list.length;
        els.preflightCount.textContent = String(list.length);
        els.preflightCount.className = 'impp-count' + (blocks ? ' is-block' : ' is-warn');
        els.preflightCount.setAttribute('aria-label', list.length === 1 ? '1 thing to check' : list.length + ' things to check');
        els.preflightOk.hidden = list.length > 0;
        els.preflightList.innerHTML = list.map(function (f, i) {
            return '<li class="impp-flight impp-flight-' + esc(f.level) + '"><button type="button" class="impp-flight-btn" data-flight="' + i + '">'
                + '<i class="fas ' + (f.level === 'block' ? 'fa-circle-xmark' : 'fa-triangle-exclamation') + '" aria-hidden="true"></i>'
                + '<span class="rp-sr-only">' + (f.level === 'block' ? 'Must fix: ' : 'Check: ') + '</span>'
                + '<span>' + esc(f.message) + '</span></button></li>';
        }).join('');
        els.preflightList.__items = list;
    }
    // A preflight line opens the tool that fixes it.
    var TARGET_TOOL = {
        credit: 'photo', photo: 'photo', qr: 'qr', qrurl: 'qr', badge: 'shield', date: 'details', time: 'details', place: 'details',
        title: 'details', tagline: 'details', fee: 'details', host: 'details', schedule: 'details', claim: 'details', claims: 'details',
        extra: 'details', footer: 'details', cta: 'qr', sign: 'details', wordmark: 'shield', rank: 'shield', name: 'shield', day: 'details', mon: 'details'
    };
    els.preflightList.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-flight]');
        if (!b) return;
        var f = (els.preflightList.__items || [])[+b.getAttribute('data-flight')];
        if (!f) return;
        if (f.code === 'contrast_low') { openTool('color'); return; }
        if (f.code === 'event_changed') { openTool('details'); return; }
        openTool(TARGET_TOOL[f.target] || 'details');
    });
    // "See it photocopied": what a black-and-white copy loses, while the toggle is on.
    var copyNotes = $('impp-copy-notes'), copyList = $('impp-copy-list'), lastCopyKey = '';
    function syncCopyNotes(L) {
        if (!copyNotes || !copyList) return;
        var list = S.gray ? PC.photocopyFindings(L) : [];
        var key = S.gray ? JSON.stringify(list) : '';
        if (key === lastCopyKey) return;
        lastCopyKey = key;
        copyNotes.hidden = !S.gray;
        copyList.innerHTML = list.length
            ? list.map(function (f) {
                return '<li><button type="button" class="impp-copy-fix" data-copy-fix="1"><span>' + esc(f.message) + '</span>'
                    + '<span class="impp-copy-act">Change the colors</span></button></li>';
            }).join('')
            : '<li class="impp-copy-ok"><i class="fas fa-circle-check" aria-hidden="true"></i><span>Every line of words stays readable on a copy.</span></li>';
    }
    if (copyList) copyList.addEventListener('click', function (ev) {
        if (ev.target.closest('[data-copy-fix]')) openTool('color');
    });
    els.preflightBtn.addEventListener('click', function () {
        var open = els.preflight.hidden;
        els.preflight.hidden = !open;
        els.preflightBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    // ---- the size thumbnails under the canvas ----

    var sizesTimer = 0;
    function familyOf(product) { return (PC.PRODUCTS[product] || {}).family || 'us'; }
    function sizesFor(doc) {
        var fam = familyOf(doc.product);
        return PC.PRODUCT_KEYS.filter(function (k) {
            return PC.PRODUCTS[k].family === fam && PC.switchProduct(doc, k).product === k;
        });
    }
    function scheduleSizes() {
        clearTimeout(sizesTimer);
        sizesTimer = setTimeout(renderSizes, 250);
    }
    function renderSizes() {
        if (!S.doc) return;
        var fam = familyOf(S.doc.product);
        document.querySelectorAll('input[name="impp-family"]').forEach(function (r) { r.checked = r.value === fam; });
        var keys = sizesFor(S.doc);
        var sig = keys.join(',') + '|' + S.doc.product;
        if (els.sizesRow.getAttribute('data-sig') !== sig) {
            els.sizesRow.setAttribute('data-sig', sig);
            els.sizesRow.innerHTML = keys.map(function (k) {
                var p = PC.PRODUCTS[k];
                return '<button type="button" class="impp-size" data-product="' + esc(k) + '" aria-pressed="' + (k === S.doc.product ? 'true' : 'false') + '">'
                    + '<canvas class="impp-size-thumb" width="72" height="72" aria-hidden="true"></canvas>'
                    + '<span class="impp-size-name">' + esc(p.label) + '</span><span class="impp-size-dim">' + esc(p.size) + '</span></button>';
            }).join('');
        }
        els.sizesRow.querySelectorAll('.impp-size').forEach(function (b) {
            var k = b.getAttribute('data-product');
            var cv = b.querySelector('canvas');
            thumbOf(cv, PC.switchProduct(S.doc, k));
        });
    }
    function thumbOf(cv, d) {
        try { Paint.thumb(cv, d, layoutCtx(d), { photo: photoImages(d), badge: S.badgeImg }); } catch (e) { /* a thumbnail is a nicety */ }
    }
    $('impp-sizes-all').addEventListener('click', function () { openTool('size'); });
    els.sizesRow.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-product]');
        if (!b) return;
        setProduct(b.getAttribute('data-product'));
    });
    document.querySelectorAll('input[name="impp-family"]').forEach(function (r) {
        r.addEventListener('change', function () {
            if (!r.checked) return;
            try { localStorage.setItem('imp.print.paper', r.value); } catch (e) { /* private mode */ }
            change(function (d) { return PC.switchFamily(d, r.value); }, null);
        });
    });
    function setProduct(k) {
        change(function (d) { return PC.switchProduct(d, k); }, null);
    }

    // ---- assets: the photo, the badge, the faces, the QR code ----

    var photoWant = {};
    function photoSync() {
        S.doc.photos.forEach(function (p) {
            var id = p.id;
            if (S.photoImgs[id] || photoWant[id]) return;
            photoWant[id] = true;
            ImpFile.loadImage(FILE + id + '.display').catch(function () { return ImpFile.loadImage(FILE + id + '.thumb'); }).then(function (img) {
                S.photoImgs[id] = img;
                redraw();
                if (S.openTool === 'layout') layoutThumbs();
            }, function () {
                if (S.doc.photos.some(function (x) { return x.id === id; })) {
                    notice('photo-load', "This photo couldn't be loaded. Check your connection, or choose another photo.", 'warning');
                }
            }).then(function () { delete photoWant[id]; });
        });
    }

    /**
     * The badge's file: the event's heraldry when chosen; else the brand's
     * mark (picked or primary) in the version that suits the ground, its
     * master file (spec §7.3); else the phoenix. -> {url, w, h} (w, h: the
     * file's own size when the brand knows it).
     */
    function badgeSource(style) {
        var st = style || S.doc.style;
        if (st.badge.mark === 'event' && S.event && S.event.heraldry) return { url: S.event.heraldry, w: 0, h: 0 };
        if (BRAND && BC && typeof BC.brandMarkFor === 'function') {
            var ground = st.mono ? '#ffffff' : (st.fill.stops[0] || SC.NAVY);
            var m = BC.brandMarkFor(BRAND, ground, { print: true, mono: !!st.mono, markId: st.badge.mark && st.badge.mark !== 'event' ? st.badge.mark : null });
            var f = m && m.file;
            if (f && (f.master || f.url)) return { url: String(f.master || f.url), w: +f.w || 0, h: +f.h || 0 };
        }
        return { url: String(C.phoenix || ''), w: 0, h: 0 };
    }
    var badgeFileOf = { w: 0, h: 0 };   // the size the brand gives for the mark being loaded
    var badgeLoader = ImpFile.markLoader({
        fallback: C.phoenix,
        onLoad: function (img, state) {
            var known = state === 'ok' ? badgeFileOf : { w: 0, h: 0 };
            S.badgeImg = img;
            S.badgeDims = img ? { w: img.naturalWidth, h: img.naturalHeight } : null;
            S.badgeFile = img ? { w: known.w || img.naturalWidth, h: known.h || img.naturalHeight } : null;
            S.badgePalette = img ? heraldryColors(img) : [];
            if (S.openTool === 'style') refreshPanel(true);
            redraw();
        }
    });
    // Loads the mark the design uses now; retry: again even if it just failed.
    function badgeSync(retry) {
        if (!S.doc) return;
        var src = badgeSource();
        badgeFileOf = src;
        badgeLoader.want(src.url, retry);
    }
    window.addEventListener('online', function () { badgeSync(true); });
    // The heraldry's own colors, tuned for a band (Image Studio's "From your heraldry").
    function heraldryColors(img) {
        try {
            var w = img.naturalWidth || img.width, h = img.naturalHeight || img.height;
            var k = Math.min(1, 96 / Math.max(w, h));
            var cv = document.createElement('canvas');
            cv.width = Math.max(1, Math.round(w * k));
            cv.height = Math.max(1, Math.round(h * k));
            var x = cv.getContext('2d', { willReadFrequently: true });
            x.drawImage(img, 0, 0, cv.width, cv.height);
            var data = x.getImageData(0, 0, cv.width, cv.height).data;
            return Core.heraldrySwatches(Core.extractPalette(data, 5)) || [];
        } catch (e) {
            return [];
        }
    }

    var fontWant = '';
    function fontSync() {
        if (!Fonts || !S.doc) return;
        var keys = [S.doc.style.font, S.doc.style.bodyFont];
        var sig = keys.join('|');
        if (sig === fontWant) return;
        fontWant = sig;
        keys.forEach(function (k) {
            if (Fonts.state(k) === 'ready') return;
            Fonts.load(k).then(function () {
                if (Fonts.state(k) === 'failed') notice('font', Fonts.byKey(k).label + " couldn't load, so it shows in Open Sans.", 'warning');
                redraw();
            });
        });
    }

    /**
     * The code as it prints: a counted short link, asked for only when the
     * design is saved or downloaded. When none can be made the code opens the
     * page directly. -> Promise of the QR reply, null without a target.
     */
    function countedQr() {
        var t = SC.qrTarget(S.doc.qr);
        if (!t) return Promise.resolve(null);
        var key = JSON.stringify(t);
        if (S.qr.short[key]) return Promise.resolve(S.qr.short[key]);
        var id = S.design.id;
        return Api.post('ImpPrintAjax/link', { scope: SCOPE, target: t, design_id: id }).then(function (r) {
            if (!r.qr.code) return r.qr;
            if (id === S.design.id) {
                S.qr.short[key] = r.qr;
                if (!id) S.qr.codes.push(r.qr.code);
                S.scans = r.scans;
                if (S.openTool === 'qr') refreshPanel(true);
                redraw();
            }
            return r.qr;
        }, function () {
            if (S.qr.cache[key]) return S.qr.cache[key];
            return Api.post('ImpPrintAjax/qr', { scope: SCOPE, target: t }).then(function (r) { S.qr.cache[key] = r.qr; return r.qr; });
        });
    }
    function forgetLinks() { S.qr.short = {}; S.qr.codes = []; S.scans = null; }
    function scansText() {
        if (S.scans === null || !S.design.id) return '';
        return S.scans === 0 ? 'No scans yet' : S.scans + (S.scans === 1 ? ' scan' : ' scans');
    }

    // The QR code: asked for when the target changes (debounced), cached by target.
    function qrSync() {
        var t = SC.qrTarget(S.doc.qr);
        var key = t ? JSON.stringify(t) : '';
        S.qr.want = key;
        clearTimeout(S.qr.timer);
        if (!key || S.qr.cache[key] || S.qr.errors[key] || S.qr.inflight === key) { syncQrPanel(); return; }
        S.qr.timer = setTimeout(function () {
            S.qr.inflight = key;
            Api.post('ImpPrintAjax/qr', { scope: SCOPE, target: t }).then(function (r) {
                S.qr.cache[key] = r.qr;
                delete S.qr.errors[key];
            }, function (e) {
                if (e && (e.offline || e.signedOut)) failNotice('qr', e);
                else S.qr.errors[key] = (e && e.message) || "That address can't be made into a code.";
            }).then(function () {
                if (S.qr.inflight === key) S.qr.inflight = '';
                syncQrPanel();
                redraw();
            });
        }, 400);
        syncQrPanel();
    }

    // Which part of Style is open; opening one closes the last.
    els.toolbar.addEventListener('toggle', function (ev) {
        var p = ev.target;
        if (!p.open || !p.hasAttribute || !p.hasAttribute('data-part')) return;
        S.stylePart = p.getAttribute('data-part');
        els.toolbar.querySelectorAll('details[data-part][open]').forEach(function (o) { if (o !== p) o.open = false; });
    }, true);

    // ---- on the canvas: drag and pinch the photo, tap to edit ----

    var pointers = {};
    var gesture = null;

    function toLayout(ev) {
        var r = els.canvas.getBoundingClientRect();
        return { x: (ev.clientX - r.left) * view.T.w / r.width, y: (ev.clientY - r.top) * view.T.h / r.height };
    }
    function photoItem() { return S.L ? (S.L.items || []).filter(function (i) { return i.kind === 'photo' && i.ref === sel(); })[0] || null : null; }
    /** The photo at place i is the one to work on. */
    function selectPhoto(i) {
        if (i === sel() || !S.doc.photos[i]) return;
        S.sel = i;
        redraw();
        if (S.openTool === 'photo') refreshPanel(true);
    }

    // Pans the photo by a canvas drag; the focus stays where the crop can actually reach.
    function panBy(dxCss, dyCss) {
        var it = photoItem(), rec = photoRec(), ref = photoRef();
        if (!it || !rec || !ref || !rec.Width) return;
        var crop = PC.photoCrop(rec, ref, it);
        if (!crop) return;
        var perCss = view.T.w / view.cssW;                 // layout px per CSS px
        if (it.print) {   // the drag as the tilted print sees it
            var q = Paint.untilt({ cx: 0, cy: 0, angle: it.print.angle }, dxCss, dyCss);
            dxCss = q.x;
            dyCss = q.y;
        }
        var dxSrc = -dxCss * perCss * crop.w / it.w, dySrc = -dyCss * perCss * crop.h / it.h;
        var n = sel();
        change(function (d) {
            var ax = it.ax === undefined ? 0.5 : it.ax, ay = it.ay === undefined ? 0.5 : it.ay;   // where in its shape the subject sits
            var cx = Math.min(Math.max(crop.x + dxSrc, 0), rec.Width - crop.w) + crop.w * ax;
            var cy = Math.min(Math.max(crop.y + dySrc, 0), rec.Height - crop.h) + crop.h * ay;
            d.photos[n].fx = Math.round(cx / rec.Width * 10000) / 10000;
            d.photos[n].fy = Math.round(cy / rec.Height * 10000) / 10000;
        }, 'photo-move' + n);
    }
    function zoomBy(factor) {
        if (!photoRef()) return;
        var n = sel();
        change(function (d) { d.photos[n] = PC.zoomPhoto(d.photos[n], factor); }, 'photo-zoom' + n);
    }

    els.canvas.addEventListener('pointerdown', function (ev) {
        if (!S.doc || S.editing) return;
        if (ev.pointerType === 'mouse' && ev.button !== 0) return;
        els.canvas.setPointerCapture(ev.pointerId);
        pointers[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
        var ids = Object.keys(pointers);
        if (ids.length === 1) {
            var p = toLayout(ev);
            var it = S.L ? Paint.hit(S.L, p.x, p.y) : null;
            var onPhoto = !!it && it.kind === 'photo' && !it.empty;
            if (onPhoto) selectPhoto(it.ref);
            gesture = { kind: 'pan', onPhoto: onPhoto, sx: ev.clientX, sy: ev.clientY, lx: ev.clientX, ly: ev.clientY, t: Date.now(), moved: false };
        } else if (ids.length === 2) {
            var a = pointers[ids[0]], b = pointers[ids[1]];
            gesture = { kind: 'pinch', d: Math.hypot(a.x - b.x, a.y - b.y) || 1, moved: true };
        }
    });
    els.canvas.addEventListener('pointermove', function (ev) {
        if (!S.doc) return;
        if (!pointers[ev.pointerId]) {
            if (ev.pointerType === 'mouse' && S.L) {
                var p = toLayout(ev), it = Paint.hit(S.L, p.x, p.y);
                els.canvas.style.cursor = !it ? '' : (it.kind === 'photo' && !it.empty ? 'grab' : (it.kind === 'text' && /^text\./.test(it.edit) && it.edit !== 'text.claims' ? 'text' : 'pointer'));
            }
            return;
        }
        pointers[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
        if (!gesture) return;
        if (gesture.kind === 'pan') {
            if (Math.abs(ev.clientX - gesture.sx) > 5 || Math.abs(ev.clientY - gesture.sy) > 5) gesture.moved = true;
            if (gesture.moved && gesture.onPhoto) {
                els.canvas.classList.add('is-dragging');
                panBy(ev.clientX - gesture.lx, ev.clientY - gesture.ly);
            }
            gesture.lx = ev.clientX;
            gesture.ly = ev.clientY;
        } else if (gesture.kind === 'pinch') {
            var ids = Object.keys(pointers);
            if (ids.length < 2) return;
            var a = pointers[ids[0]], b = pointers[ids[1]];
            var dd = Math.hypot(a.x - b.x, a.y - b.y) || 1;
            zoomBy(dd / gesture.d);
            gesture.d = dd;
        }
    });
    function endPointer(ev) {
        if (!pointers[ev.pointerId]) return;
        delete pointers[ev.pointerId];
        var g = gesture;
        if (Object.keys(pointers).length) return;
        gesture = null;
        els.canvas.classList.remove('is-dragging');
        hist.seal();
        if (g && g.kind === 'pan' && !g.moved && ev.type === 'pointerup' && Date.now() - g.t < 700) tapAt(toLayout(ev));
    }
    els.canvas.addEventListener('pointerup', endPointer);
    els.canvas.addEventListener('pointercancel', endPointer);
    els.canvas.addEventListener('wheel', function (ev) {
        if (!S.L || !photoRef()) return;
        var p = toLayout(ev), it = Paint.hit(S.L, p.x, p.y);
        if (!it || it.kind !== 'photo' || it.empty) return;
        ev.preventDefault();
        selectPhoto(it.ref);
        var dy = ev.deltaMode === 1 ? ev.deltaY * 16 : ev.deltaY;
        zoomBy(Math.exp(-dy * 0.0015));
    }, { passive: false });
    els.canvas.addEventListener('keydown', function (ev) {
        if (!S.doc) return;
        var step = ev.shiftKey ? 60 : 15, k = ev.key;
        if (k === 'ArrowLeft') panBy(step, 0);
        else if (k === 'ArrowRight') panBy(-step, 0);
        else if (k === 'ArrowUp') panBy(0, step);
        else if (k === 'ArrowDown') panBy(0, -step);
        else if (k === '+' || k === '=') zoomBy(1.1);
        else if (k === '-' || k === '_') zoomBy(1 / 1.1);
        else if (k === 'Enter') {
            var t = S.L && (S.L.items || []).filter(function (i) { return i.kind === 'text' && (i.edit === 'text.title' || i.edit === 'text.sign.word'); })[0];
            if (t) openEditor(t); else openTool('details');
        } else return;
        ev.preventDefault();
    });

    // What a tap on the canvas does, by the item under it (print-design §8.1, 3).
    var POP_KEYS = ['when', 'place', 'fee', 'schedule', 'text.claims'];
    function tapAt(p) {
        var it = S.L ? Paint.hit(S.L, p.x, p.y) : null;
        if (!it) { closePop(); return; }
        if (it.kind === 'badge') { flipBadge(); return; }
        if (it.kind === 'arrow') { openPop('arrow', it); return; }
        if (it.kind === 'qr') { openTool('qr'); return; }
        if (it.kind === 'photo') { if (it.empty || !isSheet()) openTool('photo'); return; }
        if (it.kind !== 'text') return;
        if (POP_KEYS.indexOf(it.edit) >= 0) openPop(it.edit, it);
        else if (it.edit === 'qr') openTool('qr');
        else if (it.edit === 'credit') openTool('photo');
        else if (it.edit === 'wordmark') openTool('shield');
        else if (/^text\./.test(it.edit)) openEditor(it);
    }
    function flipBadge() {
        change(function (d) { d.style.badge.side = d.style.badge.side === 'right' ? 'left' : 'right'; }, null);
        status('The shield moved to the ' + S.doc.style.badge.side + '.');
    }

    // ---- the inline text editor over the tapped words ----

    var MAX_LEN = { 'text.title': 120, 'text.tagline': 160, 'text.host': 160, 'text.extra': 160, 'text.cta': 80, 'text.footer': 200, 'text.sign.word': 40 };
    function itemFor(path) {
        return S.L ? (S.L.items || []).filter(function (i) { return i.kind === 'text' && i.edit === path; })[0] || null : null;
    }
    function placeEditor() {
        var ed = S.editing;
        var it = itemFor(ed.path) || ed.item;
        if (!it) return;
        var sc = view.cssW / view.T.w;
        var face = it.face === 'title' ? S.doc.style.font : (it.face === 'caps' ? 'open-sans' : S.doc.style.bodyFont);
        var f = Fonts ? Fonts.byKey(face) : { family: 'Open Sans', weight: '400' };
        var st = els.editor.style;
        var b = it.box;
        st.left = (b.x * sc) + 'px';
        st.top = (b.y * sc) + 'px';
        st.width = Math.max(80, b.w * sc) + 'px';
        st.minHeight = Math.max(32, b.h * sc) + 'px';
        st.font = Fonts ? Fonts.css(f, it.px * sc) : (it.px * sc) + 'px "Open Sans", sans-serif';
        st.lineHeight = (it.lineH * sc) + 'px';
        st.textAlign = it.align;
        st.color = it.ink;
        st.background = it.on || '#ffffff';
        st.caretColor = it.ink;
    }
    function openEditor(it) {
        closePop();
        if (isSheet()) closeTool();
        var path = it.edit;
        S.editing = { path: path, item: it, before: String(SC.getPath(S.doc, path) || '') };
        els.editor.value = S.editing.before;
        els.editor.setAttribute('maxlength', String(MAX_LEN[path] || 200));
        els.editor.setAttribute('aria-label', 'Edit the ' + (path === 'text.sign.word' ? 'sign word' : path.replace('text.', '')));
        els.editor.hidden = false;
        placeEditor();
        els.editor.focus();
        els.editor.select();
    }
    function closeEditor(keep) {
        var ed = S.editing;
        if (!ed) return;
        S.editing = null;
        els.editor.hidden = true;
        if (!keep) change(function (d) { SC.setPath(d, ed.path, ed.before); }, 'edit:' + ed.path);
        hist.seal();
        redraw();
        els.canvas.focus({ preventScroll: true });
    }
    els.editor.addEventListener('input', function () {
        if (!S.editing) return;
        var path = S.editing.path;
        var v = els.editor.value.replace(/[\r\n]+/g, ' ');
        if (v !== els.editor.value) els.editor.value = v;
        change(function (d) { SC.setPath(d, path, v); }, 'edit:' + path);
    });
    els.editor.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); closeEditor(true); }
        else if (ev.key === 'Escape') { ev.preventDefault(); closeEditor(false); }
    });
    els.editor.addEventListener('blur', function () { if (S.editing) closeEditor(true); });

    // ---- the in-place editor for structured values ----

    var POP_TITLES = { when: 'Date and time', place: 'Place', fee: 'Site fee', schedule: 'Park days', 'text.claims': 'Good news for new players', arrow: 'Arrow' };
    function openPop(key, it) {
        closeEditor(true);
        S.popKey = key;
        S.popItem = it || null;
        els.popH.textContent = POP_TITLES[key] || '';
        els.popBody.innerHTML = editorHtml(key, 'pop');
        els.popBody.setAttribute('data-editor', key);
        els.pop.hidden = false;
        mountPickers(els.popBody);
        placePop();
        var first = els.popBody.querySelector('input, select, button');
        if (first) first.focus({ preventScroll: true });
    }
    function placePop() {
        if (!S.popKey || isSheet()) { els.pop.style.left = els.pop.style.top = ''; return; }
        var it = S.popItem && S.popItem.kind === 'text' ? (itemFor(S.popItem.edit) || S.popItem) : S.popItem;
        var sc = view.cssW / view.T.w;
        var b = it ? (it.box || { x: it.x, y: it.y, w: it.w, h: it.h }) : { x: 0, y: 0, w: 0, h: 0 };
        var w = els.pop.offsetWidth || 320;
        var left = Math.min(Math.max(0, b.x * sc), Math.max(0, view.cssW - w));
        var top = (b.y + b.h) * sc + 8;
        if (top + els.pop.offsetHeight > view.cssH + 120 && b.y * sc - els.pop.offsetHeight - 8 > 0) top = b.y * sc - els.pop.offsetHeight - 8;
        els.pop.style.left = left + 'px';
        els.pop.style.top = top + 'px';
    }
    function closePop(returnFocus) {
        if (!S.popKey) return;
        unmountPickers(els.popBody);
        S.popKey = '';
        S.popItem = null;
        els.pop.hidden = true;
        els.popBody.innerHTML = '';
        hist.seal();
        if (returnFocus) els.canvas.focus({ preventScroll: true });
    }
    $('impp-pop-done').addEventListener('click', function () { closePop(true); });
    els.pop.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { ev.preventDefault(); closePop(true); } });
    document.addEventListener('pointerdown', function (ev) {
        if (S.popKey && !els.pop.contains(ev.target) && ev.target !== els.canvas && !(ev.target.closest && ev.target.closest('.flatpickr-calendar'))) closePop();
    });

    // ---- editors shared by the pop and the panels ----
    // Every control carries data-f (the field it edits); one handler applies them all.

    var uid = 0;
    function fid(p) { return 'impp-f-' + p + '-' + (++uid); }
    function textField(f, label, value, opts) {
        opts = opts || {};
        var id = fid('t');
        return '<div class="impp-field"><label class="imp-label" for="' + id + '">' + esc(label) + '</label>'
            + '<input type="' + (opts.type || 'text') + '" class="imp-input" id="' + id + '" data-f="' + esc(f) + '" value="' + esc(value) + '"'
            + (opts.max ? ' maxlength="' + opts.max + '"' : '') + (opts.placeholder ? ' placeholder="' + esc(opts.placeholder) + '"' : '')
            + (opts.fp ? ' data-fp="' + opts.fp + '"' : '') + (opts.inputmode ? ' inputmode="' + opts.inputmode + '"' : '')
            + (opts.step ? ' step="' + opts.step + '" min="0"' : '') + ' autocomplete="off">'
            + (opts.hint ? '<p class="imp-hint">' + esc(opts.hint) + '</p>' : '') + '</div>';
    }
    function checkField(f, label, on, opts) {
        opts = opts || {};
        return '<label class="impp-check"><input type="checkbox" data-f="' + esc(f) + '"' + (on ? ' checked' : '') + (opts.disabled ? ' disabled' : '')
            + '><span>' + esc(label) + '</span></label>';
    }
    function segField(f, legend, choices, value) {
        var name = fid('seg');
        return '<fieldset class="imp-fieldset impp-seg-set"><legend class="imp-label">' + esc(legend) + '</legend><div class="imp-segment" role="radiogroup">'
            + choices.map(function (c) {
                return '<label class="imp-seg"><input type="radio" name="' + name + '" data-f="' + esc(f) + '" value="' + esc(c[0]) + '"'
                    + (String(c[0]) === String(value) ? ' checked' : '') + '><span>' + esc(c[1]) + '</span></label>';
            }).join('') + '</div></fieldset>';
    }
    function choiceList(f, legend, choices, value) {
        var name = fid('ch');
        return '<fieldset class="imp-fieldset impp-choices"><legend class="imp-label">' + esc(legend) + '</legend>'
            + choices.map(function (c) {
                return '<label class="impp-choice"><input type="radio" name="' + name + '" data-f="' + esc(f) + '" value="' + esc(c[0]) + '"'
                    + (String(c[0]) === String(value) ? ' checked' : '') + '><span>' + esc(c[1]) + '</span></label>';
            }).join('') + '</fieldset>';
    }
    function selectField(f, label, choices, value) {
        var id = fid('s');
        return '<div class="impp-field"><label class="imp-label" for="' + id + '">' + esc(label) + '</label><select class="imp-input" id="' + id + '" data-f="' + esc(f) + '">'
            + choices.map(function (c) {
                if (c.group) return '<optgroup label="' + esc(c.group) + '">' + c.items.map(opt).join('') + '</optgroup>';
                return opt(c);
            }).join('') + '</select></div>';
        function opt(c) { return '<option value="' + esc(c[0]) + '"' + (String(c[0]) === String(value) ? ' selected' : '') + '>' + esc(c[1]) + '</option>'; }
    }

    /** The editor for a structured value ('when', 'place', 'fee', 'schedule', 'text.claims', 'arrow'). */
    function editorHtml(key) {
        var d = S.doc, w = d.when;
        switch (key) {
            case 'when': {
                var manual = w.mode === 'manual';
                var h = '';
                if (manual) {
                    h += textField('when.manual', 'The date, as it should print', w.manual, { max: 80, hint: "The weekday won't be checked." });
                } else {
                    h += '<div class="impp-row2">' + textField('when.start', 'First day', w.start, { fp: 'date' }) + textField('when.end', 'Last day (optional)', w.end, { fp: 'date' }) + '</div>';
                    h += '<div class="impp-row2">' + textField('when.startTime', w.startTime ? 'Starts at' : 'Add a time', w.startTime, { fp: 'time' })
                        + textField('when.endTime', 'Ends at (optional)', w.endTime, { fp: 'time' }) + '</div>';
                    h += checkField('when.showYear', 'Show the year', w.showYear) + checkField('when.h24', '24-hour times', w.h24);
                }
                h += checkField('when.manualMode', 'Write the date myself', manual);
                return h;
            }
            case 'place':
                return textField('place.name', 'Place name', d.place.name, { max: 120 }) + textField('place.address', 'Street address', d.place.address, { max: 120 })
                    + '<div class="impp-row2">' + textField('place.city', 'City', d.place.city, { max: 120 }) + textField('place.province', 'State or province', d.place.province, { max: 120 }) + '</div>';
            case 'fee': {
                var fee = d.text.fee;
                return '<div class="impp-row2">' + textField('fee.amount', 'Amount', fee ? String(fee.amount) : '', { type: 'number', step: '0.01', inputmode: 'decimal', placeholder: 'No fee' })
                    + textField('fee.label', 'Label', fee ? fee.label : 'Site fee', { max: 40 }) + '</div>'
                    + (fee ? '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="fee-none">No fee line</button>' : '');
            }
            case 'schedule': {
                if (!d.schedule.length) return '<p class="imp-hint">No park days yet. ' + (LEVEL === 'park' ? 'Use "Fill from our park days" in Details.' : '') + '</p>';
                var on = d.schedule.filter(function (s) { return s.on; }).length;
                return '<p class="imp-hint">Up to three show on the flyer.</p>' + d.schedule.map(function (s, i) {
                    var line = PC.scheduleLine(s, w.h24) || 'This park day can\'t be written out';
                    return checkField('sched.' + i, line, s.on, { disabled: !s.on && on >= 3 });
                }).join('');
            }
            case 'text.claims':
                return '<p class="imp-hint">Each one you tick is printed on the flyer. Tick only what is true for your group.</p>' + Object.keys(PC.CLAIMS).map(function (k) {
                    return checkField('claim.' + k, PC.CLAIMS[k], d.text.claims.indexOf(k) >= 0);
                }).join('');
            case 'arrow':
                return choiceList('text.sign.arrow', 'Arrow', PC.ARROWS.map(function (a) { return [a, ARROW_LABELS[a]]; }), d.text.sign.arrow);
            default:
                return '';
        }
    }

    // Flatpickr on the date and time fields (altInput: the human date; the value stays ISO).
    function mountPickers(scope) {
        if (typeof root.flatpickr !== 'function') return;
        scope.querySelectorAll('input[data-fp]').forEach(function (el) {
            var time = el.getAttribute('data-fp') === 'time';
            var opts = time
                ? { enableTime: true, noCalendar: true, dateFormat: 'H:i', altInput: true, altFormat: 'h:i K', allowInput: false }
                : { dateFormat: 'Y-m-d', altInput: true, altFormat: 'D, M j, Y', allowInput: false };
            opts.onChange = function () { setField(el); };
            try { root.flatpickr(el, opts); } catch (e) { /* the plain input still works */ }
            // The visible alt input carries the label's id, so the label still names it.
            if (el._flatpickr && el._flatpickr.altInput) {
                el._flatpickr.altInput.id = el.id + '-alt';
                var lab = scope.querySelector('label[for="' + el.id + '"]');
                if (lab) lab.setAttribute('for', el.id + '-alt');
                if (el.value) el._flatpickr.altInput.setAttribute('data-has', '1');
            }
        });
    }
    function unmountPickers(scope) {
        if (!scope) return;
        scope.querySelectorAll('input[data-fp]').forEach(function (el) { if (el._flatpickr) el._flatpickr.destroy(); });
    }

    /** Applies one control's value to the doc. */
    function setField(el) {
        var f = el.getAttribute('data-f');
        if (!f) return;
        var v = el.type === 'checkbox' ? el.checked : el.value;
        var key = el.type === 'text' || el.type === 'number' || el.type === 'url' || el.type === 'email' || el.type === 'tel' || el.type === 'range' ? f : null;
        var m;
        if (f === 'when.manualMode') {
            change(function (d) {
                d.when.mode = v ? 'manual' : 'auto';
                if (v && !d.when.manual) d.when.manual = PC.dateText(d.when);
            }, null);
            rerenderEditors();
            return;
        }
        if ((m = /^sched\.(\d+)$/.exec(f))) {
            change(function (d) { if (d.schedule[+m[1]]) d.schedule[+m[1]].on = !!v; }, null);
            rerenderEditors();
            return;
        }
        if ((m = /^claim\.(\w+)$/.exec(f))) {
            change(function (d) {
                var c = d.text.claims.filter(function (k) { return k !== m[1]; });
                if (v) c.push(m[1]);
                d.text.claims = c;
            }, null);
            return;
        }
        if (f === 'fee.amount' || f === 'fee.label') {
            change(function (d) {
                var fee = d.text.fee || { amount: 0, label: 'Site fee', symbol: '$' };
                if (f === 'fee.amount') fee.amount = v === '' ? 0 : Number(v);
                else fee.label = v;
                d.text.fee = fee.amount > 0 ? fee : (f === 'fee.label' && d.text.fee ? fee : null);
            }, key);
            return;
        }
        if (f === 'product') { setProduct(v); return; }
        if (f === 'family') {
            try { localStorage.setItem('imp.print.paper', v); } catch (e) { /* private mode */ }
            change(function (d) { return PC.switchFamily(d, v); }, null);
            return;
        }
        if (f === 'orient') { change(function (d) { d.orient = v; var o = PC.layoutsFor(d.product, v, d.job); if (o.indexOf(d.layout) < 0) d.layout = o[0] || d.layout; }, null); return; }
        if (f === 'layout') { setLayout(v); return; }
        if (f === 'style.font' || f === 'style.bodyFont') { change(function (d) { SC.setPath(d, f, v); d.style.fontTouched = true; }, null); return; }
        if (f === 'style.badge.mark') { change(function (d) { d.style.badge.mark = v; d.style.badge.markTouched = true; }, null); return; }
        if (f === 'style.fill.mode') { setFillMode(v); return; }
        if (f === 'style.fill.c2') { change(function (d) { var s = d.style.fill.stops; d.style.fill = { mode: 'custom', stops: [s[0], v], angle: 90 }; d.style.fillTouched = true; }, 'fill-c2'); return; }
        if (f === 'style.titleScale') { change(function (d) { d.style.titleScale = Number(v) / 100; }, key); return; }
        if (f === 'style.look.kind') {
            change(function (d) {
                d.style.look.kind = v;
                if (v === 'tint' && !d.style.look.tint) d.style.look.tint = d.style.fill.stops[0];
            }, null);
            return;
        }
        if (f === 'style.look.brightness' || f === 'style.look.contrast') { change(function (d) { SC.setPath(d, f, Number(v) / 100); }, key); return; }
        if (f === 'photo.zoom') { change(function (d) { if (d.photos[sel()]) d.photos[sel()].zoom = Number(v) / 100; }, key + sel()); return; }
        if (f === 'tagline.pick') {
            if (v === TAGLINE_OWN) { S.taglineOwn = true; refreshPanel(); return; }
            S.taglineOwn = false;
            change(function (d) { d.text.tagline = v; }, null);
            return;
        }
        if (f === 'event.pick') { fillFromEvent(String(v)); return; }
        if (/^qr\./.test(f)) {
            change(function (d) {
                SC.setPath(d, f, v);
                d.qr.touched = true;
                if (f === 'qr.kind' && v === 'event' && !d.qr.eventId) d.qr.eventId = d.fill.eventId || (S.event ? S.event.eventId : 0);
            }, key);
            if (f === 'qr.kind') refreshPanel();
            return;
        }
        if (f === 'when.start' || f === 'when.end' || f === 'when.startTime' || f === 'when.endTime') {
            change(function (d) { SC.setPath(d, f, v); }, key);
            return;
        }
        if (f === 'credit.show' || f === 'when.showYear' || f === 'when.h24' || f === 'style.badge.show' || f === 'style.wordmark' || f === 'style.mono') {
            change(function (d) { SC.setPath(d, f, !!v); }, null);
            return;
        }
        // Plain strings and choices: text.*, place.*, when.manual, style.hero/border/badge.size/badge.side, text.sign.*.
        change(function (d) { SC.setPath(d, f, v); }, key);
    }
    function onFieldEvent(ev) {
        var el = ev.target;
        if (!el || !el.getAttribute || !el.getAttribute('data-f') || (el.hasAttribute('data-fp') && el._flatpickr)) return;
        var typing = el.tagName === 'INPUT' && /^(text|number|url|email|tel|search)$/.test(el.type);
        var live = typing || el.type === 'range' || el.type === 'color';
        if (ev.type === 'input' && !live) return;
        if (ev.type === 'change' && live) return;
        setField(el);
    }
    function rerenderEditors() {
        if (S.popKey) {
            var k = S.popKey, it = S.popItem;
            unmountPickers(els.popBody);
            els.popBody.innerHTML = editorHtml(k);
            mountPickers(els.popBody);
            S.popItem = it;
        }
        refreshPanel();
    }
    function onEditorClick(ev) {
        var b = ev.target.closest && ev.target.closest('[data-act]');
        if (!b) return;
        var act = b.getAttribute('data-act');
        if (act === 'fee-none') { change(function (d) { d.text.fee = null; }, null); rerenderEditors(); }
        else if (actions[act]) actions[act](b);
    }
    [els.popBody, els.toolbar].forEach(function (scope) {
        scope.addEventListener('input', onFieldEvent);
        scope.addEventListener('change', onFieldEvent);
        scope.addEventListener('click', onEditorClick);
    });
    // Panel and pop buttons with data-act (filled in below).
    var actions = {};

    // ---- the tools: one panel open at a time, in place (a bottom sheet on a phone) ----

    var TOOLS = ['size', 'layout', 'details', 'photo', 'style', 'qr'];
    // Style holds five parts, one open at a time; openTool() takes a part's name too.
    var STYLE_PARTS = [['color', 'Color'], ['font', 'Fonts'], ['shield', 'Logo and group name'], ['look', 'Photo look and photocopying'], ['border', 'Border']];
    function panelBody(name) { return $('impp-b-' + name); }

    function openTool(name) {
        if (STYLE_PARTS.some(function (p) { return p[0] === name; })) {
            S.stylePart = name;
            name = 'style';
            if (S.openTool === name) { refreshPanel(true); return; }
        }
        if (S.openTool === name) { refreshPanel(); return; }
        closeTool();
        closePop();
        var p = $('impp-p-' + name), b = $('impp-t-' + name);
        if (!p || !b) return;
        S.openTool = name;
        renderPanel(name);
        redraw();   // the ring round the photo being worked on
        p.hidden = false;
        b.setAttribute('aria-expanded', 'true');
        if (!isSheet()) {
            var list = b.closest('.imp-tools'), tool = b.parentNode;
            var top = tool.offsetTop - list.offsetTop, bottom = top + tool.offsetHeight;
            list.scrollTop = Math.min(top, Math.max(list.scrollTop, bottom - list.clientHeight));
        }
        if (name === 'details') ensureDetailsData();
        if (name === 'qr' && LEVEL === 'park' && !S.park) loadPark(false);
        var within = name === 'style' ? 'details[open] ' : '';
        var first = p.querySelector([within + 'input:checked', within + 'input', within + 'select', within + 'button', 'summary'].join(', '));
        // On a phone, focus in a text field would put the keyboard over the sheet before anything is read.
        if (phone.on()) first = p.querySelector('.imp-sheet-done') || first;
        if (name === 'photo') phone.photos();
        if (first) first.focus({ preventScroll: true });
        sheetHeight();
        phone.measure();
    }
    function closeTool(returnFocus) {
        if (!S.openTool) return;
        var name = S.openTool;
        S.openTool = '';
        redraw();
        S.colorLive = null;
        var p = $('impp-p-' + name), b = $('impp-t-' + name);
        unmountPickers(panelBody(name));
        if (p) p.hidden = true;
        if (b) b.setAttribute('aria-expanded', 'false');
        hist.seal();
        phone.measure();
        if (returnFocus && b) b.focus();
    }
    TOOLS.forEach(function (name) {
        var b = $('impp-t-' + name);
        if (!b) return;
        b.addEventListener('click', function () { if (S.openTool === name) closeTool(); else openTool(name); });
        [b, $('impp-p-' + name)].forEach(function (el) {
            if (el) el.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && S.openTool === name) { ev.preventDefault(); closeTool(true); } });
        });
    });
    // On a phone the sheet closes on a tap outside it.
    document.addEventListener('pointerdown', function (ev) {
        if (!S.openTool || !isSheet()) return;
        var p = $('impp-p-' + S.openTool), b = $('impp-t-' + S.openTool);
        if ((p && p.contains(ev.target)) || (b && b.contains(ev.target))) return;
        if (phone.on() && els.box.contains(ev.target)) return;   // the flyer can be moved with the sheet open
        if (ev.target.closest && ev.target.closest('.flatpickr-calendar')) return;
        closeTool();
    });
    function sheetHeight() {
        els.studio.style.setProperty('--imp-sheet-h', (isSheet() ? els.toolbar.offsetHeight : 0) + 'px');
    }

    /**
     * Re-renders the open panel, unless the person is typing or picking a
     * color in it; focus returns to the same control. A color input's native
     * picker is tracked by S.colorLive, not by focus: Firefox and Safari on a
     * Mac (and iOS) do not focus a color input when it is clicked, and a
     * re-render then would replace the input under its open picker after the
     * first input event. Even a forced refresh (a heraldry or badge load that
     * the drag set off) waits for the picker to close.
     */
    function refreshPanel(force) {
        var name = S.openTool;
        if (!name) return;
        var body = panelBody(name);
        if (S.colorLive) {
            if (S.colorLive.isConnected && body && body.contains(S.colorLive)) return;
            S.colorLive = null;
        }
        var a = document.activeElement;
        var inBody = a && body.contains(a);
        if (!force && inBody && (a.tagName === 'TEXTAREA' || (a.tagName === 'INPUT' && /^(text|number|url|email|tel|search|range|color)$/.test(a.type)))) return;
        var f = inBody ? a.getAttribute('data-f') : null, val = inBody ? a.value : null;
        var custom = inBody && a.hasAttribute('data-act-color');
        renderPanel(name);
        if (f) {
            var same = body.querySelector('[data-f="' + f + '"][value="' + (window.CSS && CSS.escape ? CSS.escape(val) : val) + '"]') || body.querySelector('[data-f="' + f + '"]');
            if (same) same.focus({ preventScroll: true });
        } else if (custom) {
            var cc = body.querySelector('[data-act-color]');
            if (cc) cc.focus({ preventScroll: true });
        }
    }
    function renderPanel(name) {
        var body = panelBody(name);
        if (!body || !S.doc) return;
        unmountPickers(body);
        body.innerHTML = (PANELS[name] || function () { return ''; })();
        mountPickers(body);
        if (name === 'qr') syncQrPanel();
        if (name === 'layout') layoutThumbs();
    }

    function productChoices() {
        return sizesFor(S.doc).map(function (k) { return [k, PC.PRODUCTS[k].label + ' (' + PC.PRODUCTS[k].size + ')']; });
    }
    function orientChoices() {
        var p = PC.PRODUCTS[S.doc.product];
        return (p ? p.orients : []).filter(function (o) { return PC.layoutsFor(S.doc.product, o, S.doc.job).length; })
            .map(function (o) { return [o, o === 'portrait' ? 'Tall' : 'Wide']; });
    }
    // Faces that stay readable at the size of the small print.
    var BODY_FONTS = ['open-sans', 'eb-garamond', 'marcellus-sc', 'im-fell', 'grenze', 'cinzel', 'texturina'];
    /** The title offers every face; the words, the readable ones (and the one in use). */
    function fontChoices(role) {
        if (!Fonts) return [['open-sans', 'Open Sans']];
        var out = [];
        if (BRAND && BRAND.fonts) {
            var mine = [];
            (role === 'body' ? ['body'] : ['title', 'body']).forEach(function (r) {
                var f = BRAND.fonts[r];
                if (f && f.key && !mine.some(function (m) { return m[0] === f.key; })) mine.push([f.key, Fonts.byKey(f.key).label]);
            });
            if (mine.length) out.push({ group: 'Your brand', items: mine });
        }
        Fonts.GROUPS.forEach(function (g) {
            var items = Fonts.FONTS.filter(function (f) { return f.group === g.key && (role !== 'body' || BODY_FONTS.indexOf(f.key) >= 0 || f.key === S.doc.style.bodyFont); }).map(function (f) { return [f.key, f.label]; });
            if (items.length) out.push({ group: g.label, items: items });
        });
        return out;
    }
    function markChoices() {
        var out = [['', LEVEL === 'amtgard' ? 'Our mark' : 'Our heraldry']];
        if (S.event && S.event.heraldry) out.push(['event', "The event's heraldry"]);
        if (BRAND && Array.isArray(BRAND.marks)) BRAND.marks.forEach(function (m, i) {
            if (!m || !m.id || i === 0 || m.internal) return;
            out.push([String(m.id), String(m.name || 'Mark')]);
        });
        return out;
    }
    function qrKinds() {
        var out = [];
        if (PC.JOBS[S.doc.job] && (S.doc.job === 'event_poster' || S.doc.job === 'event_handbill' || S.doc.qr.kind === 'event' || S.doc.fill.eventId)) out.push('event');
        out.push('scope');
        if (LEVEL === 'park' && (S.doc.qr.kind === 'website' || (S.park && S.park.website))) out.push('website');
        out.push('url', 'vcard', 'none');
        return out;
    }
    function swatch(hex, tip) {
        return '<button type="button" class="imp-sw impp-sw" data-act="color" data-hex="' + esc(hex) + '" data-tip="' + esc(tip) + '" aria-label="' + esc(tip)
            + '" aria-pressed="' + (S.doc.style.fill.stops[0] === hex ? 'true' : 'false') + '" style="background:' + esc(hex) + '"></button>';
    }

    function zoomField(ref) {
        return '<div class="impp-field"><label class="imp-label" for="impp-zoom">Zoom</label>'
            + '<input type="range" id="impp-zoom" class="impp-range" min="100" max="400" step="5" data-f="photo.zoom" value="' + Math.round(ref.zoom * 100) + '"></div>';
    }
    // Each layout as a picture of this flyer.
    function layoutCards(legend, keys) {
        return '<fieldset class="imp-fieldset impp-choices"><legend class="imp-label">' + esc(legend) + '</legend><div class="impp-lays">'
            + keys.map(function (k) {
                return '<label class="impp-lay"><input type="radio" class="rp-sr-only" name="impp-layout" data-f="layout" value="' + k + '"' + (k === S.doc.layout ? ' checked' : '') + '>'
                    + '<canvas width="150" height="150" data-lay="' + k + '" aria-hidden="true"></canvas><span>' + esc(PC.LAYOUTS[k].label) + '</span></label>';
            }).join('') + '</div></fieldset>';
    }
    // Shape, edge and pattern: the ones this layout takes, each as a small picture.
    function artCards(kind, legend, options, on) {
        return '<fieldset class="imp-fieldset impp-choices"><legend class="imp-label">' + esc(legend) + '</legend><div class="impp-lays impp-arts">'
            + options.map(function (o) {
                return '<label class="impp-lay"><input type="radio" class="rp-sr-only" name="impp-' + kind + '" data-f="style.' + kind + '" value="' + o.key + '"' + (o.key === on ? ' checked' : '') + '>'
                    + '<canvas class="imp-art-pic" width="160" height="112" data-art="' + kind + '" data-key="' + o.key + '" aria-hidden="true"></canvas><span>' + esc(o.label) + '</span></label>';
            }).join('') + '</div></fieldset>';
    }
    function artPictures(body) {
        var st = S.doc.style, ground = st.fill.stops[0];
        var cols = { ground: ground, accent: st.accent || '#f2b233', light: Core.readableText([ground]).color };
        body.querySelectorAll('canvas[data-art]').forEach(function (cv) {
            var key = cv.getAttribute('data-key');
            root.ImpPostArt.picture(cv, cv.getAttribute('data-art'), key, getComputedStyle(cv).color, cols, Core.SHAPES.filter(function (x) { return x.key === key; })[0]);
        });
    }
    function layoutThumbs() {
        var body = panelBody('layout');
        if (!body) return;
        body.querySelectorAll('canvas[data-lay]').forEach(function (cv) {
            var d = clone(S.doc);
            d.layout = cv.getAttribute('data-lay');
            if (PC.isMulti(d.layout)) d.photos = d.photos.concat(S.spare);
            thumbOf(cv, PC.normalizeDoc(d));
        });
        artPictures(body);
    }
    // The Photo tool on a layout with several: a numbered picture for each, and
    // the controls for the one being worked on.
    function photosPanel() {
        var ps = S.doc.photos, at = sel(), ref = photoRef(), h = '<div class="impp-places" role="group" aria-label="Photos on this flyer">';
        ps.forEach(function (p, i) {
            var rec = S.photos[p.id] || {};
            h += '<button type="button" class="impp-place" data-act="photo-sel" data-ref="' + i + '" aria-pressed="' + (i === at ? 'true' : 'false') + '" aria-label="' + esc('Photo ' + (i + 1) + (rec.Title ? ': ' + rec.Title : '')) + '">'
                + '<img src="' + esc(rec.Thumb || (FILE + p.id + '.thumb')) + '" alt=""><span class="impp-num" aria-hidden="true">' + (i + 1) + '</span></button>';
        });
        if (ps.length < maxPhotos()) h += '<button type="button" class="impp-place impp-place-add" data-act="photo-add"><i class="fas fa-plus" aria-hidden="true"></i><span>Add</span></button>';
        h += '</div>';
        if (ref) {
            h += '<p class="impp-group-h">Photo ' + (at + 1) + '</p>' + zoomField(ref) + '<div class="imp-pop-actions">'
                + act('photo-centre', 'crosshairs', 'Centre on the subject')
                + (at ? act('photo-first', 'arrow-up-wide-short', 'Put first') : '')
                + act('photo-out', 'xmark', 'Take out') + '</div>';
            if (PC.LAYOUTS[S.doc.layout].scatter) h += '<p class="imp-hint">Photos may overlap. Mix them up until you like how they fall.</p>' + act('photo-mix', 'shuffle', 'Mix them up');
        } else h += '<p class="imp-hint">Choose 2 to ' + maxPhotos() + ' photos' + (isSheet() ? '' : ' from the strip') + '. Only photos from the library can go on a flyer.</p>';
        var recs = ps.map(function (p) { return S.photos[p.id]; }).filter(Boolean);
        var must = PC.creditsFor(recs, null), all = PC.creditsFor(recs, { credit: { show: true } });
        if (must) h += '<p class="impp-credit-lock"><i class="fas fa-lock" aria-hidden="true"></i><span>' + (recs.length > 1 ? 'These photos need credit' : 'The photographer asked for credit') + ', so every flyer shows "' + esc(must) + '".</span></p>';
        if (all !== must) h += checkField('credit.show', 'Show "' + all + '"', S.doc.credit.show);
        return h;
        function act(a, icon, text) {
            return '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="' + a + '"><i class="fas fa-' + icon + '" aria-hidden="true"></i>' + text + '</button>';
        }
    }

    var PANELS = {
        size: function () {
            var fam = familyOf(S.doc.product);
            var h = segField('family', 'Paper', [['us', 'US sizes'], ['iso', 'A4 and metric']], fam);
            h += choiceList('product', 'Size', productChoices(), S.doc.product);
            var os = orientChoices();
            if (os.length > 1) h += segField('orient', 'Orientation', os, S.doc.orient);
            return h;
        },
        layout: function () {
            var offered = PC.layoutsFor(S.doc.product, S.doc.orient, S.doc.job);
            var several = offered.filter(PC.isMulti);
            var art = PC.artFor(S.doc), st = S.doc.style;
            var h = !canShuffle() ? '' : '<button type="button" class="imp-btn imp-btn-secondary imp-shuffle-phone" data-act="surprise" aria-describedby="impp-shuffle-hint"><i class="fas fa-dice" aria-hidden="true"></i><span>Surprise me</span></button>'
                + '<p class="imp-hint imp-shuffle-phone" id="impp-shuffle-hint">A new layout, shape and font. Your words, colors and photos stay.</p>';
            h += !several.length ? layoutCards('Layout', offered)
                : layoutCards('One photo, or none', offered.filter(function (k) { return !PC.isMulti(k); })) + layoutCards('Several photos', several);
            if (art.shape) h += artCards('shape', S.doc.photos.length ? 'Shape of the photo' : 'Shape', Core.SHAPES, st.shape);
            if (art.edge) h += artCards('edge', S.doc.layout === 'poster' || S.doc.layout === 'poster_row' ? 'Edge above the details' : 'Edge of the photo', PC.EDGES, art.edge);
            if (art.pattern) h += artCards('pattern', 'Pattern on the color', Core.PATTERNS, st.pattern);
            if (art.ground) h += segField('style.ground', 'Behind the words', [['color', 'Color'], ['paper', 'White paper (saves ink)']], st.ground);
            if (PC.LAYOUTS[S.doc.layout].share && (S.doc.photos.length || art.shape) && (S.doc.orient === 'portrait' || S.doc.layout === 'photo_ends')) {
                h += segField('style.hero', 'Photo share', [['S', 'Smaller'], ['M', 'Medium'], ['L', 'Larger']], S.doc.style.hero);
            }
            h += '<div class="impp-field"><label class="imp-label" for="impp-title-scale">Title size</label>'
                + '<input type="range" id="impp-title-scale" class="impp-range" min="80" max="140" step="5" data-f="style.titleScale" value="' + Math.round(S.doc.style.titleScale * 100) + '"></div>';
            return h;
        },
        details: function () {
            var d = S.doc, job = d.job, h = '';
            var evented = job === 'event_poster' || job === 'event_handbill';
            var onCard = geom().cls === 'card';
            if (onCard) h += '<p class="imp-hint">A pocket card prints the title, the day and time, and the code. The code carries the rest.</p>';
            if (evented && LEVEL !== 'amtgard') {
                var evs = S.events;
                h += '<div class="impp-group" id="impp-event-fill"><p class="impp-group-h">Fill from an event</p>';
                if (evs === null) h += '<p class="imp-hint">Loading your events…</p>';
                else if (!evs.length) h += '<p class="imp-hint">No upcoming events at ' + esc(C.scopeName || 'this group') + '. Fill in the details yourself.</p>';
                else {
                    h += selectField('event.pick', 'Event', [['0', 'Choose an event']].concat(evs.map(function (e) {
                        return [String(e.id) + ':' + String(e.detail_id), e.name + (e.start ? ' · ' + SC.shortDate(e.start) : '') + (e.draft ? ' (draft)' : '')];
                    })), d.fill.kind === 'event' ? d.fill.eventId + ':' + d.fill.detailId : '0');
                }
                h += '</div>';
            }
            if (job === 'recruit' && LEVEL === 'park') {
                h += '<div class="impp-group"><p class="impp-group-h">Fill from our park days</p>'
                    + '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="park-fill"><i class="fas fa-calendar-week" aria-hidden="true"></i>'
                    + (d.fill.kind === 'park' ? 'Fill again from the ORK' : 'Fill from the ORK') + '</button>';
                if (d.schedule.length) h += editorHtml('schedule');
                h += '</div>';
            }
            if (job === 'site_sign') {
                var word = d.text.sign.word;
                var known = PC.SIGN_WORDS.indexOf(word) >= 0;
                h += selectField('text.sign.word', 'Sign', PC.SIGN_WORDS.map(function (w) { return [w, w]; }).concat(known ? [] : [[word, word]]), word);
                h += textField('text.sign.word', 'Or your own word', word, { max: 40 });
                h += editorHtml('arrow');
            } else {
                h += textField('text.title', job === 'table_sign' ? 'Headline' : 'Title', d.text.title, { max: 120, placeholder: 'Your headline' });
                var own = S.taglineOwn || (d.text.tagline && PC.TAGLINES.indexOf(d.text.tagline) < 0);
                h += selectField('tagline.pick', 'One line that says what Amtgard is', [['', 'None']].concat(PC.TAGLINES.map(function (t) { return [t, t]; })).concat([[TAGLINE_OWN, 'Write my own']]),
                    own ? TAGLINE_OWN : d.text.tagline);
                if (own) h += textField('text.tagline', 'Your line', d.text.tagline, { max: 160 });
            }
            if (job !== 'site_sign' && !onCard) h += '<div class="impp-group"><p class="impp-group-h">Good news for new players</p>' + editorHtml('text.claims') + '</div>';
            if (evented || job === 'custom') h += '<div class="impp-group"><p class="impp-group-h">Date and time</p>' + editorHtml('when') + '</div>';
            if (evented || job === 'recruit' || job === 'custom') h += '<div class="impp-group"><p class="impp-group-h">Place</p>' + editorHtml('place') + '</div>';
            if (evented) h += '<div class="impp-group"><p class="impp-group-h">Site fee</p>' + editorHtml('fee') + '</div>';
            if (job !== 'site_sign') {
                h += textField('text.host', 'Who is hosting', d.text.host, { max: 160 });
                h += textField('text.extra', 'One more line', d.text.extra, { max: 160 });
            }
            h += textField('text.footer', 'Small print at the bottom', d.text.footer, { max: 200 });
            return h;
        },
        photo: function () {
            var rec = photoRec(), ref = photoRef();
            if (multi()) return photosPanel();
            if (!rec || !ref) return '<p class="imp-hint">Choose a photo' + (isSheet() ? ' first' : ' from the strip') + '. Only photos from the library can go on a flyer.</p>';
            var h = zoomField(ref);
            h += '<div class="imp-pop-actions"><button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="photo-centre"><i class="fas fa-crosshairs" aria-hidden="true"></i>Centre on the subject</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="photo-none"><i class="fas fa-ban" aria-hidden="true"></i>No photo</button></div>';
            if (rec.CreditRequired) {
                h += '<p class="impp-credit-lock"><i class="fas fa-lock" aria-hidden="true"></i><span>The photographer asked for credit, so every flyer shows "' + esc(Core.creditLine(rec.Credit)) + '".</span></p>';
            } else if (rec.Credit) {
                h += checkField('credit.show', 'Show "' + Core.creditLine(rec.Credit) + '"', S.doc.credit.show);
            }
            if (PC.layoutsFor(S.doc.product, S.doc.orient, S.doc.job).some(PC.isMulti)) {
                h += '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="photo-several"><i class="fas fa-table-cells-large" aria-hidden="true"></i>Use several photos</button>';
            }
            return h;
        },
        style: function () {
            return STYLE_PARTS.map(function (p) {
                return '<details class="impp-part" data-part="' + p[0] + '"' + ((S.stylePart || 'color') === p[0] ? ' open' : '') + '><summary>' + esc(p[1]) + '</summary>'
                    + '<div class="impp-part-body">' + PANELS[p[0]]() + '</div></details>';
            }).join('');
        },
        shield: function () {
            var st = S.doc.style.badge;
            var h = checkField('style.badge.show', 'Show the logo', st.show);
            if (st.show) {
                var marks = markChoices();
                if (marks.length > 1) h += selectField('style.badge.mark', 'Which logo', marks, st.mark);
                h += segField('style.badge.size', 'Size', [['S', 'Small'], ['M', 'Medium'], ['L', 'Large']], st.size);
                h += segField('style.badge.side', 'Side', [['left', 'Left'], ['right', 'Right']], st.side);
            }
            h += checkField('style.wordmark', 'Show the group name', S.doc.style.wordmark);
            var advice = badgeAdvice();
            if (advice) {
                h += '<p class="impp-advice"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><span>' + esc(advice) + '</span></p>';
                if (st.size !== 'S') h += '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="badge-small">Use the small size</button>';
                var bu = MANAGER && Shell ? Shell.url('brand') : '';
                if (bu) h += ' <a class="impp-link" href="' + esc(bu) + '" data-imp-guard>Add a larger file in Brand</a>';
            }
            return h;
        },
        look: function () {
            var lk = S.doc.style.look;
            var h = choiceList('style.look.kind', 'Look', LOOKS, lk.kind);
            h += '<div class="impp-field"><label class="imp-label" for="impp-bright">Brightness</label><input type="range" id="impp-bright" class="impp-range" min="-50" max="50" step="5" data-f="style.look.brightness" value="' + Math.round(lk.brightness * 100) + '"></div>';
            h += '<div class="impp-field"><label class="imp-label" for="impp-contrast">Contrast</label><input type="range" id="impp-contrast" class="impp-range" min="-50" max="50" step="5" data-f="style.look.contrast" value="' + Math.round(lk.contrast * 100) + '"></div>';
            h += checkField('style.mono', 'Photocopy-friendly (black ink on white)', S.doc.style.mono);
            return h;
        },
        font: function () {
            return selectField('style.font', 'Title', fontChoices('title'), S.doc.style.font) + selectField('style.bodyFont', 'Words', fontChoices('body'), S.doc.style.bodyFont);
        },
        color: function () {
            var floor = BC.brandIsFloor(BRAND);
            var h = '';
            var herald = (S.badgePalette || []).map(function (sw) { return swatch(sw.hex, 'From your heraldry (' + String(sw.raw || sw.hex).toUpperCase() + ')'); }).join('');
            var brandRow = !floor && BC ? BC.brandSwatches(BRAND).map(function (sw) { return swatch(sw.hex, sw.label); }).join('') : '';
            function row(title, body) { return body ? '<p class="imp-pop-sub">' + esc(title) + '</p><div class="imp-swatches impp-swatches">' + body + '</div>' : ''; }
            if (floor) {
                var bu = MANAGER && Shell ? Shell.url('brand') : '';
                h += '<p class="impp-nudge">Your group has no brand colors yet. Pick one from your heraldry.'
                    + (bu ? ' <a class="impp-link" href="' + esc(bu) + '" data-imp-guard>Set up your brand</a>' : '') + '</p>';
                h += row('From your heraldry', herald);
            } else {
                h += row('Your brand', brandRow);
                h += row('From your heraldry', herald);
            }
            h += row('Heraldry colors', Core.TINCTURES.map(function (t) { return swatch(t.hex, t.label + ' (' + t.hint + ')'); }).join(''));
            var cid = fid('c');
            h += '<div class="impp-field impp-custom"><label class="imp-label" for="' + cid + '">Any other color</label><input type="color" id="' + cid + '" class="impp-color" data-act-color="1" value="' + esc(S.doc.style.fill.stops[0]) + '"></div>';
            h += segField('style.fill.mode', 'Background', [['solid', 'Solid'], ['tone', 'Two shades of one color'], ['custom', 'Two colors']], S.doc.style.fill.mode);
            if (S.doc.style.fill.mode === 'custom') {
                var c2 = fid('c2');
                h += '<div class="impp-field"><label class="imp-label" for="' + c2 + '">Second color</label><input type="color" id="' + c2 + '" class="impp-color" data-f="style.fill.c2" value="' + esc(S.doc.style.fill.stops[1] || '#3a6db5') + '"></div>';
            }
            if (S.doc.style.fillTouched) {
                h += '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm imp-pop-reset" data-act="color-reset">' + (floor ? 'Back to navy' : 'Back to brand color') + '</button>';
            }
            return h;
        },
        border: function () {
            return choiceList('style.border', 'Border', [['none', 'None'], ['keyline', 'Thin line'], ['mat', 'White edge (best for home printers)']], S.doc.style.border);
        },
        qr: function () {
            var q = S.doc.qr;
            var h = choiceList('qr.kind', 'The code opens', qrKinds().map(function (k) { return [k, QR_LABELS[k]]; }), q.kind);
            if (q.kind === 'url') h += textField('qr.url', 'Web address', q.url, { type: 'url', max: 300, placeholder: 'https://' });
            if (q.kind === 'event' && S.events && S.events.length && !q.eventId) h += '<p class="imp-hint">Choose the event under Details first.</p>';
            if (q.kind === 'vcard') {
                h += textField('qr.vcard.org', 'Group name', q.vcard.org, { max: 80 }) + textField('qr.vcard.email', 'Email', q.vcard.email, { type: 'email', max: 120 })
                    + textField('qr.vcard.phone', 'Phone', q.vcard.phone, { type: 'tel', max: 30 }) + textField('qr.vcard.url', 'Website', q.vcard.url, { type: 'url', max: 300 });
                h += '<p class="imp-hint">Everyone who scans this gets these details. Use a group email or page, not your personal number.</p>';
            }
            if (q.kind !== 'none' && q.kind !== 'vcard') {
                h += '<p class="imp-hint">' + (S.design.id ? (scansText() ? '<strong>' + scansText() + '.</strong> ' : '') + 'Scans of the printed code are counted. Nothing about who scanned it is kept.'
                    : 'Save the design to see how many times its printed code is scanned.') + '</p>';
            }
            if (q.kind !== 'none') {
                h += segField('qr.size', 'Size', [['S', 'Small'], ['M', 'Medium'], ['L', 'Large']], q.size);
                h += textField('text.cta', 'Words beside the code', S.doc.text.cta, { max: 80 });
            }
            return h;
        }
    };

    // The QR panel's live part: what the code opens, the test link, the server's warnings.
    function syncQrPanel() {
        var opens = $('impp-qr-opens'), link = $('impp-qr-link'), test = $('impp-qr-test'), warn = $('impp-qr-warn');
        if (!opens || !S.doc) return;
        var t = SC.qrTarget(S.doc.qr), key = t ? JSON.stringify(t) : '';
        var r = key ? S.qr.cache[key] : null, err = key ? S.qr.errors[key] : '';
        var url = r && r.kind !== 'vcard' ? String(r.opens || r.payload || '') : '';
        opens.hidden = !r;
        if (r) {
            if (url) { link.textContent = url; link.href = url; link.hidden = false; }
            else {
                var fl = r.fields || {};
                link.hidden = true;
                opens.querySelector('.impp-qr-opens-h').textContent = 'This code saves a contact: ' + [fl.org, fl.email, fl.phone, fl.url].filter(Boolean).join(' · ');
            }
            if (url) opens.querySelector('.impp-qr-opens-h').textContent = 'This code opens:';
        }
        test.hidden = !url;
        if (url) test.href = url;
        var lines = [];
        if (S.doc.qr.kind !== 'none' && !key) lines.push(S.doc.qr.kind === 'event' ? 'Choose the event first.' : (S.doc.qr.kind === 'url' ? 'Type the web address the code should open.' : 'Add a group name and an email, phone or website.'));
        if (err) lines.push(err);
        if (key && !r && !err) lines.push('Making the code…');
        if (r) (r.warnings || []).forEach(function (w) { lines.push(w.message); });
        warn.innerHTML = lines.map(function (l) { return '<li><i class="fas fa-circle-info" aria-hidden="true"></i><span>' + esc(l) + '</span></li>'; }).join('');
    }

    function badgeAdvice() {
        if (!S.L || !S.L.badge || !S.badgeFile) return '';
        var a = PC.badgeAdvice(S.badgeFile.w, S.L.badge.w, S.L.cls);
        if (a.band !== 'soft' && a.band !== 'small') return '';
        return 'Your heraldry is small (' + S.badgeFile.w + ' px). It prints sharp up to ' + a.maxIn + ' in.';
    }

    // What the job has no use for is not shown: a sign prints no photo, and the
    // four claims are asked once, on a new recruiting flyer.
    var claimsBar = $('impp-claims');
    function syncJob() {
        var photos = PC.jobTakesPhoto(S.doc.job);
        els.studio.classList.toggle('impp-nophoto', !photos);
        $('impp-strip').hidden = !photos;
        $('impp-shuffle').hidden = !photos;
        $('impp-t-photo').parentNode.hidden = !photos;
        var ask = !!S.askClaims && S.L.cls !== 'card';
        claimsBar.hidden = !ask;
        if (ask) claimsBar.querySelectorAll('[data-claim]').forEach(function (b) {
            b.setAttribute('aria-pressed', S.doc.text.claims.indexOf(b.getAttribute('data-claim')) >= 0 ? 'true' : 'false');
        });
    }
    claimsBar.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-claim]');
        if (ev.target.closest('#impp-claims-done')) { S.askClaims = false; claimsBar.hidden = true; els.canvas.focus({ preventScroll: true }); return; }
        if (!b) return;
        var k = b.getAttribute('data-claim');
        change(function (d) {
            var i = d.text.claims.indexOf(k);
            if (i >= 0) d.text.claims.splice(i, 1); else d.text.claims.push(k);
        }, null);
    });

    // Short values on the tool rows.
    function syncToolValues() {
        var d = S.doc;
        var vals = {
            size: PC.PRODUCTS[d.product].label,
            layout: (PC.LAYOUTS[d.layout] || {}).label || '',
            details: '',
            photo: d.photos.length > 1 ? d.photos.length + ' photos' : photoRec() ? photoRec().Title || 'Library photo' : 'None',
            style: '',
            qr: (S.scans > 0 && S.design.id ? scansText() : '') || QR_LABELS[d.qr.kind] || ''
        };
        TOOLS.forEach(function (k) {
            var el = $('impp-v-' + k);
            if (!el) return;
            if (k === 'style') {
                el.innerHTML = '<span class="imp-swatch" style="background:' + esc(d.style.fill.stops[0]) + '"></span> ' + esc(Fonts ? Fonts.byKey(d.style.font).label : '');
                return;
            }
            if (el.textContent !== vals[k]) el.textContent = vals[k];
        });
    }

    function setFillMode(mode) {
        change(function (d) {
            var s = d.style.fill.stops;
            d.style.fill = mode === 'custom' ? { mode: 'custom', stops: [s[0], s[1] || '#3a6db5'], angle: 90 } : { mode: mode, stops: [s[0]], angle: mode === 'tone' ? 0 : d.style.fill.angle };
            d.style.fillTouched = true;
        }, null);
    }
    actions.color = function (b) {
        var hex = b.getAttribute('data-hex');
        change(function (d) {
            var s = d.style.fill.stops.slice();
            s[0] = hex;
            d.style.fill = { mode: d.style.fill.mode, stops: d.style.fill.mode === 'custom' ? s : [hex], angle: d.style.fill.angle };
            d.style.fillTouched = true;
        }, null);
    };
    actions['color-reset'] = function () {
        change(function (d) {
            d.style.fillTouched = false;
            var b = PC.applyBrand(d, BC.brandIsFloor(BRAND) ? null : BRAND, false);
            d.style.fill = b.style.fill;
            d.style.accent = b.style.accent;
            d.style.fillTouched = false;
        }, null);
    };
    els.toolbar.addEventListener('input', function (ev) {
        var el = ev.target;
        if (!el || !el.hasAttribute || !el.hasAttribute('data-act-color')) return;
        var hex = String(el.value || '').toLowerCase();
        change(function (d) {
            var s = d.style.fill.stops.slice();
            s[0] = hex;
            d.style.fill = { mode: d.style.fill.mode, stops: d.style.fill.mode === 'custom' ? s : [hex], angle: d.style.fill.angle };
            d.style.fillTouched = true;
        }, 'fill-custom');
    });
    // While a color picker is open the panel is left alone, whatever has focus:
    // the first input event marks the input live (capture phase, so before the
    // Custom handler above and the Second color field's setField re-render
    // anything), and refreshPanel skips that panel while it is. Dragging paints
    // the canvas live. When the picker closes ('change'), the mark clears and
    // the panel catches up: the swatches' aria-pressed and the "Back to brand
    // color" button. Focus stays on the color control.
    els.toolbar.addEventListener('input', function (ev) {
        var el = ev.target;
        if (el && el.tagName === 'INPUT' && el.type === 'color') S.colorLive = el;
    }, true);
    els.toolbar.addEventListener('change', function (ev) {
        var el = ev.target;
        if (!el || el.tagName !== 'INPUT' || el.type !== 'color') return;
        if (S.colorLive === el) S.colorLive = null;
        if (S.openTool !== 'style') return;
        var body = panelBody('style');
        if (body && body.contains(el)) refreshPanel(true);
    });
    // A picker dragged back to its starting color closes with no 'change'; the
    // next press or key anywhere else ends the live mark (the panel catches up
    // at its next refresh, not now, so the press's own click still lands).
    function endColorLive(ev) {
        if (S.colorLive && ev.target !== S.colorLive) S.colorLive = null;
    }
    document.addEventListener('pointerdown', endColorLive, true);
    document.addEventListener('keydown', endColorLive, true);
    actions['photo-centre'] = function () {
        var rec = photoRec(), n = sel();
        if (!rec) return;
        change(function (d) { d.photos[n].fx = rec.FocalX; d.photos[n].fy = rec.FocalY; d.photos[n].zoom = 1; }, null);
    };
    actions['photo-none'] = function () { choosePhoto(0); };
    actions['photo-several'] = function () { setLayout('photo_grid'); phone.photos('pick'); };
    actions['photo-sel'] = function (b) { selectPhoto(int(b.getAttribute('data-ref'))); };
    actions['photo-add'] = function () {
        if (phone.on()) { phone.photos('pick'); return; }
        var free = els.stripList.querySelector('.impp-tile[data-photo][aria-pressed="false"]:not([data-photo="0"])');
        if (free) free.focus();
        status('Pick a photo from the strip.');
    };
    actions['photo-first'] = function () {
        var n = sel();
        change(function (d) { d.photos.unshift(d.photos.splice(n, 1)[0]); S.sel = 0; }, null);
    };
    actions['photo-mix'] = function () { change(function (d) { d.style.mix = (d.style.mix + 1) % PC.MIXES; }, null); };
    actions.surprise = surprise;
    actions['photo-out'] = function () { takeOut(sel()); };
    actions['badge-small'] = function () { change(function (d) { d.style.badge.size = 'S'; }, null); };
    actions['park-fill'] = function () { loadPark(true); };

    // ---- the photo strip: library photos only, with print-fitness badges (PS-10) ----

    var strip = { q: '', page: 0, total: 0, rows: [], loading: false, seq: 0, timer: 0 };
    var FIT_LABELS = { sharp: 'Sharp', fine: 'Fine', soft: 'Blurry', small: 'Too small' };

    // The place the next photo goes in: the last one shown.
    function stripSlot() {
        var it = S.L ? S.L.items.filter(function (i) { return i.kind === 'photo'; }).pop() : null;
        if (it) return { w: it.w, h: it.h, cls: S.L.cls };
        var g = geom();
        return { w: g.trim.w, h: g.trim.h * 0.6, cls: g.cls };
    }
    function loadPhotos(reset) {
        if (reset) { strip.page = 0; strip.rows = []; strip.total = 0; }
        var seq = ++strip.seq;
        strip.loading = true;
        renderStrip();
        return Api.post('ImpPrintAjax/photos', { scope: SCOPE, q: strip.q, page: strip.page + 1, per: 48 }).then(function (r) {
            if (seq !== strip.seq) return;
            strip.page = r.page;
            strip.total = r.total;
            (r.photos || []).forEach(function (row) {
                var rec = SC.photoOf(row);
                if (rec && !strip.rows.some(function (x) { return x.PhotoId === rec.PhotoId; })) strip.rows.push(rec);
            });
        }, function (e) {
            if (seq === strip.seq) failNotice('photos', e);
        }).then(function () {
            if (seq !== strip.seq) return;
            strip.loading = false;
            renderStrip();
            // "Print-ready for this size" keeps fetching until 12 tiles show or the results end.
            if (els.fitOnly.checked && visibleRows().length < 12 && strip.rows.length < strip.total && strip.page < 20) loadPhotos(false);
        });
    }
    function visibleRows() {
        var slot = stripSlot();
        return strip.rows.filter(function (rec) { return !els.fitOnly.checked || PC.photoFitness(rec, slot, slot.cls) !== 'small'; });
    }
    function renderStrip() {
        var slot = stripSlot();
        var on = S.doc.photos.map(function (p) { return p.id; }), several = multi();
        var rows = visibleRows();
        els.stripPick.hidden = !several;
        if (several) els.stripPick.textContent = 'Tap 2 to ' + maxPhotos() + ' photos. ' + (on.length ? on.length + ' chosen.' : 'None chosen yet.');
        var h = '<div class="impp-tile-cell" role="listitem"><button type="button" class="imp-strip-item impp-tile impp-tile-none" data-photo="0" aria-pressed="' + (on.length ? 'false' : 'true') + '">'
            + '<i class="fas fa-ban" aria-hidden="true"></i><span>No photo</span></button></div>';
        h += rows.map(function (rec) {
            var band = PC.photoFitness(rec, slot, slot.cls);
            var at = on.indexOf(rec.PhotoId) + 1;
            var label = (several && at ? 'Photo ' + at + ': ' : '') + (rec.Title || 'Photo') + ', ' + FIT_LABELS[band].toLowerCase() + ' at this size';
            return '<div class="impp-tile-cell" role="listitem"><button type="button" class="imp-strip-item impp-tile" data-photo="' + rec.PhotoId + '" aria-pressed="' + (at ? 'true' : 'false') + '"'
                + ' aria-label="' + esc(label) + '" data-tip="' + esc(label) + '">'
                + '<img src="' + esc(rec.Thumb || (FILE + rec.PhotoId + '.thumb')) + '" alt="" loading="lazy">'
                + (several && at ? '<span class="impp-num" aria-hidden="true">' + at + '</span>' : '')
                + '<span class="impp-fit" data-band="' + esc(band) + '">' + esc(FIT_LABELS[band]) + '</span></button></div>';
        }).join('');
        if (!strip.loading && strip.rows.length < strip.total) h += '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm impp-more" data-more="1">More photos</button>';
        els.stripList.innerHTML = h;
        var note = '';
        if (strip.loading) note = 'Loading photos…';
        else if (!strip.rows.length) note = strip.q ? 'No photos match.' : 'No photos in the library yet.';
        else if (!rows.length) note = 'No photo is large enough for this size. Turn off “Only photos sharp enough” to see them all.';
        els.stripNote.textContent = note;
        els.stripNote.hidden = !note;
    }
    els.stripList.addEventListener('click', function (ev) {
        if (ev.target.closest('[data-more]')) { loadPhotos(false); return; }
        var b = ev.target.closest('[data-photo]');
        if (!b) return;
        choosePhoto(int(b.getAttribute('data-photo')));
    });
    els.stripQ.addEventListener('input', function () {
        clearTimeout(strip.timer);
        strip.timer = setTimeout(function () { strip.q = els.stripQ.value.trim(); loadPhotos(true); }, 300);
    });
    els.fitOnly.addEventListener('change', function () { renderStrip(); if (els.fitOnly.checked) loadPhotos(false); });

    function layoutFor(d, withPhoto) {
        if (d.style.layoutTouched && (withPhoto || !PC.isMulti(d.layout)) && !(withPhoto && !PC.LAYOUTS[d.layout].photo)) return d.layout;
        var offered = PC.layoutsFor(d.product, d.orient, d.job);
        var want = PC.JOBS[d.job].layouts[withPhoto ? 0 : 1];
        return offered.indexOf(want) >= 0 ? want : d.layout;
    }
    /** Another layout. Photos a smaller one leaves out come back with the next that holds them. */
    function setLayout(k) {
        var had = S.doc.photos;
        change(function (d) {
            d.layout = k;
            d.style.layoutTouched = true;
            if (PC.isMulti(k)) d.photos = d.photos.concat(S.spare.filter(function (p) { return S.photos[p.id]; }));   // each once, no more than fit
        }, null);
        var kept = S.doc.photos.map(function (p) { return p.id; });
        S.spare = had.concat(S.spare).filter(function (p) {
            if (kept.indexOf(p.id) >= 0) return false;
            kept.push(p.id);
            return true;
        });
        if (PC.isMulti(k) && S.doc.photos.length < 2) status('This layout holds 2 to ' + maxPhotos() + ' photos. Add them under Photo.');
    }
    // ---- Surprise me ----

    var seenLays = [], turn = 0;
    function canShuffle() { return PC.jobTakesPhoto(S.doc.job); }   // a sign has one layout
    /** Another look for the same words, colors and photos: one step to undo. */
    function surprise() {
        if (!S.doc || !canShuffle()) return;
        closePop();
        // Script faces are left to be chosen by hand: hard to read from across a room.
        var faces = Fonts ? Fonts.FONTS.filter(function (f) { return f.group !== 'script'; }) : [];
        var font = faces.length ? faces[Math.floor(Math.random() * faces.length)].key : '', mine = ++turn;
        Promise.resolve(font ? Fonts.load(font) : null).then(function () {   // never rejects: a face that couldn't load says so in its state
            if (mine !== turn || !S.doc) return;
            var ok = !!font && Fonts.state(font) === 'ready';
            var was = S.doc, best = null, least = Infinity;
            var o = { fonts: ok ? [font] : [], avoid: seenLays.concat(was.layout) };
            // The one that leaves out the fewest words; the first that keeps them all.
            for (var i = 0; i < 12 && least > 0; i++) {
                var d = PC.shuffleLook(was, o), L = layoutOf(d), lost = L.cut.length * 3 + L.dropped.length + (L.creditBlocked ? 20 : 0);
                if (lost < least) { least = lost; best = d; }
            }
            seenLays = seenLays.concat(best.layout).slice(-4);
            hist.seal();
            change(function () { return best; }, null);
            hist.seal();   // press it twice, undo twice
            status('New look: ' + PC.LAYOUTS[best.layout].label + '. Your words, colors and photos are the same. Undo brings the last look back.');
        });
    }
    function takeOut(i) {
        S.sel = Math.max(0, i - 1);
        change(function (d) { d.photos.splice(i, 1); }, null);
        renderStrip();
    }
    // Several photos: a tap adds one, or takes out one that is on. On a full
    // flyer the new one takes the place of the photo being worked on.
    function togglePhoto(id, rec) {
        var at = S.doc.photos.map(function (p) { return p.id; }).indexOf(id);
        S.spare = [];
        if (at >= 0) { takeOut(at); status('Took out photo ' + (at + 1) + '.'); return; }
        var full = S.doc.photos.length >= maxPhotos(), n = full ? sel() : S.doc.photos.length;
        S.sel = n;
        change(function (d) { d.photos[n] = { id: id, fx: rec.FocalX, fy: rec.FocalY, zoom: 1 }; }, null);
        status((full ? 'This layout holds ' + maxPhotos() + ' photos, so this one took the place of photo ' + (n + 1) + '. Undo puts it back.' : 'Added photo ' + (n + 1) + '.')
            + (rec.CreditRequired ? ' It needs credit, so the flyer names ' + rec.Credit + '.' : ''));
        renderStrip();
    }
    function choosePhoto(id) {
        clearNotice('photo-load');
        if (!id) {
            S.spare = [];
            change(function (d) { d.photos = []; d.layout = layoutFor(d, false); }, null);
        } else {
            var rec = S.photos[id] || strip.rows.filter(function (x) { return x.PhotoId === id; })[0];
            if (!rec) return;
            S.photos[id] = rec;
            if (multi()) { togglePhoto(id, rec); return; }
            S.spare = [];
            change(function (d) {
                d.photos = [{ slot: 'hero', id: id, fx: rec.FocalX, fy: rec.FocalY, zoom: 1 }];
                d.layout = layoutFor(d, true);
            }, null);
            if (rec.CreditRequired) status('This photo needs credit, so the flyer shows "' + Core.creditLine(rec.Credit) + '".');
        }
        renderStrip();
    }

    // ---- reading the ORK: events, one event, the park ----

    /** The group's upcoming events, read once. -> Promise of the list ([] on a failure, which is said). */
    function loadEvents() {
        if (S.events) return Promise.resolve(S.events);
        if (S.eventsLoading) return S.eventsLoading;
        S.eventsLoading = Api.post('ImpPrintAjax/events', { scope: SCOPE }).then(function (r) {
            return r.events || [];
        }, function (e) {
            failNotice('events', e);
            return [];
        }).then(function (list) {
            S.events = list;
            S.eventsLoading = null;
            return list;
        });
        return S.eventsLoading;
    }
    function ensureDetailsData() {
        var evented = S.doc.job === 'event_poster' || S.doc.job === 'event_handbill';
        if (evented && S.events === null && LEVEL !== 'amtgard' && !S.eventsLoading) {
            loadEvents().then(function () {
                if (S.openTool === 'details') refreshPanel(true);
            });
        }
    }
    function fetchEvent(eventId, detailId) {
        return Api.post('ImpPrintAjax/event', { scope: SCOPE, event_id: eventId, detail_id: detailId || 0 }).then(function (r) {
            return SC.eventOf(r.event);
        });
    }
    function fillFromEvent(v) {
        var parts = String(v).split(':');
        var id = int(parts[0]), det = int(parts[1]);
        if (!id) return;
        status('Filling from the event…');
        fetchEvent(id, det).then(function (ev) {
            if (!ev) return;
            S.event = ev;
            S.eventChanges = [];
            clearNotice('event-changed');
            change(function (d) { return PC.applyEvent(d, ev); }, null);
            status('Filled from ' + ev.name + '.');
            if (ev.draft) notice('event-draft', 'This event is still a draft. People who look it up won\'t see it until it\'s published.', 'warning');
        }, function (e) { status(''); failNotice('event', e); });
    }
    function loadPark(apply) {
        return Api.post('ImpPrintAjax/park', { scope: SCOPE }).then(function (r) {
            S.park = SC.parkOf(r.park);
            if (apply && S.park) {
                change(function (d) { return PC.applyPark(d, S.park); }, null);
                status(S.park.days.length ? 'Filled the place and park days from the ORK.' : 'Filled the place from the ORK. This park has no park days listed.');
            }
            if (S.openTool === 'qr' || S.openTool === 'details') refreshPanel(true);
            return S.park;
        }, function (e) { if (apply) failNotice('park', e); return null; });
    }
    function fetchPhoto(id) {
        return Api.post('photo', { scope: SCOPE, photo_id: id }).then(function (r) {
            var rec = SC.photoOf(r.photo);
            if (rec && r.photo && r.photo.CanPost !== false) {
                if (!rec.Thumb && r.urls) rec.Thumb = r.urls.thumb;
                S.photos[rec.PhotoId] = rec;
                return rec;
            }
            return null;
        }, function () { return null; });
    }

    function stripSync() {
        var s = stripSlot();
        var sig = Math.round(s.w) + 'x' + Math.round(s.h) + s.cls + '|' + S.doc.layout + '|' + S.doc.photos.map(function (p) { return p.id; }).join(',');
        if (sig === strip.sig) return;
        strip.sig = sig;
        renderStrip();
    }

    // ---- the local draft (one per design, per scope) ----

    var draftTimer = 0;
    function store() { try { return root.localStorage || null; } catch (e) { return null; } }
    function scheduleDraft() {
        clearTimeout(draftTimer);
        draftTimer = setTimeout(writeDraft, 800);
    }
    function writeDraft() {
        var ls = store();
        if (!ls || !S.doc) return;
        var key = SC.draftKey(SCOPE, S.design.id);
        var step = SC.draftStep(isDirty(), S.draftHeld, S.draftOwned);
        try {
            if (step === 'remove') { ls.removeItem(key); S.draftOwned = false; }
            else if (step === 'write') {
                ls.setItem(key, JSON.stringify(SC.draftRecord(S.doc, S.design.id, S.design.rev, S.design.name, new Date().toISOString())));
                S.draftOwned = true;
            }
        } catch (e) { /* storage full or off: the draft is a safety net only */ }
    }
    function readStoredDraft(id) {
        var ls = store();
        try { return ls ? SC.readDraft(ls.getItem(SC.draftKey(SCOPE, id))) : null; } catch (e) { return null; }
    }
    function dropDraft(id) {
        var ls = store();
        try { if (ls) ls.removeItem(SC.draftKey(SCOPE, id)); } catch (e) { /* nothing to do */ }
    }
    function draftWhen(rec) {
        var t = Date.parse(rec.at);
        if (!isFinite(t)) return 'earlier';
        return new Date(t).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }
    /**
     * Offers a stored draft of design `id` with Restore / Discard. Until the
     * person answers (or dismisses the notice) no draft is written or cleared,
     * so a reload before answering still finds it.
     */
    function offerDraft(id, text, restore) {
        notice('draft', text, 'info', [
            { label: 'Restore', primary: true, fn: function () { clearNotice('draft'); restore(); } },
            { label: 'Discard', fn: function () { dropDraft(id); clearNotice('draft'); } }
        ]);
        S.draftHeld = true;
    }
    /** Photos a draft places that can no longer be placed are taken out. -> Promise of [ids gone]. */
    function reconcileDraft(d) {
        var refs = (d.doc.photos || []).map(function (p) { return int(p && p.id); }).filter(Boolean);
        return Promise.all(refs.map(fetchPhoto)).then(function (recs) {
            var gone = refs.filter(function (id, i) { return !recs[i]; });
            if (gone.length) d.doc = PC.reconcile(d.doc, S.photos).doc;
            return gone;
        });
    }
    /**
     * A new design was started (a job, a deep link, a handoff, a copy) while
     * unsaved work from an earlier new design is stored: offer it instead of
     * letting the new start write over it.
     */
    function offerNewDraft() {
        var d = readStoredDraft(0);
        if (!d || SC.sameDoc(PC.normalizeDoc(d.doc), S.doc)) return;
        offerDraft(0, 'You have unsaved work on another new design from ' + draftWhen(d) + '.', function () {
            reconcileDraft(d).then(function (gone) {
                S.design = { id: 0, name: d.name || '', rev: 0, templateSourceId: 0 };
                setDoc(d.doc, true);   // Undo goes back to what this visit started on
                S.savedJson = '';      // restored work is unsaved
                syncSave();
                scheduleDraft();
                if (gone.length) notice('dropped', SC.droppedText(gone), 'warning');
                status('Restored your unsaved work. Undo goes back to the new design.');
            });
        });
    }

    // ---- saving (explicit), conflicts, the leave guard ----

    // The phone editor: the open flyer takes the whole screen (imp-phone.js).
    var phone = root.ImpPhone.editor({
        studio: els.studio, toolbar: els.toolbar, area: els.area, box: els.box,
        back: { label: 'Back to flyers', go: function () { $('impp-phone-back').click(); } },   // a guarded link: asks about unsaved work
        bar: { undo: $('impp-undo'), redo: $('impp-redo'), save: els.save, state: $('impp-save-state') },
        menu: [$('imp-context'), $('impp-gray'), $('impp-guides'), $('impp-reset'), $('imp-help-btn')],
        photos: { strip: $('impp-strip'), pop: $('impp-p-photo'), rule: 'Photos may never show anyone under 18.' },
        sheets: [els.pop, els.saveName],
        msgs: [$('impp-notices'), els.conflict, els.saveStatus],
        finish: {
            label: 'Print', icon: 'fa-print', title: 'Print your flyer', nodes: [els.preflight, els.toolbar.querySelector('.impp-exports')],
            open: function () {
                if (els.preflight.hidden) els.preflightBtn.click();
                if (dl.sheet.hidden && !dl.btn.disabled) dlOpen();
            }
        },
        closeTool: function () { closeTool(); },
        fit: function () { if (S.doc && !els.studio.hidden) { fitCanvas(); draw(); } }
    });

    var saving = false;
    var saveCheck = root.ImpSave.track(els.save, $('impp-save-state'), function () {
        return !S.doc ? '' : !S.design.id ? 'new' : isDirty() ? 'dirty' : 'saved';
    });
    function saveState(now) { if (!saving) saveCheck(now); }   // while saving, the button says so
    function syncSave() {
        els.save.disabled = saving;
        root.ImpSave.label(els.save, S.design.id || phone.on() ? 'Save' : 'Save design');
        var made = PC.PRODUCTS[S.doc.product];
        phone.title(S.design.name || made.label, (S.design.name ? made.label + ', ' : '') + made.size);
        saveState();
        planSync();
        publishSync();
    }
    function save(nameIn, asCopy) {
        if (saving) return Promise.reject(new Error('A save is already running.'));
        if (!S.doc) return Promise.reject(new Error('There is no design to save.'));
        closeEditor(true);
        var id = asCopy ? 0 : S.design.id;
        var name = String(nameIn || S.design.name || SC.defaultName(S.doc, today())).trim().slice(0, 120) || 'Flyer';
        var sent = JSON.stringify(S.doc);
        var links = id || asCopy ? [] : S.qr.codes.slice();
        saving = true;
        syncSave();
        root.ImpSave.saving(els.save, true);
        status('');
        return Api.post('ImpPrintAjax/save', {
            scope: SCOPE, design_id: id, name: name, doc: S.doc, rev: asCopy ? 0 : S.design.rev, template_source_id: S.design.templateSourceId, links: links
        }).then(function (r) {
            var oldId = S.design.id;
            S.design = { id: r.design_id, name: name, rev: r.rev, templateSourceId: S.design.templateSourceId };
            if (asCopy) forgetLinks();
            S.qr.codes = [];
            if (S.scans === null && Object.keys(S.qr.short).length) S.scans = 0;
            countedQr().catch(function () { /* the code opens the page directly */ });
            var dropped = (r.dropped || []).map(Number);
            var strip = function (d) {
                d.photos = d.photos.filter(function (p) { return dropped.indexOf(p.id) < 0; });
                if (!d.photos.length) d.layout = layoutFor(d, false);
                return d;
            };
            // What the server stored is the sent doc less the dropped photos.
            // Anything typed while the save was in flight stays unsaved.
            var stored = dropped.length ? JSON.stringify(PC.normalizeDoc(strip(JSON.parse(sent)))) : sent;
            // Saving removes this design's draft. An unanswered offer of another
            // new design's work is not this design's: it stays stored, offered next time.
            if (oldId || !S.draftHeld) dropDraft(oldId);
            dropDraft(r.design_id);
            S.draftOwned = false;
            S.savedJson = stored;
            clearNotice('draft');
            if (dropped.length) {
                change(strip, null);
                dropped.forEach(function (pid) { delete S.photos[pid]; });
                notice('dropped', SC.droppedText(dropped), 'warning');
            }
            if (isDirty()) scheduleDraft();
            els.conflict.hidden = true;
            if (root.history && root.history.replaceState) {
                try { root.history.replaceState(null, '', String(C.uir || '') + 'ImpPrint/index/' + SCOPE + '&design=' + r.design_id + planQuery()); } catch (e) { /* the URL is a convenience */ }
            }
            // The button says it (below); a copy also has a new name to tell.
            status(asCopy ? 'Saved as "' + name + '".' : '');
            if (Shell && Shell.emit) {
                Shell.emit('designsaved', {
                    module: 'print', designId: r.design_id, title: name, name: name, job: S.doc.job, product: S.doc.product,
                    photoIds: S.doc.photos.map(function (p) { return p.id; })
                });
            }
            return { design_id: r.design_id, rev: r.rev };
        }, function (e) {
            if (e && e.data && e.data.conflict) {
                status('');
                showConflict();
            } else {
                status((e && e.message) || 'The design wasn\'t saved. Please try again.');
            }
            throw e;
        }).then(function (v) {
            saving = false;
            root.ImpSave.done(els.save, asCopy ? false : 'Design saved');
            syncSave();
            saveState(true);
            return v;
        }, function (e) {
            saving = false;
            root.ImpSave.saving(els.save, false);
            syncSave();
            throw e;
        });
    }
    function showConflict() {
        els.conflictText.textContent = SC.conflictText('', '');
        els.conflict.hidden = false;
        Api.post('ImpPrintAjax/get', { scope: SCOPE, design_id: S.design.id }).then(function (r) {
            var at = Date.parse(String(r.design.updated_at || '').replace(' ', 'T'));
            els.conflictText.textContent = SC.conflictText(r.design.updated_by, isFinite(at) ? SC.agoText(Date.now() - at) : '');
        }, function () { /* the plain sentence stands */ });
    }
    $('impp-conflict-copy').addEventListener('click', function () {
        save((S.design.name || SC.defaultName(S.doc, today())) + ' (copy)', true).catch(function () { /* status shows it */ });
    });
    $('impp-conflict-reload').addEventListener('click', function () {
        var id = S.design.id;
        dropDraft(id);
        els.conflict.hidden = true;
        openDesign(id, false);
    });

    function askName() {
        els.name.value = S.design.name || SC.defaultName(S.doc, today());
        els.saveName.hidden = false;
        els.save.hidden = true;
        els.name.focus();
        els.name.select();
    }
    function hideName() {
        els.saveName.hidden = true;
        els.save.hidden = false;
    }
    els.save.addEventListener('click', function () {
        if (!S.design.id && !S.design.name) { askName(); return; }
        save().catch(function () { /* status shows it */ });
    });
    $('impp-name-ok').addEventListener('click', function () {
        var n = els.name.value.trim();
        if (!n) { els.name.focus(); status('Give the design a name.'); return; }
        hideName();
        save(n).catch(function () { /* status shows it */ });
    });
    $('impp-name-cancel').addEventListener('click', function () { hideName(); els.save.focus(); });
    els.name.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); $('impp-name-ok').click(); }
        else if (ev.key === 'Escape') { ev.preventDefault(); $('impp-name-cancel').click(); }
    });

    // ---- the phone sheet's More ----
    //
    // On a phone the fixed sheet is Save, Download and More. More opens the
    // follow-ups (#impp-next) as full-width rows above the sheet's row
    // (.impp-exports.is-more); Escape and choosing a follow-up close it. The
    // list is plain display on desktop, where More is hidden.

    var moreBtn = $('impp-exports-more'), nextList = $('impp-next');
    var exportsEl = moreBtn ? moreBtn.closest('.impp-exports') : null;
    function moreSet(open, focusBack) {
        if (!moreBtn || !exportsEl) return;
        var was = exportsEl.classList.contains('is-more');
        exportsEl.classList.toggle('is-more', !!open);
        moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (!!open !== was) sheetHeight();
        if (!open && focusBack) moreBtn.focus();
    }
    if (moreBtn && exportsEl && nextList) {
        moreBtn.addEventListener('click', function () { moreSet(!exportsEl.classList.contains('is-more'), false); });
        // Choosing a follow-up closes the list. Focus goes back to More only if it
        // is still in the list (the follow-up may have opened a sheet of its own).
        nextList.addEventListener('click', function (ev) {
            if (!ev.target.closest('button') || !exportsEl.classList.contains('is-more')) return;
            var a = document.activeElement;
            moreSet(false, !a || a === document.body || nextList.contains(a));
        });
        exportsEl.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape' || !exportsEl.classList.contains('is-more')) return;
            if (!nextList.contains(ev.target) && ev.target !== moreBtn) return;
            ev.preventDefault();
            moreSet(false, true);
        });
        $('impp-download').addEventListener('click', function () { moreSet(false, false); });
    }

    // ---- the stage bar ----

    $('impp-undo').addEventListener('click', undo);
    $('impp-redo').addEventListener('click', redo);
    $('impp-reset').addEventListener('click', function () {
        if (!S.startJson) return;
        change(function () { return JSON.parse(S.startJson); }, null);
        status('Back to how this flyer started. Undo brings your changes back.');
    });
    $('impp-shuffle').addEventListener('click', surprise);
    $('impp-gray').addEventListener('click', function () {
        S.gray = !S.gray;
        this.setAttribute('aria-pressed', S.gray ? 'true' : 'false');
        redraw();
    });
    $('impp-guides').addEventListener('click', function () {
        S.guides = !S.guides;
        this.setAttribute('aria-pressed', S.guides ? 'true' : 'false');
        redraw();
    });
    // Ctrl/Cmd+S saves the flyer, from a text field too, not the web page.
    document.addEventListener('keydown', function (ev) {
        if (!S.doc || els.studio.hidden || !(ev.ctrlKey || ev.metaKey) || ev.altKey || ev.shiftKey || String(ev.key).toLowerCase() !== 's') return;
        ev.preventDefault();
        if (!ev.repeat && !els.save.hidden) els.save.click();
    });
    document.addEventListener('keydown', function (ev) {
        if (!S.doc || els.studio.hidden || !(ev.ctrlKey || ev.metaKey) || String(ev.key).toLowerCase() !== 'z') return;
        var t = ev.target;
        // Text fields keep their own undo; switches and choices don't have one.
        if (t && (t.tagName === 'TEXTAREA' || t.isContentEditable || (t.tagName === 'INPUT' && /^(text|number|url|email|tel|search)$/.test(t.type)))) return;
        ev.preventDefault();
        if (ev.shiftKey) redo(); else undo();
    });

    // ---- starting: the chooser, a job, a saved design, a handoff ----

    var dirtyRegistered = false;
    function enterStudio(doc, design) {
        S.doc = PC.normalizeDoc(doc);
        S.sel = 0;
        S.spare = [];
        S.design = design || { id: 0, name: '', rev: 0, templateSourceId: 0 };
        forgetLinks();
        S.startJson = S.savedJson = JSON.stringify(S.doc);
        clearNotice('draft');
        S.draftHeld = false;
        S.draftOwned = false;
        hist.clear();
        els.chooser.hidden = true;
        els.studio.hidden = false;
        phone.sync(true);
        if (!dirtyRegistered && Shell && Shell.registerDirty) {
            dirtyRegistered = true;
            Shell.registerDirty('flyer', isDirty);
        }
        view.key = '';
        syncSave();
        dlEnable();
        afterChange();
        sheetHeight();
        if (!strip.page && !strip.loading) loadPhotos(true);
    }
    function remembered() {
        var ls = store();
        try { return ls && ls.getItem('imp.print.paper') === 'iso' ? 'iso' : 'us'; } catch (e) { return 'us'; }
    }
    function isEvented(job) { return job === 'event_poster' || job === 'event_handbill'; }
    /**
     * Starts a job from the chooser or a link. An event job with no event yet
     * takes the group's only upcoming event, or asks which one; it opens blank
     * only when there is none, or a plan item already gave a title.
     */
    function beginJob(job, product) {
        if (!isEvented(job) || LEVEL === 'amtgard' || int(OPEN.event) || int(OPEN.detail) || PRE.title) return startJob(job, product);
        els.chooser.setAttribute('aria-busy', 'true');
        return loadEvents().then(function (list) {
            els.chooser.removeAttribute('aria-busy');
            if (list.length > 1) { askEvent(job, product); return null; }
            return startJob(job, product, list[0]);
        });
    }
    var eventStep = $('impp-events');
    function askEvent(job, product) {
        showChooser();
        els.chooser.classList.add('is-events');
        eventStep.hidden = false;
        S.eventStep = { job: job, product: product };
        $('impp-events-list').innerHTML = S.events.map(function (e, i) {
            return '<li><button type="button" class="impp-event" data-event-i="' + i + '"><span class="impp-event-name">' + esc(e.name) + (e.draft ? ' (draft)' : '') + '</span>'
                + '<span class="impp-event-when">' + esc([SC.shortDate(e.start), e.place].filter(Boolean).join(' · ')) + '</span></button></li>';
        }).join('');
        $('impp-events-h').focus();
    }
    function closeEvents() {
        eventStep.hidden = true;
        els.chooser.classList.remove('is-events');
    }
    eventStep.addEventListener('click', function (ev) {
        var st = S.eventStep;
        if (!st || els.chooser.getAttribute('aria-busy') === 'true') return;
        if (ev.target.closest('#impp-events-back')) {
            closeEvents();
            var from = els.chooser.querySelector('.impp-job[data-job="' + st.job + '"]');
            if (from) from.focus();
            return;
        }
        var b = ev.target.closest('[data-event-i]');
        if (!b && !ev.target.closest('#impp-events-own')) return;
        startJob(st.job, st.product, b ? S.events[+b.getAttribute('data-event-i')] : null).catch(function (e) { failNotice('start', e); });
    });

    /** event: the picked row of the events list, or null. */
    function startJob(job, product, event) {
        var evented = isEvented(job);
        var waits = [];
        var eventId = event ? event.id : int(OPEN.event), detailId = event ? event.detail_id : int(OPEN.detail);
        if (int(OPEN.photo) && !S.startPhoto) waits.push(fetchPhoto(int(OPEN.photo)).then(function (rec) {
            S.startPhoto = rec;
            if (!rec) notice('photo-gone', 'That photo is no longer available. Choose another from the strip.', 'warning');
        }));
        if (evented && (eventId || detailId) && !S.event) waits.push(fetchEvent(eventId, detailId).then(function (ev) { S.event = ev; }, function (e) { failNotice('event', e); }));
        if (job === 'recruit' && LEVEL === 'park' && !S.park) waits.push(loadPark(false));
        els.chooser.setAttribute('aria-busy', 'true');
        return Promise.all(waits).then(function () {
            els.chooser.removeAttribute('aria-busy');
            var doc = PC.newDoc(job, {
                level: LEVEL, scope: SCOPE, photo: S.startPhoto || null, family: remembered(), product: product || '',
                brand: BRAND, event: evented ? S.event : null, park: S.park,
                title: PRE.title, date: PRE.date
            });
            S.askClaims = job === 'recruit';
            enterStudio(doc, null);
            offerNewDraft();
            if (evented && !S.event && LEVEL !== 'amtgard') openTool('details');
            if (S.event && S.event.draft) notice('event-draft', "This event is still a draft. People who look it up won't see it until it's published.", 'warning');
        });
    }
    function openDesign(id, asTemplate) {
        status('');
        els.chooser.setAttribute('aria-busy', 'true');
        return Api.post('ImpPrintAjax/get', { scope: SCOPE, design_id: id }).then(function (r) {
            els.chooser.removeAttribute('aria-busy');
            var photos = {};
            Object.keys(r.photos || {}).forEach(function (k) {
                var rec = SC.photoOf(r.photos[k]);
                if (rec) { if (!rec.Thumb) rec.Thumb = FILE + rec.PhotoId + '.thumb'; photos[rec.PhotoId] = rec; }
            });
            S.photos = photos;
            var rc = PC.reconcile(r.doc, photos);
            var dropped = (r.dropped || []).map(Number);
            rc.dropped.forEach(function (x) { if (dropped.indexOf(x) < 0) dropped.push(x); });
            S.event = r.event ? SC.eventOf(r.event) : null;
            S.eventChanges = r.event_changes || [];
            var dz = r.design;
            var copy = SC.opensAsCopy(dz, asTemplate);
            var design = copy
                ? { id: 0, name: (dz.name + ' for ' + (C.scopeName || '')).trim(), rev: 0, templateSourceId: dz.id }
                : { id: dz.id, name: dz.name, rev: dz.rev, templateSourceId: dz.template_source_id || 0 };
            enterStudio(rc.doc, design);
            if (!copy && r.scans !== undefined) S.scans = r.scans;
            // The stored draft is read and offered before anything (&occ=) can change the doc.
            if (copy) offerNewDraft();
            else {
                var draft = readStoredDraft(design.id);
                if (draft && !SC.sameDoc(PC.normalizeDoc(draft.doc), S.doc)) {
                    // The draft keeps the rev it started from: when someone saved
                    // since, the restore goes back to that rev so Save shows the
                    // conflict bar instead of overwriting their save.
                    var draftRev = SC.restoreRev(draft.rev, design.rev);
                    var savedSince = draftRev !== design.rev;
                    offerDraft(design.id, 'You have unsaved changes to this design from ' + draftWhen(draft) + '.'
                        + (savedSince ? ' This design was saved again since then.' : ''), function () {
                        // Like the other restores: load the draft's photo records (a photo
                        // picked after the save isn't in r.photos) and take out any that
                        // can no longer be placed.
                        reconcileDraft(draft).then(function (gone) {
                            setDoc(draft.doc, true);
                            // Only while this is still the design the draft belongs to.
                            if (S.design && S.design.id === design.id && S.design.rev === design.rev) S.design.rev = draftRev;
                            if (gone.length) notice('dropped', SC.droppedText(gone), 'warning');
                        });
                    });
                }
            }
            if (dropped.length) notice('dropped', SC.droppedText(dropped), 'warning');
            if (r.event_gone) notice('event-gone', 'The event this flyer was made for no longer exists.', 'warning');
            else if (S.eventChanges.length && S.event) {
                var lines = S.eventChanges.map(function (c) { return PC.eventChangeText(c); }).filter(Boolean);
                notice('event-changed', 'The event changed since this design was saved: ' + lines.join('; ') + '.', 'info', [{
                    label: 'Update the flyer', primary: true, fn: function () {
                        change(function (d) { return PC.applyEvent(d, S.event); }, null);
                        S.eventChanges = [];
                        clearNotice('event-changed');
                        status('Updated from the event. Undo puts it back.');
                    }
                }]);
            }
            if (copy) {
                status((dz.can && dz.can.save === false && !dz.is_copy && !asTemplate ? 'Only a manager can change this one. ' : '')
                    + 'This is your own copy. Saving it keeps the original as it is.');
            }
            // A later occurrence (&occ=) is applied at once, unsaved.
            if (!copy && int(OPEN.occ) && S.doc.fill.eventId) {
                fetchEvent(S.doc.fill.eventId, int(OPEN.occ)).then(function (ev) {
                    if (!ev) return;
                    S.event = ev;
                    change(function (d) { return PC.applyEvent(d, ev); }, null);
                    status('Filled with the ' + (ev.start || 'next') + ' date. Save to keep it.');
                }, function (e) { failNotice('event', e); });
            }
        }, function (e) {
            els.chooser.removeAttribute('aria-busy');
            failNotice('design', e);
            showChooser();
        });
    }
    // Image Studio's "Make a flyer from this" (ImpHandoff, imp-handoff.js):
    // taken once (the key is always removed), and only for this scope and
    // the photo in the URL, under ten minutes old. null opens the photo and
    // event from the URL as any deep link does.
    function readHandoff() {
        var H = root.ImpHandoff;
        var store = null;
        try { store = root.sessionStorage || null; } catch (e) { store = null; }
        var h = H.take(store, { now: Date.now(), scope: SCOPE, photoId: int(OPEN.photo), want: 'studio' });
        return isObj(h) ? h : null;
    }
    function startFromHandoff(h) {
        var waits = [];
        var pid = int(h.photoId) || int(OPEN.photo);
        var gone = false;
        // fetchPhoto settles null for a photo that is removed, hidden or not
        // placeable here: the flyer then starts without it, never with a bare id.
        if (pid) waits.push(fetchPhoto(pid).then(function (rec) { S.startPhoto = rec; gone = !rec; }, function () { S.startPhoto = null; gone = true; }));
        if (int(h.eventId)) waits.push(fetchEvent(int(h.eventId), 0).then(function (ev) { S.event = ev; }, function () { S.event = null; }));
        return Promise.all(waits).then(function () {
            var doc = PC.fromHandoff(h, { level: LEVEL, scope: SCOPE, photo: S.startPhoto || null, photoGone: gone, brand: BRAND, event: S.event, family: remembered() });
            enterStudio(doc, null);
            offerNewDraft();
            status('Started from your post.');
            if (gone) notice('photo-gone', 'That photo is no longer available. Choose another from the strip.', 'warning');
        });
    }
    /**
     * The chooser's pictures: each job as it would start for this group (its
     * mark, colors, park days and next event), drawn by the same engine. A
     * picture that can't be drawn leaves the plain sheet.
     */
    function chooserThumbs() {
        if (S.thumbed) return;
        S.thumbed = true;
        var park = null, event = null, badge = null, qr = null;
        function draw() {
            els.chooser.querySelectorAll('.impp-job:not([hidden])').forEach(function (b) {
                var job = b.getAttribute('data-job'), cv = b.querySelector('canvas');
                try {
                    var d = PC.newDoc(job, { level: LEVEL, scope: SCOPE, family: remembered(), brand: BRAND, park: park, event: isEvented(job) ? event : null });
                    if (isEvented(job) && !event) d.text.title = 'Your event';
                    if (job === 'custom') d.text.title = 'Your headline';
                    var ctx = layoutCtx(d);
                    ctx.badge = badge ? { w: badge.naturalWidth, h: badge.naturalHeight } : null;
                    ctx.qr = qr;
                    Paint.thumb(cv, d, ctx, { badge: badge, qr: 'draw' });
                } catch (e) { /* a picture is a nicety */ }
            });
        }
        var first = PC.newDoc('recruit', { level: LEVEL, brand: BRAND });
        var src = badgeSource(first.style).url;
        var reads = [
            src ? ImpFile.loadImage(src).catch(function () { return C.phoenix ? ImpFile.loadImage(C.phoenix) : null; }).then(function (img) { badge = img; }) : null,
            LEVEL === 'park' ? loadPark(false).then(function (p) { park = p; }) : null,
            Api.post('ImpPrintAjax/qr', { scope: SCOPE, target: { kind: 'scope' } }).then(function (r) { qr = S.qr.cache[JSON.stringify({ kind: 'scope' })] = r.qr; }),
            LEVEL === 'amtgard' ? null : loadEvents().then(function (list) {
                return list.length ? fetchEvent(list[0].id, list[0].detail_id).then(function (ev) { event = ev; }) : null;
            })
        ].concat(Fonts ? [first.style.font, first.style.bodyFont].map(function (k) { return Fonts.load(k); }) : []);
        draw();
        reads.forEach(function (p) { if (p) p.then(draw, function () { /* drawn without it */ }); });
    }
    function showChooser() {
        phone.sync(false);
        els.studio.hidden = true;
        els.chooser.hidden = false;
        closeEvents();
        chooserThumbs();
        var offered = PC.jobsFor(LEVEL);
        els.chooser.querySelectorAll('.impp-job').forEach(function (b) { b.hidden = offered.indexOf(b.getAttribute('data-job')) < 0; });
        var draft = readStoredDraft(0);
        els.draft.hidden = !draft;
        if (draft) els.draftText.textContent = 'You have unsaved work from ' + draftWhen(draft) + '.';
        S.chooserDraft = draft;
    }
    els.chooser.addEventListener('click', function (ev) {
        var b = ev.target.closest('.impp-job');
        if (!b || els.chooser.getAttribute('aria-busy') === 'true') return;
        beginJob(b.getAttribute('data-job'), String(OPEN.product || '')).catch(function (e) { failNotice('start', e); });
    });
    $('impp-draft-restore').addEventListener('click', function () {
        var d = S.chooserDraft;
        if (!d) return;
        reconcileDraft(d).then(function (gone) {
            enterStudio(PC.normalizeDoc(d.doc), { id: 0, name: d.name || '', rev: 0, templateSourceId: 0 });
            S.savedJson = '';   // restored work is unsaved
            scheduleDraft();
            if (gone.length) notice('dropped', SC.droppedText(gone), 'warning');
        });
    });
    $('impp-draft-discard').addEventListener('click', function () {
        dropDraft(0);
        els.draft.hidden = true;
        S.chooserDraft = null;
    });

    // ---- the download sheet: print-ready PDF, 300 dpi PNG, share (print-design §9.10) ----
    //
    // Every file goes through ImpPrintExport.prepare(): the photos are read
    // again, the master is fetched, and "Ready to print?" runs; a block or a
    // photo that was taken down stops it. Nothing here can reach a file
    // another way.

    var Ex = root.ImpPrintExport || null;
    var dl = {
        sheet: $('impp-dl'), btn: $('impp-download'), close: $('impp-dl-close'),
        nupRow: $('impp-dl-nup-row'), nup: $('impp-dl-nup'), nupText: $('impp-dl-nup-text'),
        cropRow: $('impp-dl-crop-row'), crop: $('impp-dl-crop'), screens: $('impp-dl-screens'),
        pdf: $('impp-dl-pdf'), png: $('impp-dl-png'), share: $('impp-dl-share'), shareNow: $('impp-dl-share-now'),
        big: $('impp-dl-big'), bigText: $('impp-dl-big-text'), bigSave: $('impp-dl-big-save'), bigCancel: $('impp-dl-big-cancel'),
        progress: $('impp-dl-progress'), bar: $('impp-dl-bar'), status: $('impp-dl-status'),
        error: $('impp-dl-error'), errorText: $('impp-dl-error-text'), errorFix: $('impp-dl-error-fix'),
        done: $('impp-dl-done'), steps: $('impp-dl-steps'), caption: $('impp-dl-caption'), captionText: $('impp-dl-caption-text'),
        copy: $('impp-dl-copy'), saveHint: $('impp-dl-save-hint'), save: $('impp-dl-save'), actions: $('impp-export-actions')
    };
    els.dlShareNow = dl.shareNow;
    var DL = { busy: false, last: null, nupKey: '', share: null, pending: null, fix: null };
    var canShare = !!Ex && Ex.canShareFiles(root.navigator);

    function dlUserError(msg) { var e = new Error(msg); e.user = true; return e; }
    function dlMode() {
        var r = document.querySelector('input[name="impp-dl-mode"]:checked');
        return r && r.value === 'shop' ? 'shop' : 'home';
    }
    function dlNup() { return dlMode() === 'home' && !dl.nupRow.hidden && dl.nup.checked; }
    function dlCrop() { return dlMode() === 'shop' && !!dl.crop && !!dl.cropRow && !dl.cropRow.hidden && dl.crop.checked; }
    // The last download choices (print-design §4): {cropMarks} in 'imp.print.out'.
    function outPrefs() {
        var ls = store();
        try { var o = ls ? JSON.parse(ls.getItem('imp.print.out') || '{}') : {}; return isObj(o) ? o : {}; } catch (e) { return {}; }
    }
    function rememberOut(key, value) {
        var ls = store();
        if (!ls) return;
        var o = outPrefs();
        o[key] = value;
        try { ls.setItem('imp.print.out', JSON.stringify(o)); } catch (e) { /* a nicety */ }
    }
    if (dl.crop) dl.crop.checked = outPrefs().cropMarks === true;
    function dlSay(text) { dl.status.textContent = text || ''; }
    function dlError(msg, fix) {
        DL.fix = fix || null;
        dl.errorText.textContent = msg || '';
        dl.error.hidden = !msg;
        dl.errorFix.hidden = !fix;
        if (fix) dl.errorFix.textContent = fix.label;
    }
    function dlProgress(p) {
        var pct = p && p.total > 0 ? Math.round(100 * Math.min(1, p.done / p.total)) : 0;
        dl.progress.hidden = false;
        dl.bar.style.width = pct + '%';
        dl.progress.setAttribute('aria-valuenow', String(pct));
        if (p && p.text) dlSay(p.text + (pct ? ' ' + pct + '%' : ''));
    }
    function dlBusy(on) {
        DL.busy = on;
        [dl.pdf, dl.png, dl.share, dl.screens].forEach(function (b) { if (b) b.disabled = on; });
        dl.sheet.setAttribute('aria-busy', on ? 'true' : 'false');
        if (!on) dl.progress.hidden = true;
    }
    // The n-up choice: handbills only, Home mode only, on by default (per product).
    function dlSync() {
        if (!S.doc) return;
        var sheet = PC.sheetGeom(S.doc.product);
        var home = dlMode() === 'home';
        dl.nupRow.hidden = !sheet || !home;
        if (sheet && DL.nupKey !== S.doc.product) {
            DL.nupKey = S.doc.product;
            dl.nup.checked = true;
        }
        if (sheet) dl.nupText.textContent = sheet.count + ' to a ' + sheet.paperLabel + ' sheet, with cut lines';
        if (dl.cropRow) dl.cropRow.hidden = home;
        if (dl.screens) dl.screens.hidden = !Ex;
        dl.png.hidden = !home;
        dl.share.hidden = !canShare || !!DL.share;
        dl.shareNow.hidden = !DL.share;
        dl.saveHint.hidden = !isDirty();
    }
    // An edit after a render: the shared file is no longer the flyer on screen.
    function dlStale() {
        if (DL.share) {
            DL.share = null;
            dl.shareNow.hidden = true;
            dl.share.hidden = !canShare;
        }
        if (DL.pending) { DL.pending = null; dl.big.hidden = true; }
        if (!dl.sheet.hidden) dlSync();
    }
    function dlOpen() {
        if (S.openTool) closeTool(false);
        dl.sheet.hidden = false;
        dl.btn.setAttribute('aria-expanded', 'true');
        dlSync();
        var first = document.querySelector('input[name="impp-dl-mode"]:checked');
        if (first) first.focus({ preventScroll: true });
        if (isSheet() && !reduceMotion()) dl.sheet.scrollTop = 0;
    }
    function dlClose(returnFocus) {
        dl.sheet.hidden = true;
        dl.btn.setAttribute('aria-expanded', 'false');
        if (returnFocus) dl.btn.focus({ preventScroll: true });
    }
    function exportCtx() {
        return {
            scope: SCOPE, api: Api,
            fileUrl: function (id, size) { return FILE + id + '.' + size; },
            level: LEVEL, wordmark: WORDMARK,
            badgeImg: S.badgeImg, badgeFile: S.badgeFile, badgeState: badgeLoader.state(),
            fetchQr: countedQr,
            eventChanges: S.eventChanges, today: today(),
            group: WORDMARK.name || C.scopeName || '', title: S.doc.text.title.trim() || S.design.name,
            designId: S.design.id, fonts: Fonts
        };
    }
    /**
     * One export: prepare (every check), then the PDF, the PNG or the JPEG
     * for screens. out: {format: 'pdf'|'png'|'screens', mode, nup, cropMarks,
     * maxBytes}. -> Promise<file>.
     */
    function exportFile(out) {
        out = isObj(out) ? out : {};
        if (!Ex) return Promise.reject(new Error("The file couldn't be made. Reload the page and try again."));
        if (!S.doc) return Promise.reject(new Error('There is no design to export.'));
        closeEditor(true);
        var format = out.format === 'png' || out.format === 'screens' ? out.format : 'pdf';
        var job = null;
        // The file must carry the mark the design asks for, so wait for it.
        badgeSync(true);
        return badgeLoader.settled().then(function () { return Ex.prepare(S.doc, exportCtx()); }).then(function (j) {
            job = j;
            if (format === 'screens') return Ex.screens(j, out.onProgress);
            if (format === 'png') return Ex.png(j, out.onProgress);
            var shop = out.mode === 'shop';
            return Ex.pdf(j, {
                mode: shop ? 'shop' : 'home', nup: !shop && !!out.nup, cropMarks: shop && !!out.cropMarks,
                maxBytes: out.maxBytes > 0 ? out.maxBytes : Ex.MAX_BYTES
            }, out.onProgress);
        }).then(function (file) {
            Ex.release(job);
            file.json = job.json;
            DL.last = file;
            return file;
        }, function (e) {
            if (job) Ex.release(job);
            throw e;
        });
    }
    function sizeText(bytes) {
        return bytes >= 1e6 ? (Math.round(bytes / 1e5) / 10) + ' MB' : Math.max(1, Math.round(bytes / 1e3)) + ' KB';
    }
    // The file reached the person: the printing instructions, the credit to
    // copy, the save nudge, and the shell's 'export' event.
    function delivered(file, how) {
        dlSay((how === 'share' ? 'Shared ' : 'Downloaded ') + file.name + ' (' + sizeText(file.bytes) + ').');
        var lines = file.kind === 'jpeg'
            ? ['This JPEG is ' + (file.width || 1080) + ' pixels wide, for a post, an email or a web page. It is not for printing: use the PDF for that.']
            : PC.instructions(S.doc, { mode: file.mode, nup: file.nup });
        if (file.kind === 'png') lines = ['This PNG is ' + file.dpi + ' dpi at ' + PC.PRODUCTS[file.product].size + '.'].concat(lines);
        if (file.kind === 'pdf' && file.cropMarks) lines = lines.concat(['The cutting marks show the shop where to cut. They are cut off with the edge.']);
        dl.steps.innerHTML = lines.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('');
        dl.caption.hidden = !file.credit;
        dl.captionText.value = file.credit ? Core.captionText(file.credit) : '';
        dl.copy.querySelector('span').textContent = 'Copy';
        dl.saveHint.hidden = !isDirty();
        dl.done.hidden = false;
        Ex.exported(file, { designId: S.design.id });
        if (file.kind === 'pdf') planOfferPdf(file);
        if (isSheet()) dl.done.scrollIntoView({ block: 'nearest', behavior: reduceMotion() ? 'auto' : 'smooth' });
    }
    function exportFailed(e) {
        dl.progress.hidden = true;
        dlSay('');
        if (e && e.gone && e.gone.length) {
            var gone = e.gone.map(Number);
            dlError(e.message, {
                label: 'Remove it', fn: function () {
                    var keep = {};
                    Object.keys(S.photos).forEach(function (k) { if (gone.indexOf(+k) < 0) keep[k] = S.photos[k]; });
                    change(function (d) { return PC.reconcile(d, keep).doc; }, null);
                    gone.forEach(function (id) { delete S.photos[id]; });
                    dlError('');
                    dlSay('The photo was taken out. Choose another photo, or download without one.');
                }
            });
            return;
        }
        if (e && e.user && e.target) {
            dlError(e.message, { label: 'Fix it', fn: function () { dlClose(false); openTool(TARGET_TOOL[e.target] || 'details'); } });
            return;
        }
        dlError(e && e.user ? e.message : (e && e.status !== undefined && e.message ? e.message : "The file couldn't be made. Please try again."));
    }
    function run(format, share) {
        if (DL.busy || !S.doc) return;
        dlError('');
        dl.done.hidden = true;
        dl.big.hidden = true;
        DL.pending = null;
        var snapshot = JSON.stringify(S.doc);
        var mode = format === 'pdf' ? dlMode() : 'home';
        dlBusy(true);
        dlProgress({ done: 0, total: 1, text: 'Checking the design…' });
        exportFile({ format: format, mode: mode, nup: format === 'pdf' && dlNup(), cropMarks: format === 'pdf' && dlCrop(), onProgress: dlProgress }).then(function (file) {
            dlBusy(false);
            file.json = snapshot;
            if (JSON.stringify(S.doc) !== snapshot) throw dlUserError('You changed the flyer while the file was being made. Choose Download again.');
            if (share) {
                var f = new File([file.blob], file.name, { type: file.mime });
                if (!navigator.canShare({ files: [f] })) throw dlUserError("This browser can't share this file. Use Download instead.");
                DL.share = { file: f, meta: file, json: snapshot };
                dl.share.hidden = true;
                dl.shareNow.hidden = false;
                dlSay('Your PDF is ready (' + sizeText(file.bytes) + '). Choose Share now.');
                dl.shareNow.focus({ preventScroll: true });
                return;
            }
            if (file.kind === 'png' && (PC.PRODUCTS[file.product] || {}).cls === 'poster') {
                // A poster PNG is big: say how big before anything downloads.
                DL.pending = file;
                dl.bigText.textContent = 'This PNG is ' + sizeText(file.bytes) + '.';
                dl.big.hidden = false;
                dlSay('');
                dl.bigSave.focus({ preventScroll: true });
                return;
            }
            ImpFile.save(file.blob, file.name);
            delivered(file, 'download');
        }).catch(function (e) {
            dlBusy(false);
            exportFailed(e);
        });
    }

    dl.btn.addEventListener('click', function () { if (dl.sheet.hidden) dlOpen(); else dlClose(true); });
    dl.close.addEventListener('click', function () { dlClose(true); });
    dl.sheet.addEventListener('keydown', function (ev) { if (ev.key === 'Escape' && !DL.busy) { ev.preventDefault(); dlClose(true); } });
    document.querySelectorAll('input[name="impp-dl-mode"]').forEach(function (r) {
        r.addEventListener('change', function () { dlStale(); dlSync(); });
    });
    dl.nup.addEventListener('change', dlStale);
    if (dl.crop) dl.crop.addEventListener('change', function () { rememberOut('cropMarks', dl.crop.checked); dlStale(); });
    if (dl.screens) dl.screens.addEventListener('click', function () { run('screens', false); });
    dl.pdf.addEventListener('click', function () { run('pdf', false); });
    dl.png.addEventListener('click', function () { run('png', false); });
    dl.share.addEventListener('click', function () { run('pdf', true); });
    // Share now hands over the file that already exists, straight from this
    // tap: WebKit needs the tap to be the share's activation, so nothing
    // asynchronous may come before navigator.share.
    els.dlShareNow.addEventListener('click', function () {
        var sh = DL.share;
        if (!sh || sh.json !== JSON.stringify(S.doc)) { dlStale(); return; }
        var data = { files: [sh.file] };
        if (sh.meta.credit) data.text = Core.captionText(sh.meta.credit);
        dlError('');
        var p;
        try {
            p = navigator.share(data);
        } catch (e) {
            dlError(e && e.name === 'NotAllowedError' ? 'Your browser stopped the share. Choose Share again, or use Download.' : "The file couldn't be shared. Use Download instead.");
            return;
        }
        Promise.resolve(p).then(function () {
            DL.share = null;
            dlSync();
            delivered(sh.meta, 'share');
        }, function (e) {
            if (e && e.name === 'AbortError') { dlSay('Share cancelled.'); return; }
            dlError(e && e.name === 'NotAllowedError' ? 'Your browser stopped the share. Choose Share again, or use Download.' : "The file couldn't be shared. Use Download instead.");
        });
    });
    dl.bigSave.addEventListener('click', function () {
        var file = DL.pending;
        DL.pending = null;
        dl.big.hidden = true;
        if (!file || file.json !== JSON.stringify(S.doc)) { dlSay('The flyer changed. Choose Download again.'); return; }
        ImpFile.save(file.blob, file.name);
        delivered(file, 'download');
    });
    dl.bigCancel.addEventListener('click', function () {
        DL.pending = null;
        dl.big.hidden = true;
        dlSay('Nothing was downloaded.');
    });
    dl.errorFix.addEventListener('click', function () { var f = DL.fix; if (f) f.fn(); });
    dl.copy.addEventListener('click', function () {
        var text = dl.captionText.value;
        var done = function () { root.ImpSave.copied(dl.copy); dlSay('Credit copied.'); };
        var fallback = function () { dl.captionText.select(); dlSay('Select the credit and copy it.'); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, fallback);
        else fallback();
    });
    dl.save.addEventListener('click', function () {
        dlClose(false);
        els.save.click();
    });
    // Download stays disabled until the export engine is on the page.
    function dlEnable() {
        if (!Ex) return;
        dl.btn.disabled = false;
    }

    // ---- attach to plan (spec §7.4 item 5; Ruling R43) ----
    //
    // Only when the page was opened for a plan item (ImpConfig.plan, read by
    // ImpPlanLink). Attach only what was saved: both buttons are disabled,
    // with "Save the design first.", while the flyer has unsaved changes or
    // has never been saved; the server checks the design's rev again and
    // records the design's own photos. The PDF offered is the last one
    // downloaded or shared, and only while the flyer is still exactly what
    // it was exported from: any edit hides it until the next export.

    var PLAN_PDF_MAX = 5242880;   // 5 MB, the plan attachment ceiling
    var PL = {
        link: root.ImpPlanLink && typeof root.ImpPlanLink.active === 'function' && root.ImpPlanLink.active() ? root.ImpPlanLink : null,
        btn: $('impp-plan-attach'), note: $('impp-plan-note'), done: $('impp-plan-done'),
        pdfRow: $('impp-plan-pdf-row'), pdfBtn: $('impp-plan-pdf'), pdfNote: $('impp-plan-pdf-note'), pdfDone: $('impp-plan-pdf-done'),
        pdf: null, busy: false
    };
    var planOn = !!(PL.link && PL.btn && PL.note && PL.done && PL.pdfRow && PL.pdfBtn && PL.pdfNote && PL.pdfDone);

    // Set once a PDF attach has carried the handoff's replace id (ImpPlanLink
    // sends it once), so later URLs drop &replace= and a reload adds.
    var planReplaced = false;
    /**
     * The plan handoff's URL parameters for a URL the studio rewrites (after a
     * save): &plan= ties the page to the plan item (a reload keeps "Attach to
     * plan"), &replace= the plan file it replaces, until a PDF attach used it.
     * ImpConfig.plan is the server-checked handoff; '' without one.
     */
    function planQuery() {
        var h = isObj(C.plan) ? C.plan : null;
        if (!h || !(int(h.ItemId) > 0)) return '';
        var rep = int(h.ReplaceAssetId);
        return '&plan=' + int(h.ItemId) + (rep > 0 && !planReplaced ? '&replace=' + rep : '');
    }
    // The flyer on screen is exactly what was last saved.
    function flyerSaved() {
        if (!S.doc || !(S.design.id > 0) || !(S.design.rev > 0) || isDirty()) return false;
        return !(Shell && typeof Shell.isDirty === 'function' && Shell.isDirty());
    }
    function planSync() {
        if (!planOn) return;
        var ok = flyerSaved();
        PL.btn.disabled = !ok || PL.busy || saving;
        PL.note.hidden = ok;
        if (!ok && !PL.busy) PL.done.hidden = true;   // "Attached" no longer describes the edited flyer
        if (PL.pdf && (!S.doc || PL.pdf.json !== JSON.stringify(S.doc))) PL.pdf = null;
        var f = PL.pdf;
        PL.pdfRow.hidden = !f;
        if (!f) { PL.pdfDone.hidden = true; return; }
        var big = !(f.bytes > 0) || f.bytes > PLAN_PDF_MAX;
        PL.pdfBtn.hidden = big;
        PL.pdfBtn.disabled = big || !ok || PL.busy || saving;
        PL.pdfNote.textContent = big ? 'This PDF is over 5 MB. Attach the design instead.' : 'Save the design first.';
        PL.pdfNote.hidden = !big && ok;
    }
    function planOfferPdf(file) {
        if (!planOn) return;
        PL.pdf = file && file.blob && typeof file.json === 'string' ? file : null;
        PL.pdfDone.hidden = true;
        planSync();
    }
    function planFailed(el, e) {
        el.textContent = (e && e.message) || "That didn't attach. Please try again.";
        el.hidden = false;
    }
    function planRun(el, call, onOk) {
        if (PL.busy) return;
        if (!flyerSaved()) { planSync(); return; }
        PL.busy = true;
        el.hidden = true;
        planSync();
        var req;
        try { req = Promise.resolve(call()); } catch (e) { req = Promise.reject(e); }
        req.then(function (reply) {
            if (onOk) onOk(reply);
            PL.link.done(el, 1, !!(reply && reply.ready_ok === true));
        }, function (e) {
            planFailed(el, e);
        }).then(function () {
            PL.busy = false;
            planSync();
        });
    }
    if (planOn) {
        PL.btn.addEventListener('click', function () {
            planRun(PL.done, function () {
                return PL.link.attachDesign({
                    designId: S.design.id, rev: S.design.rev, label: root.ImpPrint.title(),
                    photoIds: root.ImpPrint.photoIds(), formatKey: S.doc.product
                });
            });
        });
        PL.pdfBtn.addEventListener('click', function () {
            var f = PL.pdf;
            if (!f) { planSync(); return; }
            planRun(PL.pdfDone, function () {
                return PL.link.attach({
                    blob: f.blob, kind: 'pdf', origin: 'print', designId: S.design.id, rev: S.design.rev,
                    photoIds: root.ImpPrint.photoIds(), filename: f.name
                });
            }, function () { planReplaced = true; });
        });
    }

    // ---- Publish to Downloads (Print to Press Kit; spec §7.6, Task 83) ----
    //
    // Shown only when the Press Kit is open in this scope (ImpShell.url('press')
    // is not '') and its sheet (ImpPressPublish, imp-press-publish.js) is on
    // the page. Publish only what was saved: the button is disabled, with
    // "Save the design first.", while the flyer has unsaved changes or has
    // never been saved, and the sheet gets the saved design's id and rev (the
    // server refuses any other rev). The PDF is made only when the person
    // taps Publish in the sheet: the home-mode PDF from the normal export
    // path (ImpPrintExport.prepare, so "Ready to print?" and the photo credit
    // rule apply), refused if the flyer changed while the sheet was open.

    var PUB_PDF_MAX = 8388608;   // ImpPressMedia::MAX_BYTES, the sheet's own limit
    var PUB = {
        row: $('impp-publish-row'), btn: $('impp-publish'), note: $('impp-publish-note'), done: $('impp-publish-done')
    };
    function pressUrl() {
        if (!Shell || typeof Shell.url !== 'function') return '';
        try { return String(Shell.url('press') || ''); } catch (e) { return ''; }
    }
    var publishOn = !!(PUB.row && PUB.btn && PUB.note && PUB.done && root.ImpPressPublish
        && typeof root.ImpPressPublish.open === 'function' && pressUrl() !== '');

    function publishSync() {
        if (!publishOn) return;
        var ok = flyerSaved();
        PUB.btn.disabled = !ok || saving;
        PUB.note.hidden = ok;
        if (!ok) PUB.done.hidden = true;
    }
    // The saved flyer's PDF, made only when the sheet asks for it.
    function publishPdf() {
        var savedJson = S.doc ? JSON.stringify(S.doc) : '';
        if (!flyerSaved()) return Promise.reject(new Error('Save the design first.'));
        return exportFile({ format: 'pdf', mode: 'home', nup: false, maxBytes: PUB_PDF_MAX }).then(function (f) {
            if (!S.doc || f.json !== savedJson || !flyerSaved()) throw new Error('Save the design first.');
            return f.blob;
        });
    }
    function publishDone(r) {
        var v = Number(r && r.version) || 1;
        PUB.done.textContent = v > 1 ? 'Published as version ' + v + ' in the Press Kit.' : 'Published to the Press Kit.';
        PUB.done.hidden = false;
    }
    if (PUB.row) PUB.row.hidden = !publishOn;
    if (publishOn) {
        PUB.btn.addEventListener('click', function () {
            if (!flyerSaved()) { publishSync(); return; }
            PUB.done.hidden = true;
            root.ImpPressPublish.open({
                scope: SCOPE,
                designId: root.ImpPrint.designId(),
                rev: root.ImpPrint.rev(),
                title: root.ImpPrint.title(),
                photoIds: root.ImpPrint.photoIds(),
                getPdf: publishPdf,
                onDone: publishDone
            });
        });
        publishSync();
    }

    // ---- "Make the matching post" (Print to Image Studio; spec §7.5, print-design §11.2) ----
    //
    // The flyer's photo, focus, title, date, place, font, fill and look go to
    // Image Studio in sessionStorage (ImpHandoff, from 'print'), written only
    // once leaving is settled, so Stay leaves nothing behind. Without storage
    // Image Studio still opens on the same photo and event. A flyer without a
    // photo makes a post without one (photoId 0).

    var matchBtn = $('impp-matching');
    function imageUrl(query) {
        if (!Shell || typeof Shell.url !== 'function') return '';
        try { return String(Shell.url('image', query) || ''); } catch (e) { return ''; }
    }
    function sessionStore() { try { return root.sessionStorage || null; } catch (e) { return null; } }
    function matchingPost() {
        var H = root.ImpHandoff;
        if (!S.doc) return;
        var lead = S.doc.photos[0], rec = lead ? S.photos[lead.id] : null;   // a post has one photo: the first
        var h = PC.toHandoff(S.doc, rec);
        h.scope = SCOPE;
        if (!rec) h.photoId = 0;   // none, or one that is gone
        var url = imageUrl({ photo: h.photoId || '', event: h.eventId || '', from: 'print' });
        if (!url) return;
        var asked = typeof Shell.confirmLeave === 'function' ? Shell.confirmLeave() : Promise.resolve(true);
        asked.then(function (ok) {
            if (!ok) return;
            H.write(sessionStore(), h, Date.now());
            Shell.go(url);   // leaving is settled: goes without asking again
        });
    }
    if (matchBtn && root.ImpHandoff && imageUrl({})) {
        matchBtn.hidden = false;
        matchBtn.addEventListener('click', matchingPost);
    }

    // ---- for other modules' scripts (seam tasks) ----

    root.ImpPrint = {
        doc: function () { return S.doc ? clone(S.doc) : null; },
        setDoc: function (doc) { if (S.doc) setDoc(doc, true); },
        layout: function () { return S.doc ? (S.L || layoutOf(S.doc)) : null; },
        save: function (name) { return save(name); },
        exportFile: function (out) { return exportFile(out); },
        lastExport: function () { return DL.last; },
        slot: function () { return dl.actions; },
        designId: function () { return S.design.id; },
        rev: function () { return S.design.rev; },
        photoIds: function () { return S.doc ? S.doc.photos.map(function (p) { return p.id; }) : []; },
        title: function () { return S.doc ? (S.doc.text.title.trim() || S.design.name || SC.defaultName(S.doc, today())) : ''; }
    };

    // ---- resize, then go ----

    var resizeTimer = 0;
    function onResize() {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
            if (S.doc && !els.studio.hidden && phone.on() !== isSheet()) { closeTool(); phone.sync(true); syncSave(); }
            sheetHeight();
            if (S.doc && !els.studio.hidden) { fitCanvas(); draw(); }
        }, 80);
    }
    if (root.ResizeObserver) new root.ResizeObserver(onResize).observe(els.area);
    root.addEventListener('resize', onResize);

    (function boot() {
        // Opened for a plan item: the handoff (else the chip) fills a new
        // design's title, date, event and size; an event in the URL first.
        if (!int(OPEN.design) && !int(OPEN.template)) {
            PRE = SC.planPrefill(OPEN, isObj(C.plan) ? C.plan : null, Shell && Shell.context ? Shell.context() : null);
            if (PRE.eventId || PRE.detailId) { OPEN.event = PRE.eventId; OPEN.detail = PRE.detailId; }
            if (PRE.product) OPEN.product = PRE.product;
        }
        var start = SC.pickStart(OPEN);
        var h = OPEN.from === 'studio' ? readHandoff() : null;
        var p;
        if (h) p = startFromHandoff(h);
        else if (start.mode === 'design') p = openDesign(int(OPEN.design) || int(OPEN.template), !int(OPEN.design));
        else if (start.mode === 'job') p = beginJob(start.job, start.product);
        else { showChooser(); p = Promise.resolve(); }
        p.catch(function (e) { failNotice('start', e); showChooser(); });
    })();
})(this);
