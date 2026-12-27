/*
 * Posts (Imp_studio.tpl), one module of the Marketing suite.
 *
 * It opens on "What is your post for?" (ImpPostWords.PURPOSES): each choice
 * sets the layout and starter words, and an event or a park day fills in the
 * date, time and place. A photo is optional: without one the words sit on the
 * group's color. Links that say what the post is (&event=, &plan=, &design=,
 * &from=print) open straight on the canvas; a &photo= link asks first, with
 * the photo in hand.
 *
 * One canvas, edited in place: drag to pan the crop, wheel or pinch to zoom,
 * tap the headline to type over it, tap the badge to move it. Each size keeps
 * its own crop. The preview draws the display rendition; exports draw the
 * master (fetched on the first export) through the same render code, so the
 * downloaded JPEG matches what was on screen. The preview strip draws every
 * size of the group through that code too. Every edit is in S.doc; undo/redo
 * snapshots it after each change (drags, sliders and typing fold into one).
 *
 * Reads window.ImpConfig {uir, csrf, scope, scopeName, uid, photo, badge,
 * phoenix, events, eventId, event, park, saved, savedMissing, fontsUrl,
 * uploadUrl, studioUrl, context, sizeKey, plan, planned}. Needs ImpCore,
 * ImpPostWords, ImpFonts and ImpApi. With the Marketing shell
 * (window.ImpShell) it registers its unsaved post for the leave guard and
 * emits 'export' after each export.
 *
 * Keeping work: Save stores S.doc as a design (ImpAjax/postsave, module
 * 'image') and puts &design= in the URL. Every edit is also written to this
 * browser (the draft): a reload picks it up again, and the start screen
 * offers it as "Continue your last post".
 *
 * Brand (brand-design section 8): reads window.ImpBrand (may be absent),
 * ImpBrandCore and ImpStudioBrand. It opens on the brand's fill, title font
 * and primary mark; with no brand object, on navy, Grenze and C.badge. Fill,
 * font and mark the user changes stay changed (S.brandTouched); Reset all
 * clears that.
 *
 * Print Studio (suite spec 7.5): "Make a flyer from this" (shown when
 * ImpShell.url('print') is not '') writes ImpHandoff with from 'studio' and
 * goes to Print Studio on the same photo and event; &from=print takes Print
 * Studio's handoff at start. The export row's More list is the phone layout
 * (Plan Ruling P21).
 *
 * Planner (suite spec 7.4 items 3-6, Task 68): opened for a plan item, the
 * page has ImpConfig.plan (the handoff) and window.ImpPlanLink. "Attach to
 * plan" (the current size) and "Attach all sizes this post needs" (the
 * handoff's sizes, shown when there is more than one) run the same export
 * path as Download (run, renderSize, the credit lock and fit), then hand each
 * file to ImpPlanLink.attach and show ImpPlanLink.done. Attaching is only
 * ever such an explicit tap: nothing here listens for the export event. They
 * stay hidden when the shell's chip says the context cannot attach
 * (ImpShell.context().canAttach === false); Download is then the primary
 * again. ImpConfig.planned ({eventId: n}) adds "{N} planned posts" to the
 * events to choose from.
 */
(function () {
    'use strict';

    var C = window.ImpConfig;
    var Core = window.ImpCore;
    var Words = window.ImpPostWords;
    var Art = window.ImpPostArt;
    var Api = window.ImpApi;
    var canvas = document.getElementById('imp-canvas');
    if (!C || !Core || !Words || !Api || !window.ImpFonts || !canvas) return;
    // The brand: core (always loaded by the page), the studio's choices, and
    // the resolved brand object (absent when Brand is off or its resolve failed).
    var BC = window.ImpBrandCore || null;
    var SB = window.ImpStudioBrand || null;
    var B = (window.ImpBrand && typeof window.ImpBrand === 'object') ? window.ImpBrand : null;
    if (!BC || !SB) B = null;
    // The Marketing shell (imp-shell.js); optional, so the studio still runs without it.
    var Shell = window.ImpShell || null;
    // The Planner's attach interface (imp-plan-link.js), only when the page was opened for a plan item.
    var Link = window.ImpPlanLink && typeof window.ImpPlanLink.active === 'function' && window.ImpPlanLink.active() ? window.ImpPlanLink : null;
    // Set once an attach has carried the handoff's replace id (studioUrlFor then drops &replace=).
    var replaceAttached = false;
    Api.configure(C);

    var NAVY = '#14285a';
    var GONE = 'This photo is no longer available.';
    var TOO_LARGE = "This photo is too large to make on this device. Try again in a desktop browser.";
    var SWITCHED = 'The photo changed while the image was being made, so nothing was saved. Choose it again.';
    var CREDIT_TIP = "This photo's release requires credit on every post";
    var JPEG_Q = 0.92;
    var SIZE_KEYS = Object.keys(Core.SIZES);
    function groupOf(key) { return Core.SIZES[key].group; }
    function groupLabel(g) {
        for (var i = 0; i < Core.SIZE_GROUPS.length; i++) if (Core.SIZE_GROUPS[i].key === g) return Core.SIZE_GROUPS[i].label;
        return g;
    }
    var LOOKS = { none: 'Original', sepia: 'Sepia', bw: 'Black & white', tint: 'One-color wash', duotone: 'Two-color photo' };
    var FILL_MODES = { solid: 'Solid', tone: 'Two shades of one color', fade: 'Fade into photo', custom: 'Two colors' };
    var FITS = { fill: 'Fill', blur: 'Whole, blurred', solid: 'Whole, color' };
    // The face registry and loader live in imp-fonts.js (shared with the
    // other IMP studios); these local names keep the studio's code unchanged.
    // The state alias is ImpFonts.STATE itself, the map load() writes.
    var FONTS = ImpFonts.FONTS, FONT_GROUPS = ImpFonts.GROUPS, fontByKey = ImpFonts.byKey, fontCss = ImpFonts.css, creditWeight = ImpFonts.creditWeight, loadFont = ImpFonts.load, fontState = ImpFonts.STATE;
    ImpFonts.configure({ fontsUrl: C.fontsUrl });

    function $(id) { return document.getElementById(id); }
    var esc = window.ImpUi.esc;
    function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }
    function hexOk(v, dflt) { return /^#[0-9a-f]{6}$/i.test(String(v || '')) ? v : dflt; }

    var els = {
        studio: $('imp-studio'),
        q: $('imp-strip-q'),
        strip: $('imp-strip-list'),
        stripNote: $('imp-strip-note'),
        toolbar: $('imp-toolbar'),
        error: $('imp-studio-error'),
        box: $('imp-canvas-box'),
        area: $('imp-canvas-area'),
        empty: $('imp-stage-empty'),
        hint: $('imp-canvas-hint'),
        busy: $('imp-canvas-busy'),
        edit: $('imp-title-edit'),
        caption: $('imp-caption'),
        captionText: $('imp-caption-text'),
        captionCopy: $('imp-caption-copy'),
        captionAuto: $('imp-caption-auto'),
        captionHint: $('imp-caption-hint'),
        savePost: $('imp-save-post'),
        newPost: $('imp-new-post'),
        fill: $('imp-fill-from'),
        photoOff: $('imp-photo-off'),
        status: $('imp-studio-status'),
        dl: $('imp-dl'),
        dlAll: $('imp-dl-all'),
        share: $('imp-share'),
        shareNow: $('imp-share-now'),
        creditCtl: $('imp-credit-ctl'),
        stageBar: $('imp-stage-bar'),
        undo: $('imp-undo'),
        redo: $('imp-redo'),
        resetAll: $('imp-reset-all'),
        shuffles: [$('imp-shuffle'), $('imp-shuffle-phone')],
        sizes: $('imp-sizes'),
        sizesRow: $('imp-sizes-row'),
        alt: $('imp-alt'),
        altCopy: $('imp-alt-copy'),
        altAuto: $('imp-alt-auto'),
        captionAlt: $('imp-caption-alt'),
        captionAltCopy: $('imp-caption-alt-copy'),
        copyCaption: $('imp-copy-caption'),
        profileNote: $('imp-profile-note'),
        more: $('imp-exports-more'),
        moreList: $('imp-exports-more-list'),
        makeFlyer: $('imp-make-flyer'),
        planAttach: $('imp-plan-attach'),
        planAttachAll: $('imp-plan-attach-all'),
        planAdd: $('imp-plan-add'),
        planDone: $('imp-plan-done')
    };
    var ctx = canvas.getContext('2d');

    // ---- state ----

    // Runtime state (images, busy flags) lives on S; everything the user
    // edits lives in S.doc, plain JSON-safe data, so it can be snapshotted
    // and restored whole (checkpoint / docRestore: undo and redo).
    var S = {
        open: false,           // a post is on the canvas (with or without a photo)
        photo: null,           // {PhotoId, Title, Credit, CreditRequired, FocalX, FocalY, Width, Height, Status}
        display: null,         // HTMLImageElement (display rendition)
        looked: null,          // canvas: display with the look applied (preview source)
        master: null,          // ImageBitmap|HTMLImageElement, loaded on the first export (bounded, see ImpFile.decodeBounded)
        masterFor: 0,          // photo id the master belongs to
        badge: null,           // {img, opaque, flat, palette}
        editing: false,
        busy: {},              // reason ('photo' | 'font' | 'export') -> count; one reason can't clear another
        lastLayout: null,      // the last frameLayout result drawn in the preview
        badgeUrl: '',          // the mark file the badge was loaded from
        brandTouched: { fill: false, font: false, mark: false },   // brand values the user changed; Reset all clears
        design: null,          // {id, rev, name} once saved or reopened
        doc: newDoc()
    };
    // What the studio opens on: the brand's fill, title font and mark, or
    // (no brand object) navy, Open Sans and C.badge, exactly as before.
    function brandStart() {
        return SB ? SB.start(B, C.badge) : { fill: { mode: 'solid', c1: NAVY, c2: '#3a6db5', dir: 'across' }, fontKey: 'open-sans', markUrl: C.badge, resetLabel: 'Back to navy', showBrandRow: false };
    }
    function newDoc() {
        var st = brandStart();
        return {
            size: 'ig_portrait',
            crops: {},             // size key -> crop in master pixels
            // scrim: auto (bottom on No frame and Badge watermark) | off | bottom | top | full
            look: { kind: 'none', tint: '#3a6db5', strength: 1, brightness: 0, contrast: 0, saturation: 0, warmth: 0, vignette: 0, scrim: 'auto', scrimAmount: 0.45 },
            fits: {},              // size key -> {mode: fill|blur|solid, flip, rot}; crops follow the orientation
            layouts: {},           // size key -> the layout chosen on that size
            lastLayout: 'poster_headline',
            words: '',             // the words an art layout sets: event | headline | award; '' = by the post's purpose
            shape: 'shield',       // Core.SHAPES, EDGES and PATTERNS keys, for the art layouts
            edge: 'flames',
            pattern: 'none',
            sides: {},             // layout -> 'left'|'right' once moved; until then automatic
            // mark: '' = automatic (the brand's primary mark), else a brand mark id.
            shield: { size: 'M', placement: 'band', backing: 'none', color: '#ffffff', shadow: 'auto', mark: '' },
            showName: true,
            band: 'M',
            border: { style: 'none', color: 'banner' },
            font: st.fontKey,
            fill: st.fill,   // mode: solid | tone | fade | custom
            credit: true,
            title: '',
            purpose: 'news',       // ImpPostWords.PURPOSES key: what the caption and saved list go by
            // date: the event's first day (ISO), for the flyer handoff and the retired date tile.
            fields: { subtitle: '', place: '', date: '', rank: '', award: '', when: '', eyebrow: 'Congratulations' },
            facts: { fee: 0, url: '' },   // the event's price and page, for the caption
            alt: '',               // the alt text as edited; '' = written from the post
            caption: '',           // the caption as edited; '' = written from the post
            eventId: 0             // the event the post was filled from (Fill in from, the flyer handoff); 0 = none
        };
    }

    // ---- undo / redo (ImpCore.createHistory over JSON snapshots of S.doc) ----

    // draw() calls checkpoint(): a doc that differs from the last snapshot is
    // one step. Handlers that fire continuously (drags, sliders, typing) mark
    // a key first, so the burst folds into one step; pointer up / slider
    // release seals it once that last change has been drawn (sealSoon).
    // The size being viewed is not part of a snapshot: switching sizes is
    // never a step and never clears redo. A restored step that changed
    // another size's crop, fit or layout switches to that size.
    var hist = Core.createHistory({ limit: 100, window: 900 });
    var histJSON = null;
    var histKey = null;
    var sealPending = false;
    var renderJSON = null;   // the snapshot without the alt text and caption: what an export depends on
    function mark(key) { histKey = key; }
    function snapshot() {
        var d = {};
        Object.keys(S.doc).forEach(function (k) { if (k !== 'size') d[k] = S.doc[k]; });
        return JSON.stringify(d);
    }
    function renderPart(json) {
        var d = JSON.parse(json);
        delete d.alt;
        delete d.caption;
        return JSON.stringify(d);
    }
    function sealSoon() {
        if (rafId || lookTimer) sealPending = true; else hist.seal();
    }
    // Unsaved work for the shell's leave guard: set by every recorded edit,
    // cleared by Save and by a successful Download, Download all sizes or Share now.
    var dirty = false;
    // Unsaved, for the Save button: the post isn't what its saved design holds.
    // Compared, not flagged, so undoing back to the saved post is saved again.
    var savedKey = null;       // docKey() as last saved or loaded; null = no saved design
    var adoptSaved = '';       // the post being opened is the saved one, saved at this size: openCanvas() takes its key
    // The size in view is no undo step, but it is saved with the post, so a new one is a change.
    function docKey(size) { return snapshot() + '|' + (size || S.doc.size) + '|' + (S.photo ? idOf(S.photo) : 0); }
    function isUnsaved() { return !S.design || savedKey === null || docKey() !== savedKey; }
    function checkpoint() {
        saveState();             // typing on the picture is an edit already
        if (S.editing) {         // the title editor is one step, taken when it closes; its words are kept as typed
            if (snapshot() !== histJSON) { dirty = true; draftSoon(); }
            return;
        }
        var j = snapshot();
        if (histJSON !== null && j !== histJSON) {
            // A step folded into the previous one (record() false) is still an edit.
            hist.record(histJSON, j, histKey, Date.now());
            dirty = true;
            draftSoon();
        }
        if (histJSON === null || j !== histJSON) {
            // Only a change to what is drawn makes a rendered share file stale.
            var r = renderPart(j);
            if (renderJSON !== null && r !== renderJSON) invalidateShare();
            renderJSON = r;
        }
        histJSON = j;
        histKey = null;
        if (sealPending) { hist.seal(); sealPending = false; }
        syncHistoryButtons();
    }
    function historyBaseline() {
        hist.clear();
        histJSON = snapshot();
        renderJSON = renderPart(histJSON);
        histKey = null;
        sealPending = false;
        syncHistoryButtons();
    }
    function syncHistoryButtons() {
        if (els.undo) els.undo.disabled = !S.open || !hist.canUndo();
        if (els.redo) els.redo.disabled = !S.open || !hist.canRedo();
        if (els.resetAll) els.resetAll.disabled = !S.open;
        els.shuffles.forEach(function (b) { b.disabled = !S.open; });
    }
    // The size a step changed (its crop, fit or own layout), preferring the
    // one in view.
    function touchedSize(a, b) {
        var hit = [];
        SIZE_KEYS.forEach(function (k) {
            var same = ['crops', 'fits', 'layouts'].every(function (f) {
                return JSON.stringify((a[f] || {})[k] || null) === JSON.stringify((b[f] || {})[k] || null);
            });
            if (!same) hit.push(k);
        });
        return !hit.length || hit.indexOf(S.doc.size) >= 0 ? S.doc.size : hit[0];
    }
    function docRestore(json, msg) {
        var d = JSON.parse(json);
        d.size = touchedSize(S.doc, d);
        var moved = d.size !== S.doc.size;
        var r = renderPart(json);
        if (moved || r !== renderJSON) invalidateShare();
        renderJSON = r;
        histJSON = json;
        S.doc = d;
        dirty = true;
        draftSoon();
        syncSave();
        syncControls();
        rebuildLooked();
        if (S.open) { fitCanvas(); draw(); }
        loadFont(S.doc.font).then(function () { if (S.open) draw(); });
        reloadBadgeIfChanged();
        say(msg + (moved ? ' Showing ' + size().label + '.' : ''));
    }
    function undo() {
        if (!S.open) return;
        if (S.editing) closeEditor(true);
        checkpoint();
        var prev = hist.undo(histJSON);
        if (prev !== null) docRestore(prev, 'Undone.');
    }
    function redo() {
        if (!S.open) return;
        if (S.editing) closeEditor(true);
        checkpoint();
        var next = hist.redo(histJSON);
        if (next !== null) docRestore(next, 'Redone.');
    }
    // The look, crops and layouts go back; what the post says stays.
    function resetAll() {
        if (!S.open) return;
        if (S.editing) closeEditor(true);
        var d = newDoc(), was = S.doc, p = Words.purpose(was.purpose);
        ['size', 'purpose', 'title', 'fields', 'facts', 'eventId', 'alt', 'caption'].forEach(function (k) { d[k] = was[k]; });
        if (p) d.lastLayout = p.layout;
        S.doc = d;
        S.brandTouched = { fill: false, font: false, mark: false };
        syncControls();
        rebuildLooked();
        fitCanvas();
        draw();
        reloadBadgeIfChanged();
        loadFont(S.doc.font).then(function () { if (S.open) draw(); });
        say('Every size is back to the default look. Undo brings your changes back.');
    }

    // "Surprise me": a new style for every size (ImpCore.shuffleLook). The words,
    // the colours, the photo and its crops stay. One undo step.
    var seen = [], turn = 0;
    function surprise() {
        if (!S.open) return;
        if (S.editing) closeEditor(true);
        // Script faces are left to be chosen by hand: a credit or an address set small in one is hard to read.
        var faces = FONTS.filter(function (f) { return f.group !== 'script'; });
        var mine = ++turn, font = faces[Math.floor(Math.random() * faces.length)].key;
        loadFont(font).then(function () {   // never rejects: a face that couldn't load says so in its state
            if (!S.open || mine !== turn) return;
            var ok = fontState[font] === 'ready';
            checkpoint();   // what was there is a step of its own
            var was = S.doc, want = imageWant(), lay = curLayout(), keys = SIZE_KEYS.filter(function (k) { return groupOf(k) === groupOf(was.size); });
            var o = {
                photo: !!S.photo, words: wordsKind(), fonts: [ok ? font : was.font], avoid: seen.concat(lay),
                fields: fieldsFor(lay).filter(function (f) { return !!String(want[f] || '').trim(); })
            };
            // The one that loses the fewest words, over every size; the first that loses none.
            var best = null, least = Infinity;
            for (var i = 0; i < 12 && least > 0; i++) {
                S.doc = Core.shuffleLook(was, o);
                // A size with a default layout of its own (the profile picture) takes the new one only while it is in view.
                SIZE_KEYS.forEach(function (k) {
                    if (!Core.SIZES[k].frame) return;
                    if (k === was.size) S.doc.layouts[k] = S.doc.lastLayout;
                    else if (was.layouts[k]) S.doc.layouts[k] = was.layouts[k];
                });
                var lost = keys.reduce(function (n, k) { return n + Core.layoutIssues(layout(ctx, k), want).length * (k === was.size ? 10 : 1); }, 0);
                if (lost < least) { least = lost; best = S.doc; }
            }
            S.doc = best;
            if (ok) S.brandTouched.font = true;
            seen = seen.concat(best.lastLayout).slice(-5);
            syncControls();
            rebuildLooked();
            draw();
            reloadBadgeIfChanged();
            hist.seal();   // press it twice, undo twice
            say('New look: ' + layoutInfo(best.lastLayout).label + '. Your words and colors are the same. Undo brings the last look back.');
        });
    }

    function size() { return Core.SIZES[S.doc.size]; }
    function creditText() {
        var c = S.photo ? String(S.photo.Credit || '').trim() : '';
        return c ? Core.creditLine(c) : '';
    }
    function creditRequired() {
        return !!S.photo && Core.creditRequired({ credit_required: S.photo.CreditRequired ? 1 : 0 });
    }
    function showCredit() { return !!creditText() && (creditRequired() || S.doc.credit); }

    function show(el, on) { if (el) el.hidden = !on; }
    function say(text) { if (els.status) els.status.textContent = text || ''; }
    function setError(text) {
        if (!els.error) return;
        if (text) {
            els.error.innerHTML = '<i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>' + esc(text) + '</span>';
            els.error.hidden = false;
        } else {
            els.error.innerHTML = '';
            els.error.hidden = true;
        }
    }

    // ---- images ----

    // A badge whose corners are solid (a JPEG device on a white ground) is
    // drawn on a rounded plate; a transparent one is drawn free-standing.
    function isOpaque(img) {
        try {
            var c = document.createElement('canvas');
            c.width = 32; c.height = 32;
            var x = c.getContext('2d');
            x.drawImage(img, 0, 0, 32, 32);
            var d = x.getImageData(0, 0, 32, 32).data;
            var idx = [0, 31, 31 * 32, 32 * 32 - 1];
            for (var i = 0; i < idx.length; i++) if (d[idx[i] * 4 + 3] < 250) return false;
            return true;
        } catch (e) {
            return true;
        }
    }

    // Most kingdom and park heraldry is a JPEG device on a white ground. When
    // all four corners are near-white, the white connected to the edges is
    // keyed out (white inside the device is not touched), with a soft rim, so
    // the device stands free on the banner. Returns a canvas, or null.
    function keyWhiteGround(img) {
        try {
            var w = img.naturalWidth, h = img.naturalHeight;
            var sc = Math.min(1, 900 / Math.max(w, h));
            w = Math.max(1, Math.round(w * sc));
            h = Math.max(1, Math.round(h * sc));
            var c = document.createElement('canvas');
            c.width = w; c.height = h;
            var x = c.getContext('2d', { willReadFrequently: true });
            x.drawImage(img, 0, 0, w, h);
            var id = x.getImageData(0, 0, w, h);
            // The pixel pass lives in ImpBrandCore.keyWhite (shared with Brand's mark upload).
            if (!BC.keyWhite(id.data, w, h)) return null;
            x.putImageData(id, 0, 0);
            return c;
        } catch (e) {
            return null;
        }
    }

    // The mark for the current fill: the brand's (picked or primary) mark in
    // the version that suits the ground, else C.badge (no brand object).
    function markUrlNow() {
        return (SB ? SB.markUrl(B, fillStops()[0], S.doc.shield.mark || '', C.badge) : C.badge) || C.phoenix;
    }
    var badgeLoader = ImpFile.markLoader({
        fallback: C.phoenix,
        onLoad: function (img, state, url) {
            S.badgeUrl = state === 'fallback' ? C.phoenix : url;
            if (!img) { S.badge = null; return; }
            var opaque = isOpaque(img);
            var keyed = opaque ? keyWhiteGround(img) : null;
            S.badge = keyed ? { img: keyed, opaque: false } : { img: img, opaque: opaque };
            badgeColors(S.badge);
            renderHeraldry();
        }
    });
    // A fill, mark or brand change that picks another file reloads the badge;
    // retry: again even if it just failed.
    function reloadBadgeIfChanged(retry) {
        var was = S.badge;
        badgeLoader.want(markUrlNow(), retry).then(function () {
            if (S.badge === was) return;
            syncShieldControls();
            if (S.open) draw();
        });
    }
    window.addEventListener('online', function () { reloadBadgeIfChanged(true); });

    // The badge's own colours (the "From your heraldry" swatches) and whether
    // it is flat art (the default soft shadow). The badge is same-origin
    // (root-relative), so reading its pixels never taints a canvas; if a
    // browser refuses anyway, the swatches are just left out.
    function badgeColors(b) {
        b.palette = [];
        b.flat = false;
        try {
            var src = b.img, w = src.naturalWidth || src.width, h = src.naturalHeight || src.height;
            var k = Math.min(1, 96 / Math.max(w, h));
            var c = document.createElement('canvas');
            c.width = Math.max(1, Math.round(w * k));
            c.height = Math.max(1, Math.round(h * k));
            var x = c.getContext('2d', { willReadFrequently: true });
            x.drawImage(src, 0, 0, c.width, c.height);
            var d = x.getImageData(0, 0, c.width, c.height).data;
            b.palette = Core.extractPalette(d, 5);
            b.flat = Core.isFlatArt(d);
            // The edge colour, for the "shield blends into the band" check.
            b.rim = b.opaque ? null : Core.rimColor(d, c.width, c.height, 2);
        } catch (e) {
            b.palette = [];
            b.rim = null;
        }
    }

    // Root-relative, like the badge: a www/apex, http(s) or proxy origin
    // mismatch in C.uir can then never taint the canvas or fail CORS.
    var UIR_PATH = (function () {
        try { var u = new URL(C.uir, window.location.href); return u.pathname + u.search; } catch (e) { return C.uir; }
    })();
    function fileUrl(id, variant) { return UIR_PATH + 'Imp/file/' + id + '.' + variant; }

    // An Error whose message is written for the user (failExport shows only these).
    function userError(msg) { var e = new Error(msg); e.user = true; return e; }
    var RETRY = "Couldn't load the photo. Check your connection and try again.";

    // ---- looks ----

    // The look as ImpCore applies it: the duotone's dark end is the banner colour.
    function lookFor() {
        var l = S.doc.look;
        return {
            kind: l.kind, tint: l.tint, strength: l.strength, brightness: l.brightness, contrast: l.contrast,
            saturation: l.saturation || 0, warmth: l.warmth || 0, dark: hexOk(S.doc.fill.c1, NAVY)
        };
    }

    function rebuildLooked() {
        if (!S.display) { S.looked = null; return; }
        var w = S.display.naturalWidth, h = S.display.naturalHeight;
        var c = S.looked && S.looked.width === w && S.looked.height === h ? S.looked : document.createElement('canvas');
        c.width = w; c.height = h;
        var x = c.getContext('2d', { willReadFrequently: true });
        x.drawImage(S.display, 0, 0);
        var lk = lookFor();
        if (!Core.lookIsNeutral(lk)) {
            var data = x.getImageData(0, 0, w, h);
            Core.applyLook(data.data, lk);
            x.putImageData(data, 0, 0);
        }
        S.looked = c;
        lookedVer++;
    }

    // ---- photo fit and orientation (per size) ----

    function fitFor(key) {
        var f = S.doc.fits[key] || {};
        return {
            mode: f.mode === 'blur' || f.mode === 'solid' ? f.mode : 'fill',
            flip: !!f.flip,
            rot: f.rot === 90 || f.rot === 180 || f.rot === 270 ? f.rot : 0
        };
    }
    function setFit(key, patch) {
        var f = fitFor(key);
        Object.keys(patch).forEach(function (k) { f[k] = patch[k]; });
        S.doc.fits[key] = f;
    }
    // The photo as this size sees it: rotated and flipped. {w, h, fx, fy}
    function od(key) {
        var f = fitFor(key);
        var d = Core.orientDims(S.photo.Width, S.photo.Height, f.rot);
        var p = Core.orientFocal(S.photo.FocalX, S.photo.FocalY, f.rot, f.flip);
        return { w: d.w, h: d.h, fx: p.x, fy: p.y };
    }
    // Draws a rect of the photo as a size sees it (turned and flipped) into
    // the destination rect D: the matching rect of the unturned source
    // (ImpCore.unorientRect), drawn under the turn/flip transform. No turned
    // copy of the source is ever made (a master-size canvas would pass iOS's
    // canvas limit). r: oriented photo pixels; scale: source px per photo px.
    function drawOriented(c, src, r, scale, f, D) {
        if (!f.rot && !f.flip) {
            c.drawImage(src, r.x * scale, r.y * scale, r.w * scale, r.h * scale, D.x, D.y, D.w, D.h);
            return;
        }
        var o = Core.unorientRect(r, S.photo.Width, S.photo.Height, f.rot, f.flip);
        var q = f.rot === 90 || f.rot === 270;
        var dw = q ? D.h : D.w, dh = q ? D.w : D.h;
        c.save();
        c.translate(D.x + D.w / 2, D.y + D.h / 2);
        if (f.flip) c.scale(-1, 1);
        if (f.rot) c.rotate(f.rot * Math.PI / 180);
        c.drawImage(src, o.x * scale, o.y * scale, o.w * scale, o.h * scale, -dw / 2, -dh / 2, dw, dh);
        c.restore();
    }
    // The legibility scrim: Auto puts it at the bottom on the frameless layouts.
    function scrimMode(key) {
        var v = S.doc.look.scrim;
        if (v === 'off' || v === 'bottom' || v === 'top' || v === 'full') return v;
        var lay = layoutFor(key);
        return lay === 'none' || lay === 'watermark' ? 'bottom' : 'off';
    }

    // ---- layout (output pixels; the same for preview and export) ----

    // Roles (ImpCore.frameLayout): title, name, capsname, day in the chosen face; credit
    // and sub (subtitle, place, award) in it a little heavier for Open Sans;
    // rank (and the date's month) in Open Sans caps, tracked, measured glyph by
    // glyph exactly as drawText sets it (ImpCore adds the tracking).
    function roleWeight(f, role) { return role === 'credit' || role === 'sub' ? creditWeight(f) : null; }
    function rankCss(px) { return '700 ' + px + 'px "Open Sans", Helvetica, Arial, sans-serif'; }
    // Tracked caps are set grapheme by grapheme (an emoji or an accented
    // letter is one glyph, never two halves), measured exactly as drawn.
    function glyphsWidth(c, text) {
        var w = 0, g = Core.graphemes(text);
        for (var i = 0; i < g.length; i++) w += c.measureText(g[i]).width;
        return w;
    }
    function measureWith(c) {
        var f = fontByKey(S.doc.font);
        return function (text, px, role) {
            if (role === 'rank') { c.font = rankCss(px); return glyphsWidth(c, text); }
            // The crest card's name line: tracked caps in the chosen face.
            if (role === 'capsname') { c.font = fontCss(f, px); return glyphsWidth(c, text); }
            c.font = fontCss(f, px, roleWeight(f, role));
            return c.measureText(text).width;
        };
    }

    function layoutInfo(key) {
        for (var i = 0; i < Core.LAYOUTS.length; i++) if (Core.LAYOUTS[i].key === key) return Core.LAYOUTS[i];
        return Core.LAYOUTS[0];
    }
    function hasTitle(lay) { return layoutInfo(lay).fields.indexOf('title') >= 0; }
    // Which words the art layouts set: those of the last headline layout chosen, else the purpose's.
    function wordsKind() {
        var p = Words.purpose(S.doc.purpose);
        return S.doc.words || (p && /^poster_/.test(p.layout) ? p.layout.slice(7) : 'headline');
    }
    function fieldsFor(lay) { return Core.fieldsOf(lay, wordsKind()); }

    // Each size keeps its own layout once one is chosen on it; until then it
    // takes its own default (the profile picture: no frame) or the last
    // layout chosen anywhere.
    function layoutFor(key) {
        var d = S.doc;
        return d.layouts[key] || Core.SIZES[key].frame || d.lastLayout;
    }
    function curLayout() { return layoutFor(S.doc.size); }
    function setLayout(v) {
        S.doc.lastLayout = v;
        S.doc.layouts[S.doc.size] = v;
        if (/^poster_/.test(v)) S.doc.words = v.slice(7);
    }
    // The badge (or panel) side: where it was moved to for this layout, else
    // away from the photo's focal point as it falls in this size's crop.
    function sideFor(lay, key) {
        var s = S.doc.sides[lay];
        if (s === 'left' || s === 'right') return s;
        if (!S.photo) return 'left';
        var o = od(key);
        return Core.autoSide(cropFor(key), o.fx, o.w);
    }

    function wordmark() {
        var w = C.wordmark || {};
        var name = String(w.name || C.scopeName || '').trim();
        return name ? { rank: String(w.rank || ''), name: name } : null;
    }

    var MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
    /** 'YYYY-MM-DD' -> {day: '14', mon: 'JUN'}, or null */
    function dateParts(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
        return m ? { day: String(+m[3]), mon: MONTHS[+m[2] - 1] || '' } : null;
    }

    // ghost: a stand-in for an empty headline (the preview's "type here", never exported).
    function layout(c, key, ghost) {
        var im = S.badge && S.badge.img;
        var lay = layoutFor(key);
        var d = S.doc, f = fontByKey(d.font);
        return Core.frameLayout(key, lay, {
            title: d.title || ghost || '',
            subtitle: d.fields.subtitle,
            place: d.fields.place,
            date: dateParts(d.fields.date),
            when: d.fields.when,
            eyebrow: d.fields.eyebrow,
            noPhoto: !S.photo,
            words: wordsKind(),
            shape: d.shape,
            edge: d.edge,
            rank: d.fields.rank,
            award: d.fields.award,
            credit: showCredit() ? creditText() : '',
            side: sideFor(lay, key),
            badge: im ? { w: im.naturalWidth || im.width, h: im.naturalHeight || im.height } : null,
            shield: d.shield,
            wordmark: d.showName ? wordmark() : null,
            band: d.band,
            border: d.border.style,
            titleScale: f.scale,
            creditScale: f.creditScale || f.scale
        }, measureWith(c));
    }

    // The banner fill's colour stops: solid and fade are one colour (fade
    // only feathers past the fill's edge), tone-on-tone two shades of it,
    // two colours the custom pair.
    function fillStops() {
        var f = S.doc.fill, c1 = hexOk(f.c1, NAVY);
        if (f.mode === 'tone') return Core.toneStops(c1);
        if (f.mode === 'custom' || f.mode === 'gradient') return [c1, hexOk(f.c2, NAVY)];
        return [c1];
    }
    function fillCss() {
        var f = S.doc.fill, st = fillStops();
        if (f.mode === 'tone') return 'linear-gradient(180deg, ' + st[1] + ', ' + st[0] + ')';
        if (st.length > 1) return 'linear-gradient(' + (f.dir === 'diagonal' ? '135deg' : '90deg') + ', ' + st[0] + ', ' + st[1] + ')';
        return st[0];
    }

    // ---- drawing ----

    // The banner colour over a rect (band, panel, plate or the crest card's tint).
    function fillFor(c, r) {
        var f = S.doc.fill;
        var st = fillStops();
        if (st.length < 2) return st[0];
        var g;
        if (f.mode === 'tone') {
            // Lighter at the top, a shade darker at the foot.
            g = c.createLinearGradient(0, r.y, 0, r.y + r.h);
            g.addColorStop(0, st[1]);
            g.addColorStop(1, st[0]);
            return g;
        }
        if (f.dir === 'diagonal') {
            var t = (r.w + r.h) / 2;
            g = c.createLinearGradient(r.x, r.y, r.x + t, r.y + t);
        } else {
            g = c.createLinearGradient(r.x, 0, r.x + r.w, 0);
        }
        g.addColorStop(0, st[0]);
        g.addColorStop(1, st[1]);
        return g;
    }
    function rgba(hex, a) {
        var n = parseInt(hexOk(hex, NAVY).slice(1), 16);
        return 'rgba(' + ((n >> 16) & 255) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
    }

    function roundRect(c, x, y, w, h, r) {
        c.beginPath();
        c.moveTo(x + r, y);
        c.arcTo(x + w, y, x + w, y + h, r);
        c.arcTo(x + w, y + h, x, y + h, r);
        c.arcTo(x, y + h, x, y, r);
        c.arcTo(x, y, x + w, y, r);
        c.closePath();
    }

    // The photo in its region (the whole canvas, or beside a panel), at the
    // size crop's scale and centred on it. The crest card draws it soft: small,
    // then scaled back up. src: the preview's display canvas or the master;
    // scale: source pixels per photo pixel.
    // Fit modes (per size): Fill draws the crop; the whole-photo fits draw
    // the entire (oriented) photo letterboxed in the region, over a soft
    // blur of it (blur) or the banner colour (solid, painted under it by
    // paintSolid after the look). The crop is left as it was.
    var blurCanvas = null;
    function softDraw(c, src, sc, scale, R, f) {
        var tw = Math.max(8, Math.round(R.w / 28)), th = Math.max(8, Math.round(R.h / 28));
        if (!blurCanvas) blurCanvas = document.createElement('canvas');
        blurCanvas.width = tw * 4; blurCanvas.height = th * 4;
        var b = blurCanvas.getContext('2d');
        b.imageSmoothingQuality = 'high';
        drawOriented(b, src, sc, scale, f, { x: 0, y: 0, w: tw, h: th });
        b.drawImage(blurCanvas, 0, 0, tw, th, 0, 0, tw * 4, th * 4);
        c.drawImage(blurCanvas, 0, 0, tw * 4, th * 4, R.x, R.y, R.w, R.h);
    }
    function drawPhoto(c, key, L, src, scale) {
        var R = L.photo, f = fitFor(key), o = od(key);
        L.fit = null;
        c.imageSmoothingEnabled = true;
        c.imageSmoothingQuality = 'high';
        if (L.blur || f.mode === 'fill') {
            var sc = L.region ? cropFor(key, R, L.at) : Core.regionCrop(cropFor(key), L.W, R, { x: o.fx * o.w, y: o.fy * o.h });
            if (L.blur) softDraw(c, src, sc, scale, R, f);
            else drawOriented(c, src, sc, scale, f, R);
            return;
        }
        if (f.mode === 'blur') {
            softDraw(c, src, Core.coverCrop(o.w, o.h, R), scale, R, f);
            c.save();
            c.fillStyle = 'rgba(0,0,0,0.18)';
            c.fillRect(R.x, R.y, R.w, R.h);
            c.restore();
        }
        // The whole photo, clear of a band (ImpCore.fitArea).
        var P = Core.fitRect(o.w, o.h, Core.fitArea(R, L.fills));
        drawOriented(c, src, { x: 0, y: 0, w: o.w, h: o.h }, scale, f, P);
        // With colour edges, text on the "photo" may sit on the colour (drawBlock).
        if (f.mode === 'solid') L.fit = P;
    }
    function paintSolid(c, key, L) {
        if (L.blur || fitFor(key).mode !== 'solid') return;
        var R = L.photo;
        c.save();
        c.globalCompositeOperation = 'destination-over';
        c.fillStyle = fillFor(c, R);
        c.fillRect(R.x, R.y, R.w, R.h);
        c.restore();
    }
    // The vignette and the legibility scrim, over the photo region, under the frame.
    function gradStops(g, stops) {
        stops.forEach(function (st) { g.addColorStop(st[0], 'rgba(0,0,0,' + st[1] + ')'); });
        return g;
    }
    function drawOverlays(c, key, L) {
        // With colour edges only the fitted photo is photo: the colour (and
        // the text set on it) is never greyed by the scrim or vignette.
        var R = L.fit || L.photo, lk = S.doc.look;
        var v = Core.vignetteSpec(lk.vignette, R);
        if (v) {
            c.save();
            c.fillStyle = gradStops(c.createRadialGradient(v.cx, v.cy, v.r0, v.cx, v.cy, v.r1), v.stops);
            c.fillRect(v.rect.x, v.rect.y, v.rect.w, v.rect.h);
            c.restore();
        }
        var sp = Core.scrimSpec(scrimMode(key), lk.scrimAmount, R);
        if (sp) {
            c.save();
            c.fillStyle = gradStops(c.createLinearGradient(sp.x0, sp.y0, sp.x1, sp.y1), sp.stops);
            c.fillRect(sp.rect.x, sp.rect.y, sp.rect.w, sp.rect.h);
            c.restore();
        }
    }

    // The headline layouts' colours: the ground the words sit on, the accent of
    // the date pill, and the ink on it (ImpCore.posterColors).
    function posterCols() {
        var f = S.doc.fill;
        return Core.posterColors(hexOk(f.c1, NAVY), f.mode === 'custom' ? hexOk(f.c2, '') : (SB ? SB.accent(B) : ''));
    }

    // A words-only post: the colour as the picture, a little lighter toward the
    // top right, with the group's mark large and faint behind the words.
    function drawGround(c, L) {
        var g = posterCols().ground, h = Core.hexToHsl(g);
        var r = c.createRadialGradient(L.W, 0, 0, L.W, 0, Math.hypot(L.W, L.H));
        r.addColorStop(0, Core.hslToHex(h[0], h[1], Math.min(0.42, h[2] + 0.1)));
        r.addColorStop(1, g);
        c.fillStyle = r;
        c.fillRect(0, 0, L.W, L.H);
        if (!S.badge || S.badge.opaque || !layoutInfo(L.layout).poster || S.doc.pattern !== 'none') return;
        var im = S.badge.img, iw = im.naturalWidth || im.width, ih = im.naturalHeight || im.height;
        var side = Math.min(L.W, L.H) * (L.W > L.H * 1.4 ? 1.25 : 1.05), k = side / Math.max(iw, ih);
        var left = L.side === 'right' && L.W > L.H * 1.4;
        c.save();
        c.globalAlpha = 0.09;
        c.imageSmoothingQuality = 'high';
        c.drawImage(im, left ? -side * 0.18 : L.W - iw * k * 0.82, (L.W > L.H * 1.4 ? L.H * 0.5 : L.H * 0.4) - ih * k / 2, iw * k, ih * k);
        c.restore();
    }

    // The brand colour rising behind a headline layout's words. Its strength is
    // measured: the photo (as this size shows it, from the preview's copy, so
    // the export matches) is drawn 48px wide and its brightest parts under the
    // words decide how much colour white text needs to read on it.
    var meter = null;
    function drawVeils(c, key, L) {
        if (!L.veils.length || !S.photo || !S.display) return;
        var ground = posterCols().ground;
        if (!meter) meter = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        var mk = 48 / Math.max(L.W, L.H), mw = Math.max(1, Math.round(L.W * mk)), mh = Math.max(1, Math.round(L.H * mk));
        meter.canvas.width = mw;
        meter.canvas.height = mh;
        meter.fillStyle = fillStops()[0];
        meter.fillRect(0, 0, mw, mh);
        meter.setTransform(mk, 0, 0, mk, 0, 0);
        var fit = L.fit;
        drawPhoto(meter, key, L, S.looked || S.display, S.display.naturalWidth / S.photo.Width);
        L.fit = fit;
        var d = meter.getImageData(0, 0, mw, mh).data;
        L.veils.forEach(function (v) {
            var bright = Core.brightest(d, mw, mh, { x: v.over.x * mk, y: v.over.y * mk, w: v.over.w * mk, h: v.over.h * mk });
            var least = clamp(Core.veilAlpha(ground, bright, 4.5), 0.3, 1);
            var g = v.axis === 'x' ? c.createLinearGradient(v.edge, 0, v.clear, 0) : c.createLinearGradient(0, v.edge, 0, v.clear);
            Core.veilStops(v, least).forEach(function (st) { g.addColorStop(clamp(st[0], 0, 1), rgba(ground, st[1])); });
            c.save();
            c.fillStyle = g;
            c.fillRect(0, 0, L.W, L.H);
            c.restore();
        });
    }

    // The pattern on the colour, under everything set on it.
    function drawPattern(c, L) {
        var A = L.art;
        Art.pattern(c, S.doc.pattern, {
            W: L.W, H: L.H, u: Math.min(L.W, L.H) / 100, x: A ? A.cx : L.W, y: A ? A.cy : 0, accent: posterCols().accent, light: '#ffffff',
            busy: L.texts.map(function (b) { return b.box; }).concat(L.badge || [])
        });
    }

    // How bright the photo is where it shows in an art layout (its own rect,
    // from the preview's copy, so the export matches). part: how much of the
    // light end counts. 0..1
    function photoLight(key, L) {
        if (!meter) meter = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
        meter.canvas.width = meter.canvas.height = 32;
        meter.setTransform(32 / L.photo.w, 0, 0, 32 / L.photo.h, -L.photo.x * 32 / L.photo.w, -L.photo.y * 32 / L.photo.h);
        drawPhoto(meter, key, L, S.looked || S.display, S.display.naturalWidth / S.photo.Width);
        return meter.getImageData(0, 0, 32, 32).data;
    }

    // What fills the photo's place on a post without one: the accent colour, shaded.
    function drawStandIn(c, L) {
        var R = L.photo, h = Core.hexToHsl(posterCols().accent);
        var g = c.createLinearGradient(R.x, R.y, R.x + R.w * 0.4, R.y + R.h);
        g.addColorStop(0, Core.hslToHex(h[0], h[1], Math.min(0.92, h[2] + 0.1)));
        g.addColorStop(1, Core.hslToHex(h[0], h[1], h[2] * 0.72));
        c.fillStyle = g;
        c.fillRect(R.x, R.y, R.w, R.h);
    }

    // The photo as an art layout shows it: its colour edge, the look and the
    // overlays, all within its own rect. On export the look is put on a canvas
    // of the photo alone, so the colours around it keep theirs.
    function drawArtPhoto(c, key, L, src, scale, mode) {
        if (!S.photo) { drawStandIn(c, L); return; }
        var lk = lookFor(), R = L.photo;
        if (fitFor(key).mode === 'solid') { c.fillStyle = fillFor(c, R); c.fillRect(R.x, R.y, R.w, R.h); }
        if (mode === 'export' && !Core.lookIsNeutral(lk)) {
            var t = document.createElement('canvas');
            t.width = L.W;
            t.height = L.H;
            var x = t.getContext('2d', { willReadFrequently: true });
            drawPhoto(x, key, L, src, scale);
            var data = x.getImageData(0, 0, L.W, L.H);
            Core.applyLook(data.data, lk);
            x.putImageData(data, 0, 0);
            c.drawImage(t, 0, 0);
        } else drawPhoto(c, key, L, src, scale);
        drawOverlays(c, key, L);
    }

    // Brightens a photo cut to fine shapes until its darker parts stand clear of the colour.
    function brighten(c, key, L, need) {
        if (!S.photo) return;
        var up = Core.liftAlpha(posterCols().ground, Core.darkest(photoLight(key, L), 32, 32), need), R = L.photo, g = Math.round(up.dodge * 255);
        c.save();
        c.globalCompositeOperation = 'color-dodge';
        c.fillStyle = 'rgb(' + g + ',' + g + ',' + g + ')';
        c.fillRect(R.x, R.y, R.w, R.h);
        c.globalCompositeOperation = 'source-over';
        c.fillStyle = 'rgba(255,255,255,' + up.white + ')';
        c.fillRect(R.x, R.y, R.w, R.h);
        c.restore();
    }

    // The path of a mask of banners or a frame.
    function maskPath(c, M) {
        c.beginPath();
        if (M.kind === 'banners') {
            M.list.forEach(function (b) {
                var tail = b.w * 0.28;
                c.moveTo(b.x, b.y);
                c.lineTo(b.x + b.w, b.y);
                c.lineTo(b.x + b.w, b.y + b.h);
                c.lineTo(b.x + b.w / 2, b.y + b.h - tail);
                c.lineTo(b.x, b.y + b.h);
                c.closePath();
            });
        } else if (M.kind === 'poly') {
            var n = M.pts.length, a = M.pts[n - 1], z = M.pts[0];
            c.moveTo((a[0] + z[0]) / 2, (a[1] + z[1]) / 2);
            M.pts.forEach(function (p, i) { var q = M.pts[(i + 1) % n]; c.arcTo(p[0], p[1], q[0], q[1], Math.min(M.r, Math.hypot(q[0] - p[0], q[1] - p[1]) / 2)); });
            c.closePath();
        }
    }
    function turned(c, r, fn) {
        c.save();
        c.translate(r.x + r.w / 2, r.y + r.h / 2);
        c.rotate(r.deg * Math.PI / 180);
        c.translate(-r.x - r.w / 2, -r.y - r.h / 2);
        fn();
        c.restore();
    }

    // Everything of an art layout under its words (ImpCore.artLayout).
    function paintArt(c, key, L, k, src, scale, mode) {
        var A = L.art, M = A.mask, cols = posterCols();
        var photo = function () { drawArtPhoto(c, key, L, src, scale, mode); };
        var ground = function () { drawGround(c, L); drawPattern(c, L); };
        if (A.edge) {
            photo();
            c.save();
            Art.edgePath(c, S.doc.edge, A.edge, A.edge.amp * 0.22);
            c.fillStyle = cols.accent;
            c.fill();
            Art.edgePath(c, S.doc.edge, A.edge, 0);
            c.clip();
            ground();
            c.restore();
            return;
        }
        if (!M) { photo(); return; }
        if (A.dim) {
            // The same photo over the whole canvas; the shape shows it closer.
            var all = Object.assign({}, L, { photo: { x: 0, y: 0, w: L.W, h: L.H }, at: null });
            drawArtPhoto(c, key, all, src, scale, mode);
            c.save();
            c.globalAlpha = S.photo ? clamp(Core.veilAlpha(cols.ground, Core.brightest(photoLight(key, all), 32, 32, { x: 0, y: 0, w: 32, h: 32 }), 4.5), 0.72, 0.92) : 1;
            c.fillStyle = cols.ground;
            c.fillRect(0, 0, L.W, L.H);
            c.restore();
            drawPattern(c, L);
        } else ground();
        if (M.kind === 'letters') {
            if (L.ghost || (mode === 'preview' && S.editing)) return;   // the editor or the stand-in shows them; a thumbnail still needs them
            var t = document.createElement('canvas');
            t.width = c.canvas.width;
            t.height = c.canvas.height;
            var x = t.getContext('2d');
            x.setTransform(k, 0, 0, k, 0, 0);
            drawArtPhoto(x, key, L, src, scale, mode);
            brighten(x, key, L, 4.5);
            x.globalCompositeOperation = 'destination-in';
            // One layer for all the lines: each fillText alone would wipe the others.
            var w = document.createElement('canvas');
            w.width = t.width;
            w.height = t.height;
            var y = w.getContext('2d');
            y.setTransform(k, 0, 0, k, 0, 0);
            drawBlock(y, L.title, L, k);
            x.setTransform(1, 0, 0, 1, 0, 0);
            x.drawImage(w, 0, 0);
            c.save();
            c.setTransform(1, 0, 0, 1, 0, 0);
            c.drawImage(t, 0, 0);
            c.restore();
            return;
        }
        if (M.kind === 'print') {
            turned(c, A.slab, function () { c.fillStyle = cols.accent; c.fillRect(A.slab.x, A.slab.y, A.slab.w, A.slab.h); });
            turned(c, M, function () {
                c.save();
                c.shadowColor = 'rgba(0,0,0,0.35)';
                c.shadowBlur = 18 * L.s * k;
                c.shadowOffsetY = 5 * L.s * k;
                c.fillStyle = '#ffffff';
                c.fillRect(M.x, M.y, M.w, M.h);
                c.restore();
                c.beginPath();
                c.rect(M.x + M.edge, M.y + M.edge, M.w - 2 * M.edge, M.h - 2 * M.edge);
                c.clip();
                photo();
            });
            return;
        }
        c.save();
        if (M.kind === 'shape') {
            var sh = Core.SHAPES.filter(function (z) { return z.key === M.shape; })[0], u = M.w / sh.w, path = Art.path(M.shape);
            c.translate(M.x, M.y);
            c.scale(u, u);
            // A ring of the accent, a gap of the colour, then the photo. The phoenix
            // is all edges already: a fine line around them, over the photo.
            if (M.shape !== 'phoenix') {
                c.lineJoin = 'round';
                c.strokeStyle = cols.accent;
                c.lineWidth = 4.4;
                c.stroke(path);
                c.strokeStyle = cols.ground;
                c.lineWidth = 2.8;
                c.stroke(path);
            }
            c.clip(path, 'evenodd');
            c.scale(1 / u, 1 / u);
            c.translate(-M.x, -M.y);
        } else {
            maskPath(c, M);
            c.clip();
        }
        photo();
        if (M.shape === 'phoenix') {
            brighten(c, key, L, 2.6);
            c.translate(M.x, M.y);
            c.scale(M.w / 1000, M.w / 1000);
            c.strokeStyle = cols.accent;
            c.lineWidth = 9;
            c.stroke(Art.path('phoenix'));
        }
        c.restore();
    }

    // One path for the preview, the size strip and every export: the photo,
    // the look (export only: the preview's source is already looked), the
    // solid fit's colour, the vignette and scrim, the frame, then (preview
    // only) the guides. Returns the layout.
    function paint(c, key, k, src, scale, mode) {
        var ghost = mode === 'preview' && !S.doc.title && !S.editing && hasTitle(layoutFor(key));
        var L = layout(c, key, ghost ? (fieldsFor(layoutFor(key)).indexOf('award') >= 0 ? 'Their name' : 'Your headline') : '');
        L.ghost = ghost;
        if (L.art) {
            paintArt(c, key, L, k, src, scale, mode);
            drawFrame(c, L, k, mode === 'preview');
            if (mode === 'preview') drawGuides(c, key, k);
            return L;
        }
        if (!S.photo) {
            drawGround(c, L);
            drawPattern(c, L);
            drawFrame(c, L, k, mode === 'preview');
            if (mode === 'preview') drawGuides(c, key, k);
            return L;
        }
        drawPhoto(c, key, L, src, scale);
        var lk = lookFor();
        if (mode === 'export' && !Core.lookIsNeutral(lk)) {
            var data = c.getImageData(0, 0, L.W, L.H);
            Core.applyLook(data.data, lk);
            c.putImageData(data, 0, 0);
        }
        paintSolid(c, key, L);
        drawOverlays(c, key, L);
        drawVeils(c, key, L);
        drawFrame(c, L, k, mode === 'preview');
        if (mode === 'preview') drawGuides(c, key, k);
        return L;
    }

    // Text colour by what it sits on: the banner colour (white or near-black,
    // the worst gradient stop decides, a halo when neither reads well), the
    // photo (white, dark shadow), the crest card's tint (readable on the colour,
    // always with a halo) or the date tile (the banner colour on the ink).
    function inkFor(kind) {
        var r;
        if (kind === 'photo') return { color: '#ffffff', halo: 'rgba(0,0,0,0.7)' };
        if (kind === 'ground' || kind === 'letters') return { color: '#ffffff', halo: null };
        if (kind === 'paper') return { color: posterCols().ground, halo: null };
        if (kind === 'veil') return { color: '#ffffff', halo: S.photo ? 'rgba(0,0,0,0.35)' : null };
        if (kind === 'pill') return { color: posterCols().ink, halo: null };
        if (kind === 'accent') return { color: posterCols().accent, halo: null };
        if (kind === 'tile') return { color: hexOk(S.doc.fill.c1, NAVY), halo: null };
        r = Core.readableText(kind === 'tint' ? [hexOk(S.doc.fill.c1, NAVY)] : fillStops());
        var halo = r.color === '#ffffff' ? 'rgba(0,0,0,0.6)' : 'rgba(255,255,255,0.7)';
        return { color: r.color, halo: kind === 'tint' || r.shadow ? halo : null };
    }

    // A block's ink: text on the photo with the colour-edged "whole" fit may
    // sit on the banner colour, so it takes that colour's readable ink
    // (ImpCore.photoTextInk); everything else by what it is set on.
    function blockInk(b, L) {
        return b.ink === 'photo' ? Core.photoTextInk(b.box, L.fit || null, fillStops()) : inkFor(b.ink);
    }

    function drawBlock(c, b, L, k, lines) {
        var f = fontByKey(S.doc.font);
        var ink = blockInk(b, L);
        lines = lines || b.lines;
        c.save();
        c.fillStyle = ink.color;
        c.textBaseline = 'alphabetic';
        if (ink.halo) {
            c.shadowColor = ink.halo;
            c.shadowBlur = 6 * L.s * k;
            c.shadowOffsetY = 1 * L.s * k;
        }
        var i, y;
        if (b.track) {
            // Tracked caps: set glyph by glyph, as measured (Open Sans, or the
            // chosen face for the crest card's name line).
            c.font = b.face === 'display' ? fontCss(f, b.px) : rankCss(b.px);
            c.textAlign = 'left';
            var tr = b.track * b.px;
            for (i = 0; i < lines.length; i++) {
                var g = Core.graphemes(lines[i]);
                var w = glyphsWidth(c, lines[i]) + tr * Math.max(0, g.length - 1);
                var x = b.align === 'right' ? b.x - w : (b.align === 'center' ? b.x - w / 2 : b.x);
                y = b.top + b.px * 0.92 + i * b.lineH;
                for (var j = 0; j < g.length; j++) {
                    c.fillText(g[j], x, y);
                    x += c.measureText(g[j]).width + tr;
                }
            }
        } else {
            var role = b.role === 'credit' ? 'credit' : (b.role === 'subtitle' || b.role === 'place' || b.role === 'award' ? 'sub' : 'title');
            c.font = fontCss(f, b.px, roleWeight(f, role));
            c.textAlign = b.align;
            for (i = 0; i < lines.length; i++) c.fillText(lines[i], b.x, b.top + b.px * 0.92 + i * b.lineH);
        }
        c.restore();
    }

    // k = device pixels per output pixel: canvas shadows ignore the transform.
    function badgeShadow(c, L, k, on) {
        if (on) {
            c.shadowColor = 'rgba(0,0,0,0.2)';
            c.shadowBlur = 12 * L.s * k;
            c.shadowOffsetY = 3 * L.s * k;
        } else {
            c.shadowColor = 'transparent';
        }
    }
    function shadowOn() {
        var sh = S.doc.shield.shadow;
        return sh === 'soft' || (sh !== 'off' && !!(S.badge && S.badge.flat));
    }
    function drawBadge(c, L, k) {
        var b = L.badge;
        if (!b || !S.badge) return;
        var soft = shadowOn();
        var col = hexOk(S.doc.shield.color, '#ffffff');
        c.save();
        c.globalAlpha = b.alpha || 1;
        if (b.backing === 'disc' || b.backing === 'ring') {
            var r = Math.min(b.w, b.h) / 2, cx = b.x + b.w / 2, cy = b.y + b.h / 2;
            c.beginPath();
            if (b.backing === 'disc') {
                c.arc(cx, cy, r, 0, Math.PI * 2);
                c.fillStyle = col;
                badgeShadow(c, L, k, soft);
                c.fill();
            } else {
                var lw = Math.max(2, 2.5 * L.s);
                c.arc(cx, cy, r - lw / 2, 0, Math.PI * 2);
                c.lineWidth = lw;
                c.strokeStyle = col;
                c.stroke();
            }
        } else if (b.backing === 'plate') {
            roundRect(c, b.x, b.y, b.w, b.h, Math.min(b.w, b.h) * 0.14);
            c.fillStyle = col;
            badgeShadow(c, L, k, soft);
            c.fill();
        }
        // On a disc or plate the shadow belongs to the backing.
        badgeShadow(c, L, k, soft && b.backing !== 'disc' && b.backing !== 'plate');
        var a = b.art;
        // A shield that blends into the fill under it gets a thin fimbriation.
        var edge = badgeEdge(L);
        if (edge && !S.badge.opaque) {
            var ro = clamp(2.5 * L.s, 2, 3);
            var fc = fimbriation(edge, a, k, ro);
            c.drawImage(fc.canvas, a.x - fc.pad, a.y - fc.pad, a.w + 2 * fc.pad, a.h + 2 * fc.pad);
            c.shadowColor = 'transparent';
        }
        if (S.badge.opaque) {
            var rr = Math.min(a.w, a.h) * 0.14;
            roundRect(c, a.x, a.y, a.w, a.h, rr);
            c.fillStyle = '#fff';
            c.fill();
            c.shadowColor = 'transparent';
            c.save();
            roundRect(c, a.x, a.y, a.w, a.h, rr);
            c.clip();
            c.drawImage(S.badge.img, a.x, a.y, a.w, a.h);
            c.restore();
            roundRect(c, a.x, a.y, a.w, a.h, rr);
            c.lineWidth = 4 * L.s;
            c.strokeStyle = '#fff';
            c.stroke();
        } else {
            c.drawImage(S.badge.img, a.x, a.y, a.w, a.h);
        }
        c.restore();
    }

    // Is the badge (no backing) on a fill it blends into? -> the edge colour
    // (argent on a dark fill, sable on a light one) or null.
    function badgeEdge(L) {
        var b = L && L.badge;
        if (!b || !S.badge || !S.badge.rim || b.backing !== 'none') return null;
        // On the ground colour, or the plaque's white card.
        if (layoutInfo(L.layout).poster || L.art) {
            var s = Core.badgeSeparation(S.badge.rim, [L.layout === 'plaque' ? '#ffffff' : posterCols().ground]);
            return s.ok ? null : s.edge;
        }
        var a = b.art, on = null;
        L.fills.forEach(function (f) {
            if (on || (f.kind !== 'band' && f.kind !== 'panel' && f.kind !== 'plate' && f.kind !== 'tint')) return;
            if (a.x < f.x + f.w && f.x < a.x + a.w && a.y < f.y + f.h && f.y < a.y + a.h) on = f;
        });
        if (!on) return null;
        var sep = Core.badgeSeparation(S.badge.rim, on.kind === 'tint' ? [hexOk(S.doc.fill.c1, NAVY)] : fillStops());
        return sep.ok ? null : sep.edge;
    }
    // The fimbriation: the badge's alpha mask stamped at 8 offsets around a
    // circle of ro output px, filled with the edge colour (source-in), made
    // at device resolution and cached per badge, colour and size.
    var fimbCache = { key: '', canvas: null, pad: 0 };
    function fimbriation(edge, a, k, ro) {
        var key = edge + '|' + Math.round(a.w * k) + 'x' + Math.round(a.h * k) + '|' + ro + '|' + k;
        if (fimbCache.key === key && fimbCache.img === S.badge.img) return fimbCache;
        var pr = Math.max(1, ro * k);
        var aw = Math.max(1, Math.round(a.w * k)), ah = Math.max(1, Math.round(a.h * k)), pad = Math.ceil(pr) + 1;
        var cv = document.createElement('canvas');
        cv.width = aw + 2 * pad;
        cv.height = ah + 2 * pad;
        var x = cv.getContext('2d');
        for (var i = 0; i < 8; i++) {
            var t = i * Math.PI / 4;
            x.drawImage(S.badge.img, pad + Math.cos(t) * pr, pad + Math.sin(t) * pr, aw, ah);
        }
        x.globalCompositeOperation = 'source-in';
        x.fillStyle = edge;
        x.fillRect(0, 0, cv.width, cv.height);
        fimbCache = { key: key, img: S.badge.img, canvas: cv, pad: pad / k };
        return fimbCache;
    }

    function borderColor() {
        var v = S.doc.border.color;
        return v === 'white' ? '#ffffff' : (v === 'black' ? '#111111' : hexOk(S.doc.fill.c1, NAVY));
    }
    // The inset rule (thin, double) or mat, half a grid margin in; a circle on
    // the profile picture. Drawn under the text and the badge, so the crest
    // can break over it.
    function drawBorder(c, L) {
        var B = L.border;
        if (!B) return;
        c.save();
        c.strokeStyle = c.fillStyle = borderColor();
        if (B.style === 'mat') {
            c.beginPath();
            c.rect(0, 0, L.W, L.H);
            if (B.circle) c.arc(L.W / 2, L.H / 2, Math.min(L.W, L.H) / 2 - B.inset, 0, Math.PI * 2, true);
            else c.rect(B.inset, B.inset, L.W - 2 * B.inset, L.H - 2 * B.inset);
            c.fill('evenodd');
        } else {
            var lines = B.style === 'double' ? [B.inset, B.inset + B.lw + B.gap] : [B.inset];
            c.lineWidth = B.lw;
            lines.forEach(function (d) {
                var o = d + B.lw / 2;
                c.beginPath();
                if (B.circle) c.arc(L.W / 2, L.H / 2, Math.min(L.W, L.H) / 2 - o, 0, Math.PI * 2);
                else c.rect(o, o, L.W - 2 * o, L.H - 2 * o);
                c.stroke();
            });
        }
        c.restore();
    }

    // A card with scooped corners and a thin line inside, like a proclamation.
    function drawPlaque(c, f, L, k) {
        var draw = function (d) {
            var x = f.x + d, y = f.y + d, w = f.w - 2 * d, h = f.h - 2 * d, r = f.scoop;
            c.beginPath();
            c.arc(x, y, r, Math.PI / 2, 0, true);
            c.arc(x + w, y, r, Math.PI, Math.PI / 2, true);
            c.arc(x + w, y + h, r, -Math.PI / 2, Math.PI, true);
            c.arc(x, y + h, r, 0, -Math.PI / 2, true);
            c.closePath();
        };
        c.shadowColor = 'rgba(0,0,0,0.35)';
        c.shadowBlur = 20 * L.s * k;
        c.shadowOffsetY = 5 * L.s * k;
        c.fillStyle = '#ffffff';
        draw(0);
        c.fill();
        c.shadowColor = 'transparent';
        c.strokeStyle = posterCols().ground;
        c.lineWidth = 2.5 * L.s;
        draw(11 * L.s);
        c.stroke();
    }

    // Draws the frame over a photo already on the canvas: fills, the award
    // card's rule, the border, the date tile, the text, then the badge.
    function drawFrame(c, L, k, preview) {
        // Fade into the photo: the band or panel feathers out toward the main
        // photo area (eased); a sliver of photo on the other side is filled.
        if (S.doc.fill.mode === 'fade') {
            var c1 = hexOk(S.doc.fill.c1, NAVY), inner = L.border && !L.border.circle ? L.border.inner : 0;
            L.fills.forEach(function (f) {
                if (f.kind !== 'band' && f.kind !== 'panel') return;
                var fr = Core.fadeRects(f, L.W, L.H, inner);
                c.save();
                fr.solids.forEach(function (r) { c.fillStyle = c1; c.fillRect(r.x, r.y, r.w, r.h); });
                fr.fades.forEach(function (r) {
                    var g = c.createLinearGradient(r.x0, r.y0, r.x1, r.y1);
                    Core.FADE_STOPS.forEach(function (st) { g.addColorStop(st[0], rgba(c1, st[1])); });
                    c.fillStyle = g;
                    c.fillRect(r.x, r.y, r.w, r.h);
                });
                c.restore();
            });
        }
        L.fills.forEach(function (f) {
            c.save();
            if (f.kind === 'tint') c.globalAlpha = f.alpha;
            if (f.kind === 'ground') {
                c.beginPath();
                c.rect(f.x, f.y, f.w, f.h);
                c.clip();
                drawGround(c, L);
                drawPattern(c, L);
                c.restore();
                return;
            }
            if (f.kind === 'paper') { drawPlaque(c, f, L, k); c.restore(); return; }
            c.fillStyle = f.kind === 'pill' || f.kind === 'accent' ? posterCols().accent : fillFor(c, f);
            if (f.r) { roundRect(c, f.x, f.y, f.w, f.h, f.r); c.fill(); } else c.fillRect(f.x, f.y, f.w, f.h);
            c.restore();
        });
        L.rules.forEach(function (r) {
            c.save();
            c.strokeStyle = inkFor('fill').color;
            c.globalAlpha = 0.55;
            c.lineWidth = Math.max(1.5, 2 * L.s);
            c.strokeRect(r.x, r.y, r.w, r.h);
            c.restore();
        });
        drawBorder(c, L);
        if (L.tile) {
            c.save();
            c.fillStyle = inkFor('fill').color;
            roundRect(c, L.tile.x, L.tile.y, L.tile.w, L.tile.h, L.tile.w * 0.08);
            c.fill();
            c.restore();
        }
        L.texts.forEach(function (b) {
            if (b === L.title && ((preview && (S.editing || L.ghost)) || b.ink === 'letters')) return;   // letters: paintArt cut them from the photo
            drawBlock(c, b, L, k);
        });
        // An empty title shows where to tap, in the preview only.
        if (L.ghost && L.title) {
            c.save();
            c.globalAlpha = 0.45;
            drawBlock(c, L.title, L, k);
            c.restore();
        }
        drawBadge(c, L, k);
    }

    // Preview-only guides, drawn after the frame and never in an export: the
    // safe area (YouTube, the Facebook covers' phone crop), the X and
    // LinkedIn profile picture, the Story's action rail, and the circle a
    // profile picture is cropped to.
    function drawGuides(c, key, k) {
        var z = Core.SIZES[key];
        if (z.safe) {
            var b = Core.contentBox(key);
            c.save();
            c.fillStyle = 'rgba(0,0,0,0.35)';
            c.fillRect(0, 0, z.w, b.y);
            c.fillRect(0, b.y + b.h, z.w, z.h - b.y - b.h);
            c.fillRect(0, b.y, b.x, b.h);
            c.fillRect(b.x + b.w, b.y, z.w - b.x - b.w, b.h);
            c.setLineDash([12, 8]);
            c.lineWidth = 2 / k;
            c.strokeStyle = 'rgba(255,255,255,0.9)';
            c.strokeRect(b.x, b.y, b.w, b.h);
            c.restore();
        }
        var A = Core.avoidRect(key);
        if (A) {
            // ImpCore.avoidRect keeps text and the badge out of it. X and
            // LinkedIn show the profile picture over the bottom-left; a Story
            // its action buttons down the right.
            var ar = Math.min(A.w, A.h * 2) / 2;
            c.save();
            c.beginPath();
            if (A.kind === 'rail') c.rect(A.x, A.y, A.w, A.h);
            else c.arc(A.x + A.w / 2, A.y + A.h, ar, 0, Math.PI * 2);
            c.fillStyle = 'rgba(0,0,0,0.45)';
            c.fill();
            c.setLineDash([12, 8]);
            c.lineWidth = 2 / k;
            c.strokeStyle = 'rgba(255,255,255,0.9)';
            c.stroke();
            c.restore();
        }
        if (z.circle) {
            var r = Math.min(z.w, z.h) / 2;
            c.save();
            c.beginPath();
            c.rect(0, 0, z.w, z.h);
            c.arc(z.w / 2, z.h / 2, r, 0, Math.PI * 2, true);
            c.fillStyle = 'rgba(0,0,0,0.55)';
            c.fill('evenodd');
            c.beginPath();
            c.arc(z.w / 2, z.h / 2, r, 0, Math.PI * 2);
            c.setLineDash([12, 8]);
            c.lineWidth = 2 / k;
            c.strokeStyle = 'rgba(255,255,255,0.9)';
            c.stroke();
            c.restore();
        }
    }

    // ---- preview ----

    var view = { cssW: 0, cssH: 0, k: 1 };
    var rafId = 0;

    // A size's crop (in its oriented photo): stored once panned or zoomed,
    // else the largest crop centred on the focal point (not stored, so
    // looking at a size is never an undo step).
    // R: the frame the crop fills, when it isn't the canvas (an art layout's
    // photo); at: where in it the subject goes.
    function cropFor(key, R, at) {
        var z = R || Core.SIZES[key], o = od(key), c = S.doc.crops[key];
        return c ? Core.fitCrop(c, o.w, o.h, z.w, z.h) : Core.initialCrop(o.w, o.h, z.w, z.h, o.fx, o.fy, at);
    }
    // The frame of the photo on the canvas in view.
    function photoFrame() {
        var L = S.lastLayout, z = size();
        return L && L.region ? { x: L.photo.x, y: L.photo.y, w: L.photo.w, h: L.photo.h, at: L.at } : { x: 0, y: 0, w: z.w, h: z.h };
    }

    function fitCanvas() {
        if (!S.open || els.box.hidden) return;
        var z = size();
        var areaW = els.area.clientWidth - (parseFloat(getComputedStyle(els.area).paddingLeft) || 0) * 2;
        // The canvas takes the centre column: as wide as the column, and as tall as
        // the first screen leaves under the page header (the tools live in the
        // sticky right sidebar, so nothing sits above it). 360px floor.
        var areaCs = getComputedStyle(els.area);
        var areaTop = els.area.getBoundingClientRect().top + window.pageYOffset;
        var below = (parseFloat(areaCs.paddingTop) || 0) + (parseFloat(areaCs.paddingBottom) || 0)
            + (els.hint && !els.hint.hidden ? els.hint.offsetHeight + 12 : 0) + 16;
        // 10% over the first-screen fit: a short scroll shows the rest while the
        // sticky sidebar (edit tools + exports) stays in view beside it.
        var maxH = Math.max(360, Math.min((window.innerHeight - areaTop - below) * 1.1, 1400));
        if (phone.on()) maxH = phone.room() - (els.hint.offsetHeight ? els.hint.offsetHeight + 6 : 0);
        var w = Math.max(160, Math.min(areaW, 1600));
        var h = w * z.h / z.w;
        if (h > maxH) { h = maxH; w = h * z.w / z.h; }
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        view.cssW = Math.round(w);
        view.cssH = Math.round(h);
        canvas.style.width = view.cssW + 'px';
        canvas.style.height = view.cssH + 'px';
        canvas.width = Math.round(view.cssW * dpr);
        canvas.height = Math.round(view.cssH * dpr);
        view.k = canvas.width / z.w;
    }

    function draw() {
        rafId = 0;
        if (!S.open || (S.photo && !S.display)) return;
        checkpoint();
        var z = size();
        phone.title(S.doc.title || z.label, (S.doc.title ? z.label + ', ' : '') + z.w + ' \u00d7 ' + z.h + ' pixels');
        var r = S.photo ? S.display.naturalWidth / S.photo.Width : 1;
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.setTransform(view.k, 0, 0, view.k, 0, 0);
        var L = paint(ctx, S.doc.size, view.k, S.looked || S.display, r, 'preview');
        S.lastLayout = L;
        canvas.setAttribute('aria-label', 'Post preview, ' + z.label + ': ' + (S.doc.title || (S.photo && S.photo.Title) || 'untitled')
            + (L.credit ? '. ' + L.credit.lines.join(' ') : ''));
        if (S.editing) placeEditor();
        drawLayoutThumbs();
        syncShieldNote(L);
        syncPhotoControls();
        syncAlt();
        syncCaption();
        scheduleSizes();
    }

    function redraw() { if (!rafId) rafId = window.requestAnimationFrame(draw); }

    var lookTimer = 0;
    function lookChanged() {
        updateToolValues();
        invalidateShare();
        if (lookTimer) return;
        lookTimer = window.requestAnimationFrame(function () {
            lookTimer = 0;
            rebuildLooked();
            redraw();
        });
    }

    // ---- canvas gestures ----

    var pointers = {};
    var gesture = null;

    function toOutput(ev) {
        var rect = canvas.getBoundingClientRect();
        var z = size();
        return { x: (ev.clientX - rect.left) * z.w / rect.width, y: (ev.clientY - rect.top) * z.h / rect.height };
    }
    function inBox(p, b, slop) {
        slop = slop || 0;
        return !!b && p.x >= b.x - slop && p.x <= b.x + b.w + slop && p.y >= b.y - slop && p.y <= b.y + b.h + slop;
    }
    function hit(p) {
        var L = S.lastLayout;
        if (!L) return null;
        if (L.badge && inBox(p, L.badge, 0)) return 'badge';
        // The title's whole column (in a band: the band beside the badge) opens it, not just the glyphs.
        if (L.title && L.title.hit && inBox(p, L.title.hit, 12 * L.s)) return 'title';
        return null;
    }

    // The whole-photo fits show all of it: nothing to move.
    var fitNoted = 0;
    function canMove() {
        if (fitFor(S.doc.size).mode === 'fill') return true;
        if (Date.now() - fitNoted > 4000) say('This size shows the whole photo. Choose Fill under Photo to move or zoom it.');
        fitNoted = Date.now();
        return false;
    }
    function panBy(dxCss, dyCss) {
        if (!S.photo || !canMove()) return;
        var R = photoFrame(), crop = cropFor(S.doc.size, R, R.at), o = od(S.doc.size), k = size().w / view.cssW;
        S.doc.crops[S.doc.size] = Core.panCrop(crop, -dxCss * k * crop.w / R.w, -dyCss * k * crop.h / R.h, o.w, o.h);
        mark('crop:' + S.doc.size);
        redraw();
    }
    function zoomAt(factor, clientX, clientY) {
        if (!S.photo || !canMove()) return;
        var R = photoFrame(), crop = cropFor(S.doc.size, R, R.at), o = od(S.doc.size);
        var z = size();
        var rect = canvas.getBoundingClientRect();
        var fx = clientX == null ? 0.5 : clamp(((clientX - rect.left) * z.w / rect.width - R.x) / R.w, 0, 1);
        var fy = clientY == null ? 0.5 : clamp(((clientY - rect.top) * z.h / rect.height - R.y) / R.h, 0, 1);
        S.doc.crops[S.doc.size] = Core.zoomCrop(crop, factor, crop.x + fx * crop.w, crop.y + fy * crop.h, o.w, o.h, R.w, R.h);
        mark('crop:' + S.doc.size);
        redraw();
    }

    canvas.addEventListener('pointerdown', function (ev) {
        if (!S.open || S.editing) return;
        if (ev.pointerType === 'mouse' && ev.button !== 0) return;
        canvas.setPointerCapture(ev.pointerId);
        canvas.style.cursor = '';
        pointers[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
        var ids = Object.keys(pointers);
        if (ids.length === 1) {
            gesture = { kind: 'pan', sx: ev.clientX, sy: ev.clientY, lx: ev.clientX, ly: ev.clientY, t: Date.now(), moved: false };
            canvas.classList.add('is-dragging');
        } else if (ids.length === 2) {
            var a = pointers[ids[0]], b = pointers[ids[1]];
            gesture = { kind: 'pinch', d: Math.hypot(a.x - b.x, a.y - b.y) || 1, moved: true };
        }
    });
    canvas.addEventListener('pointermove', function (ev) {
        if (!S.open) return;
        if (!pointers[ev.pointerId]) {
            if (ev.pointerType === 'mouse' && !S.editing) {
                var h = hit(toOutput(ev));
                canvas.style.cursor = h === 'title' ? 'text' : (h === 'badge' ? 'pointer' : '');
            }
            return;
        }
        pointers[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
        if (!gesture) return;
        if (gesture.kind === 'pan') {
            if (Math.abs(ev.clientX - gesture.sx) > 5 || Math.abs(ev.clientY - gesture.sy) > 5) gesture.moved = true;
            if (gesture.moved) panBy(ev.clientX - gesture.lx, ev.clientY - gesture.ly);
            gesture.lx = ev.clientX;
            gesture.ly = ev.clientY;
        } else if (gesture.kind === 'pinch') {
            var ids = Object.keys(pointers);
            if (ids.length < 2) return;
            var a = pointers[ids[0]], b = pointers[ids[1]];
            var d = Math.hypot(a.x - b.x, a.y - b.y) || 1;
            zoomAt(d / gesture.d, (a.x + b.x) / 2, (a.y + b.y) / 2);
            gesture.d = d;
        }
    });
    function endPointer(ev) {
        if (!pointers[ev.pointerId]) return;
        delete pointers[ev.pointerId];
        var g = gesture;
        if (!Object.keys(pointers).length) {
            gesture = null;
            canvas.classList.remove('is-dragging');
            sealSoon();   // the next drag is its own step
            if (g && g.kind === 'pan' && !g.moved && ev.type === 'pointerup' && Date.now() - g.t < 600) {
                var h = hit(toOutput(ev));
                if (h === 'badge') flipBadge();
                else if (h === 'title') openEditor();
            }
        } else if (g && g.kind === 'pinch') {
            // One finger left: carry on panning from where it is.
            var id = Object.keys(pointers)[0];
            gesture = { kind: 'pan', sx: 0, sy: 0, lx: pointers[id].x, ly: pointers[id].y, t: 0, moved: true };
        }
    }
    canvas.addEventListener('pointerup', endPointer);
    canvas.addEventListener('pointercancel', endPointer);
    canvas.addEventListener('wheel', function (ev) {
        if (!S.photo) return;
        ev.preventDefault();
        var dy = ev.deltaMode === 1 ? ev.deltaY * 16 : ev.deltaY;
        zoomAt(Math.exp(-dy * 0.0015), ev.clientX, ev.clientY);
    }, { passive: false });
    canvas.addEventListener('keydown', function (ev) {
        if (!S.open) return;
        var step = ev.shiftKey ? 60 : 15;
        var k = ev.key;
        if (k === 'ArrowLeft') panBy(step, 0);
        else if (k === 'ArrowRight') panBy(-step, 0);
        else if (k === 'ArrowUp') panBy(0, step);
        else if (k === 'ArrowDown') panBy(0, -step);
        else if (k === '+' || k === '=') zoomAt(1.1);
        else if (k === '-' || k === '_') zoomAt(1 / 1.1);
        else if (k === 'Enter' && hasTitle(curLayout())) openEditor();
        else return;
        ev.preventDefault();
    });

    // ---- title editor (contenteditable over the canvas text box) ----

    var editBefore = '';

    function placeEditor() {
        var L = S.lastLayout;
        if (!L || !L.title) return;
        var f = fontByKey(S.doc.font);
        var sc = view.cssW / L.W;
        var b = L.title.edit || L.title.box;
        var st = els.edit.style;
        st.left = (b.x * sc) + 'px';
        st.top = (L.title.top * sc) + 'px';
        st.width = (b.w * sc) + 'px';
        st.minHeight = (L.title.px * sc * 1.1) + 'px';
        st.font = fontCss(f, L.title.px * sc);
        st.lineHeight = (L.title.lineH * sc) + 'px';
        st.textAlign = L.title.align;
        st.color = blockInk(L.title, L).color;
        st.caretColor = st.color;
    }

    function openEditor() {
        if (!S.open) return;
        // Layouts without a title (corner tag, watermark, no frame) switch to the headline.
        if (!hasTitle(curLayout())) {
            setLayout('poster_headline');
            syncLayoutControls();
            updateToolValues();
            draw();
        }
        if (isSheet()) closeAllPops();   // the sheet would cover the canvas; the sidebar does not
        editBefore = S.doc.title;
        S.editing = true;
        els.edit.textContent = S.doc.title;
        els.edit.hidden = false;
        draw();
        els.edit.focus();
        var range = document.createRange();
        range.selectNodeContents(els.edit);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
    }

    function closeEditor(keep) {
        if (!S.editing) return;
        if (!keep) {
            S.doc.title = editBefore;
        }
        S.editing = false;
        els.edit.hidden = true;
        draw();
        canvas.focus({ preventScroll: true });
    }

    els.edit.addEventListener('input', function () {
        var t = els.edit.textContent.replace(/\s+/g, ' ');
        // 120 characters as people count them (an emoji is one, never split).
        if (Core.graphemes(t).length > 120) {
            t = Core.clampText(t, 120);
            els.edit.textContent = t;
            // Rewriting the text resets the caret: put it back at the end.
            var r = document.createRange();
            r.selectNodeContents(els.edit);
            r.collapse(false);
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(r);
        }
        S.doc.title = t.trim();
        syncFieldInputs();
        redraw();
    });
    els.edit.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); closeEditor(true); } else if (ev.key === 'Escape') { ev.preventDefault(); closeEditor(false); }
    });
    els.edit.addEventListener('paste', function (ev) {
        ev.preventDefault();
        var text = ((ev.clipboardData || window.clipboardData).getData('text') || '').replace(/\s+/g, ' ');
        if (document.execCommand) document.execCommand('insertText', false, text);
    });
    els.edit.addEventListener('blur', function () { closeEditor(true); });

    function flipBadge() {
        if (!S.open) return;
        var lay = curLayout();
        var wide = size().w / size().h >= 1.5, art = layoutInfo(lay).art;
        if ((layoutInfo(lay).poster && !wide) || (art && (!wide ? ['bleed', 'notch', 'block'].indexOf(lay) < 0 : lay === 'letters'))) { say('The mark stays at the top on this size.'); return; }
        if (lay === 'crest_card') { say('The shield is centred in this layout.'); return; }
        var to = sideFor(lay, S.doc.size) === 'left' ? 'right' : 'left';
        S.doc.sides[lay] = to;
        say((lay === 'side_panel' || lay === 'split' || art || layoutInfo(lay).poster ? 'Panel' : 'Shield') + ' moved to the ' + to + '.');
        draw();
    }

    // A long list scrolling inside its section gets a fading bottom edge with a
    // down caret while more options are below it. Decorative (aria-hidden);
    // clicking it scrolls the list down most of a page.
    function moreCaret(list) {
        if (!list) return function () {};
        var caret = document.createElement('div');
        caret.className = 'imp-more-caret';
        caret.setAttribute('aria-hidden', 'true');
        caret.innerHTML = '<i class="fas fa-chevron-down"></i>';
        list.appendChild(caret);
        function update() {
            var more = list.scrollHeight - list.scrollTop - list.clientHeight > 4;
            caret.classList.toggle('is-shown', more);
        }
        list.addEventListener('scroll', update, { passive: true });
        caret.addEventListener('click', function () {
            list.scrollBy({ top: list.clientHeight * 0.8, behavior: 'smooth' });
        });
        return update;
    }
    var caretUpdates = [];

    // ---- toolbar ----

    var tools = ['words', 'size', 'layout', 'photo', 'color', 'font', 'shield', 'look', 'border', 'alt'];
    var STYLE_TOOLS = ['color', 'font', 'shield', 'look', 'border'];
    var openTool = null;

    function pop(name) { return $('imp-p-' + name); }
    function toolBtn(name) { return $('imp-t-' + name); }

    function closeAllPops(returnFocus) {
        if (!openTool) return;
        var name = openTool;
        openTool = null;
        var p = pop(name), b = toolBtn(name);
        if (p) p.hidden = true;
        if (b) b.setAttribute('aria-expanded', 'false');
        toolRowHint();
        phone.measure();
        if (returnFocus && b) b.focus();
    }

    function openPop(name) {
        closeAllPops();
        var p = pop(name), b = toolBtn(name);
        if (!p || !b) return;
        openTool = name;
        p.hidden = false;
        toolRowHint();
        b.setAttribute('aria-expanded', 'true');
        // In the sidebar the section opens in place under its row. Scroll the
        // sidebar's tool list to show as much of it as fits, never hiding the row.
        if (!isSheet()) {
            var list = b.closest('.imp-tools'), tool = b.parentNode;
            var top = tool.offsetTop - list.offsetTop, bottom = top + tool.offsetHeight;
            list.scrollTop = Math.min(top, Math.max(list.scrollTop, bottom - list.clientHeight));
        }
        // A long choice list (sizes, fonts) scrolls to the current choice.
        var inner = p.querySelector('#imp-size-list, #imp-font-list');
        var cur = inner && inner.querySelector('input:checked');
        if (cur) inner.scrollTop = Math.max(0, cur.closest('label').offsetTop - inner.offsetTop - inner.clientHeight / 2);
        caretUpdates.forEach(function (u) { u(); });
        var first = p.querySelector('input:checked')
            || Array.prototype.filter.call(p.querySelectorAll('input, select, textarea, button'), function (el) { return el.offsetParent !== null && !el.disabled; })[0];
        // On a phone, focus in a text field would put the keyboard over the sheet before anything is read.
        if (phone.on()) first = p.querySelector('.imp-sheet-done') || first;
        if (name === 'photo') phone.photos();
        if (name === 'layout') { drawArtChoices(); drawLayoutThumbs(); }
        if (first) first.focus({ preventScroll: true });
        phone.measure();
    }

    function isSheet() { return window.matchMedia('(max-width: 700px)').matches; }

    // Style: color, font, shield, look and border, folded away under one row.
    function openStyle(on) {
        var b = toolBtn('style'), box = $('imp-style-tools');
        if (!b || !box) return;
        if (!on && STYLE_TOOLS.indexOf(openTool) >= 0) closeAllPops();
        box.hidden = !on;
        b.setAttribute('aria-expanded', on ? 'true' : 'false');
        toolRowHint();
        if (!on) return;
        var list = b.closest('.imp-tools');
        if (isSheet()) list.scrollTo({ left: b.parentNode.offsetLeft - list.offsetLeft, behavior: reduceMotion() ? 'auto' : 'smooth' });
        else list.scrollTop = Math.max(list.scrollTop, box.offsetTop - list.offsetTop + box.offsetHeight - list.clientHeight);
    }
    if (toolBtn('style')) toolBtn('style').addEventListener('click', function () { openStyle($('imp-style-tools').hidden); });

    tools.forEach(function (name) {
        var b = toolBtn(name);
        if (!b) return;
        b.addEventListener('click', function () {
            if (openTool === name) closeAllPops(); else openPop(name);
        });
        var p = pop(name);
        [p, b].forEach(function (el) {
            if (!el) return;
            el.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape' && openTool === name) { ev.preventDefault(); closeAllPops(true); }
            });
        });
    });
    // The phone sheet closes on a tap outside it; the sidebar's sections stay
    // open while the canvas is dragged or edited.
    document.addEventListener('pointerdown', function (ev) {
        if (!openTool || !isSheet()) return;
        var p = pop(openTool), b = toolBtn(openTool);
        if ((p && p.contains(ev.target)) || (b && b.contains(ev.target))) return;
        // The phone editor keeps the whole picture in view over the sheet: it can be moved with the sheet open.
        if (phone.on() && els.box.contains(ev.target)) return;
        // The date picker's calendar hangs off the body, but belongs to the sheet.
        if (ev.target.closest && ev.target.closest('.flatpickr-calendar')) return;
        closeAllPops();
    });

    // The phone editor: the open post takes the whole screen (imp-phone.js).
    var phone = window.ImpPhone.editor({
        studio: els.studio, toolbar: els.toolbar, area: els.area, box: els.box,
        back: { label: 'Back to your posts', go: function () { openStart(); } },
        bar: { undo: els.undo, redo: els.redo, save: els.savePost, state: $('imp-save-state') },
        menu: [$('imp-context'), els.resetAll, $('imp-help-btn')],
        photos: { strip: els.studio.querySelector('.imp-strip'), pop: pop('photo'), rule: 'Photos may never show anyone under 18.' },
        msgs: [els.error],
        finish: { label: 'Share', icon: 'fa-share-nodes', title: 'Share your post', nodes: [els.toolbar.querySelector('.imp-exports'), els.caption] },
        closeTool: function () { closeAllPops(); },
        fit: function () { if (S.open) { fitCanvas(); draw(); } }
    });

    function setToolsEnabled(on) {
        tools.concat('style').forEach(function (name) { var b = toolBtn(name); if (b) b.disabled = !on; });
        [els.dl, els.dlAll, els.share, els.makeFlyer, els.planAttach, els.planAttachAll, els.planAdd].forEach(function (b) { if (b) b.disabled = !on || isBusy(); });
        if (els.stageBar) els.stageBar.hidden = !on;
        syncPhotoControls();
        syncSave();
        syncHistoryButtons();
    }

    function updateToolValues() {
        var z = size();
        if (z.group !== 'posts') showMoreSizes(true);
        $('imp-v-size').textContent = z.label;
        var stageTitle = $('imp-stage-title');
        if (stageTitle) stageTitle.textContent = z.label;
        var lk = S.doc.look;
        $('imp-v-look').textContent = (LOOKS[lk.kind] || LOOKS.none) + (lk.brightness || lk.contrast || lk.saturation || lk.warmth || lk.vignette ? ', adjusted' : '');
        var ft = fitFor(S.doc.size);
        $('imp-v-words').textContent = S.doc.title;
        $('imp-v-photo').textContent = !S.photo ? 'None' : FITS[ft.mode] + (ft.flip ? ', flipped' : '') + (ft.rot ? ', ' + ft.rot + '\u00b0' : '');
        $('imp-v-alt').textContent = S.doc.alt ? 'Edited' : 'Auto';
        $('imp-v-layout').textContent = layoutInfo(curLayout()).label;
        var sh = S.doc.shield;
        $('imp-v-shield').textContent = SH_SIZES[sh.size] + (layoutInfo(curLayout()).band ? ', ' + SH_PLACES[sh.placement] : '');
        $('imp-v-border').textContent = BORDERS[S.doc.border.style];
        $('imp-v-font').textContent = fontByKey(S.doc.font).label;
        $('imp-v-color').textContent = FILL_MODES[S.doc.fill.mode] || 'Solid';
        var g = groupOf(S.doc.size), n = SIZE_KEYS.filter(function (k) { return groupOf(k) === g; }).length;
        var zipHint = n > 1 ? 'Zips the ' + n + ' ' + groupLabel(g).toLowerCase() + ' sizes.' : 'Zips the ' + groupLabel(g).toLowerCase().replace(/s$/, '') + '.';
        $('imp-dl-all-hint').textContent = zipHint;
        if (els.dlAll) els.dlAll.setAttribute('data-tip', zipHint);   // the hint line is hidden; the tooltip carries it
        $('imp-v-swatch').style.background = fillCss();
        syncTinctureWarn();
        syncSwatchPressed();
        syncProfileNote();
    }

    // A profile picture shows as a small avatar, where no burned-in credit
    // can be read. The credit stays on the image (the release asks for it),
    // and the studio asks for it in the bio or the post too.
    function syncProfileNote() {
        var el = els.profileNote;
        if (!el) return;
        var on = S.doc.size === 'profile' && showCredit();
        el.hidden = !on;
        el.textContent = on ? 'Too small to read as an avatar: put \u201c' + creditText() + '\u201d in your bio or the post as well.' : '';
        if (S.open) sheetHeight();
    }

    function showMoreSizes(on) {
        $('imp-more-sizes').hidden = on;
        $('imp-more-sizes').setAttribute('aria-expanded', on ? 'true' : 'false');
        $('imp-more-sizes-list').hidden = !on;
    }
    // Size: grouped; each size restores its own crop and frame.
    // The size's shape, fitted in a 44 x 28 box.
    function thumb(z) {
        var r = z.w / z.h, w = 44, h = 28;
        if (r > w / h) h = w / r; else w = h * r;
        return 'width:' + Math.round(w) + 'px;height:' + Math.round(h) + 'px';
    }
    (function () {
        var list = $('imp-size-list');
        // Posts first; the covers, banners and profile pictures behind "More sizes".
        list.innerHTML = Core.SIZE_GROUPS.map(function (g, i) {
            var keys = SIZE_KEYS.filter(function (k) { return groupOf(k) === g.key; });
            return (i === 1 ? '<button type="button" class="imp-btn imp-btn-secondary imp-pop-reset" id="imp-more-sizes" aria-expanded="false" aria-controls="imp-more-sizes-list">More sizes: covers and profile pictures</button><div id="imp-more-sizes-list" hidden>' : '')
                + '<p class="imp-pop-group" id="imp-size-g-' + g.key + '">' + esc(g.label) + '</p>'
                + '<div role="group" aria-labelledby="imp-size-g-' + g.key + '">' + keys.map(function (k) {
                    var z = Core.SIZES[k];
                    var note = z.safe ? ' · keep words in the middle ' + z.safe.w + ' &times; ' + z.safe.h : (z.circle ? ' · shown as a circle' : '');
                    return '<label class="imp-check imp-size-opt"><input type="radio" name="imp-size" value="' + k + '"'
                        + (k === S.doc.size ? ' checked' : '') + '><span class="imp-size-thumb" aria-hidden="true"><span class="imp-size-shape'
                        + (z.circle ? ' is-circle' : '') + '" style="' + thumb(z) + '"></span></span><span><strong>'
                        + esc(z.label) + '</strong><span class="imp-size-px">' + z.w + ' &times; ' + z.h + note + '</span></span></label>';
                }).join('') + '</div>';
        }).join('') + '</div>';
        $('imp-more-sizes').addEventListener('click', function () {
            showMoreSizes(true);
            var r = $('imp-more-sizes-list').querySelector('input');
            if (r) r.focus();
            caretUpdates.forEach(function (u) { u(); });
        });
        list.addEventListener('change', function (ev) {
            if (ev.target.name !== 'imp-size') return;
            switchSize(ev.target.value);
        });
    })();

    caretUpdates.push(moreCaret($('imp-size-list')));

    // Look: the photo's treatment (kind + strength), the scrim and vignette
    // (overlays, no pixel rebuild), and the warmth, saturation, brightness
    // and contrast adjustments.
    var LOOK_SLIDERS = {
        'imp-strength': { key: 'strength', k: 100, out: 'imp-strength-out', fmt: function (v) { return v + '%'; }, rebuild: true },
        'imp-scrim-amt': { key: 'scrimAmount', k: 100, out: 'imp-scrim-out', fmt: function (v) { return v + '%'; } },
        'imp-vignette': { key: 'vignette', k: 100, out: 'imp-vignette-out', fmt: function (v) { return v + '%'; } },
        'imp-warmth': { key: 'warmth', k: 100, out: 'imp-warmth-out', rebuild: true },
        'imp-sat': { key: 'saturation', k: 100, out: 'imp-sat-out', rebuild: true },
        'imp-bright': { key: 'brightness', k: 100, out: 'imp-bright-out', rebuild: true },
        'imp-contrast': { key: 'contrast', k: 100, out: 'imp-contrast-out', rebuild: true }
    };
    function signed(v) { return (v > 0 ? '+' : '') + v; }
    // The brand colours above the Tint colour input, and for Duotone (whose
    // dark end is the banner colour, so a brand swatch there sets the banner).
    function syncLookBrand() {
        var box = $('imp-look-brand'), row = $('imp-look-brand-sw');
        if (!box || !row) return;
        var kind = S.doc.look.kind;
        box.hidden = !row.children.length || (kind !== 'tint' && kind !== 'duotone');
        var on = hexOk(kind === 'duotone' ? S.doc.fill.c1 : S.doc.look.tint, '').toLowerCase();
        Array.prototype.forEach.call(row.querySelectorAll('.imp-sw'), function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-hex').toLowerCase() === on ? 'true' : 'false');
        });
    }
    function syncLookControls() {
        var l = S.doc.look, p = pop('look');
        var r = p.querySelector('input[name="imp-look"][value="' + l.kind + '"]');
        if (r) r.checked = true;
        r = p.querySelector('input[name="imp-scrim"][value="' + (l.scrim || 'auto') + '"]');
        if (r) r.checked = true;
        $('imp-tint').value = hexOk(l.tint, '#3a6db5');
        Object.keys(LOOK_SLIDERS).forEach(function (id) {
            var d = LOOK_SLIDERS[id], el = $(id);
            if (!el) return;
            // Set even while focused: a slider has no caret to lose, and after
            // undo a stale value would be re-applied by the next arrow key.
            el.value = Math.round((+l[d.key] || 0) * d.k);
            $(d.out).textContent = (d.fmt || signed)(+el.value);
        });
        show($('imp-tint-row'), l.kind === 'tint');
        show($('imp-duo-hint'), l.kind === 'duotone');
        syncLookBrand();
        show($('imp-strength-row'), l.kind !== 'none');
        show($('imp-scrim-row'), scrimMode(S.doc.size) !== 'off');
    }
    (function () {
        var p = pop('look');
        p.addEventListener('change', function (ev) {
            var t = ev.target;
            if (t.name === 'imp-look') {
                S.doc.look.kind = t.value;
                // One click gives the full look; the slider softens it.
                S.doc.look.strength = 1;
                syncLookControls();
                lookChanged();
            } else if (t.name === 'imp-scrim') {
                S.doc.look.scrim = t.value;
                syncLookControls();
                updateToolValues();
                draw();
            }
        });
        p.addEventListener('click', function (ev) {
            var b = ev.target.closest('#imp-look-brand-sw .imp-sw');
            if (!b) return;
            var hex = hexOk(b.getAttribute('data-hex'), NAVY);
            if (S.doc.look.kind === 'duotone') {
                S.brandTouched.fill = true;
                S.doc.fill.c1 = hex;
                syncColorControls();
                syncLookBrand();
                colorChanged();
                say('Banner and shadow color: ' + b.getAttribute('data-tip') + '.');
                return;
            }
            S.doc.look.tint = hex;
            syncLookControls();
            lookChanged();
            say('Wash color: ' + b.getAttribute('data-tip') + '.');
        });
        p.addEventListener('input', function (ev) {
            var t = ev.target, d = LOOK_SLIDERS[t.id];
            if (t.id === 'imp-tint') {
                S.doc.look.tint = hexOk(t.value, NAVY);
                mark('look:tint');
                lookChanged();
                return;
            }
            if (!d) return;
            S.doc.look[d.key] = t.value / d.k;
            $(d.out).textContent = (d.fmt || signed)(+t.value);
            mark('look:' + d.key);
            if (d.rebuild) lookChanged(); else { updateToolValues(); redraw(); }
        });
        // A slider let go is the end of its step.
        p.addEventListener('change', function (ev) { if (LOOK_SLIDERS[ev.target.id]) sealSoon(); });
        $('imp-look-reset').addEventListener('click', function () {
            var keep = S.doc.look.tint;
            S.doc.look = newDoc().look;
            S.doc.look.tint = keep;
            syncLookControls();
            lookChanged();
            say('The look is back to the original photo.');
        });
    })();

    // Layout: a picker of mini diagrams, the text fields the layout uses, the
    // band height, and the credit.
    // Each icon is a 40 x 28 sketch: the photo is the outline, the colour is
    // currentColor, the shield a small pointed shape.
    // The layouts on offer, plus the one in use when a saved post is on a retired one.
    function renderLayouts(cur) {
        var grid = $('imp-layout-grid');
        var list = Core.LAYOUTS.filter(function (l) { return !l.retired || l.key === cur; });
        var sig = list.map(function (l) { return l.key; }).join();
        if (grid.getAttribute('data-list') === sig) return;
        grid.setAttribute('data-list', sig);
        laySig = '';
        var group = function (name, art) {
            return '<p class="imp-layout-h">' + name + '</p>' + list.filter(function (l) { return !!l.art === art; }).map(function (l) {
                return '<label class="imp-layout-opt"><input type="radio" name="imp-layout" value="' + l.key + '">'
                    + '<span class="imp-layout-card"><span class="imp-layout-pic"><canvas data-layout="' + l.key + '" aria-hidden="true"></canvas></span>'
                    + '<span class="imp-layout-name">' + esc(l.label) + '</span></span></label>';
            }).join('');
        };
        grid.innerHTML = group('Classic', false) + group('Shapes and frames', true);
    }
    // Each choice drawn as this very post in that layout, one per frame, while the picker is open.
    var laySig = '', layQueue = [], layRaf = 0;
    function drawLayoutThumbs() {
        if (openTool !== 'layout' || !S.open || (S.photo && !S.display)) return;
        var sig = sizeSig(S.doc.size) + S.doc.size;
        if (sig === laySig) return;
        laySig = sig;
        layQueue = Array.prototype.slice.call($('imp-layout-grid').querySelectorAll('canvas'));
        if (!layRaf) layRaf = window.requestAnimationFrame(layStep);
    }
    function layStep() {
        layRaf = 0;
        var cv = layQueue.shift();
        if (!cv || !S.open || openTool !== 'layout' || (S.photo && !S.display)) { layQueue = []; laySig = ''; return; }
        var d = S.doc, key = d.size, z = size(), k = Math.min(116 / z.w, 92 / z.h), dpr = Math.min(window.devicePixelRatio || 1, 2);
        cv.style.width = Math.round(z.w * k) + 'px';
        cv.style.height = Math.round(z.h * k) + 'px';
        cv.width = Math.round(z.w * k * dpr);
        cv.height = Math.round(z.h * k * dpr);
        var x = cv.getContext('2d');
        k = cv.width / z.w;
        x.setTransform(k, 0, 0, k, 0, 0);
        // As if it were chosen, with a sample headline when there is none yet.
        var lays = {};
        lays[key] = cv.getAttribute('data-layout');   // set on the size itself: the profile picture has a default of its own
        S.doc = Object.assign({}, d, { layouts: lays, title: d.title || 'Your headline' });
        try { paint(x, key, k, S.looked || S.display, S.photo ? S.display.naturalWidth / S.photo.Width : 1, 'thumb'); } finally { S.doc = d; }
        if (layQueue.length) layRaf = window.requestAnimationFrame(layStep);
    }

    // The shape, edge and pattern choices, drawn in the page's own ink.
    function renderArtChoices() {
        [['shape', Core.SHAPES], ['edge', Core.EDGES], ['pattern', Core.PATTERNS]].forEach(function (p) {
            $('imp-' + p[0] + '-list').innerHTML = p[1].map(function (o) {
                return '<label class="imp-layout-opt"><input type="radio" name="imp-' + p[0] + '" value="' + o.key + '">'
                    + '<span class="imp-layout-card"><canvas class="imp-art-pic" data-art="' + p[0] + '" data-key="' + o.key + '" width="160" height="112" aria-hidden="true"></canvas>'
                    + '<span class="imp-layout-name">' + esc(o.label) + '</span></span></label>';
            }).join('');
        });
    }
    function drawArtChoices() {
        Array.prototype.forEach.call(pop('layout').querySelectorAll('.imp-art-pic'), function (cv) {
            var key = cv.getAttribute('data-key');
            Art.picture(cv, cv.getAttribute('data-art'), key, window.getComputedStyle(cv).color, posterCols(), Core.SHAPES.filter(function (x) { return x.key === key; })[0]);
        });
    }
    renderArtChoices();

    // Words: only the fields the layout sets. On an award the headline is the
    // person's name. (The headline can also be typed on the canvas.)
    function syncFieldInputs() {
        var d = S.doc;
        var map = { rank: d.fields.rank, title: d.title, award: d.fields.award, subtitle: d.fields.subtitle, date: d.fields.date, place: d.fields.place, when: d.fields.when, eyebrow: d.fields.eyebrow };
        Object.keys(map).forEach(function (k) {
            var el = $('imp-f-' + k);
            if (!el || document.activeElement === el || el.value === map[k]) return;
            if (el._flatpickr) el._flatpickr.setDate(map[k] || [], false);   // keeps the readable field in step
            else el.value = map[k];
        });
    }
    // Date: the house Flatpickr (a readable "June 14, 2026" field over the
    // ISO value the layout reads). Without it the native date input stays.
    (function () {
        var el = $('imp-f-date');
        if (!el || typeof window.flatpickr !== 'function') return;
        var fp = window.flatpickr(el, {
            altInput: true, altFormat: 'F j, Y', dateFormat: 'Y-m-d', disableMobile: true,
            onChange: function (sel, iso) {
                S.doc.fields.date = iso || '';
                mark('field:imp-f-date');
                redraw();
                sealSoon();
            }
        });
        if (fp && fp.altInput) {
            fp.altInput.id = 'imp-f-date-alt';
            var lab = $('imp-f-date-l');
            if (lab) lab.htmlFor = 'imp-f-date-alt';
            fp.altInput.setAttribute('autocomplete', 'off');
        }
    })();
    function syncLayoutControls() {
        var lay = curLayout(), info = layoutInfo(lay), fields = fieldsFor(lay);
        renderLayouts(lay);
        var r = pop('layout').querySelector('input[name="imp-layout"][value="' + lay + '"]');
        if (r) r.checked = true;
        var any = false;
        Array.prototype.forEach.call(document.querySelectorAll('#imp-fields .imp-field[data-field]'), function (el) {
            var on = fields.indexOf(el.getAttribute('data-field')) >= 0;
            el.hidden = !on;
            any = any || on;
        });
        show($('imp-words-none'), !any);
        show($('imp-fill-row'), !!els.fill && els.fill.options.length > 1 && fields.indexOf('place') >= 0);
        $('imp-f-title-l').textContent = fields.indexOf('award') >= 0 ? 'Name' : 'Headline';
        show($('imp-band-row'), !!info.band);
        var br = pop('layout').querySelector('input[name="imp-band"][value="' + S.doc.band + '"]');
        if (br) br.checked = true;
        $('imp-flip-badge').disabled = lay === 'none' || lay === 'crest_card';
        show($('imp-sh-place-row'), !!info.band);
        show($('imp-shape-row'), !!info.shape);
        show($('imp-edge-row'), !!info.edge);
        // The pattern shows where a good part of the picture is plain colour.
        show($('imp-pattern-row'), info.art ? lay !== 'plaque' : !!info.poster && !S.photo);
        ['shape', 'edge', 'pattern'].forEach(function (k) {
            var c = pop('layout').querySelector('input[name="imp-' + k + '"][value="' + S.doc[k] + '"]');
            if (c) c.checked = true;
        });
        syncFieldInputs();
    }
    pop('layout').addEventListener('change', function (ev) {
        if (ev.target.name === 'imp-layout') {
            setLayout(ev.target.value);
            syncLayoutControls();
            syncLookControls();   // the Auto scrim follows the layout
            say('Layout: ' + layoutInfo(ev.target.value).label + '.');
        } else if (ev.target.name === 'imp-band') {
            S.doc.band = ev.target.value;
        } else if (/^imp-(shape|edge|pattern)$/.test(ev.target.name)) {
            S.doc[ev.target.name.slice(4)] = ev.target.value;
        } else {
            return;
        }
        updateToolValues();
        draw();
    });
    pop('words').addEventListener('change', function (ev) {
        if (ev.target.id === 'imp-credit-on') {
            S.doc.credit = ev.target.checked;
            draw();
        } else if (ev.target === els.fill) {
            fillFrom(ev.target.value);
        }
    });
    pop('words').addEventListener('input', function (ev) {
        var id = ev.target.id;
        var v = ev.target.value || '';
        if (id === 'imp-f-title') {
            S.doc.title = Core.clampText(v.replace(/\s+/g, ' ').trim(), 120);
            $('imp-v-words').textContent = S.doc.title;
        } else if (/^imp-f-(rank|award|subtitle|date|place|when|eyebrow)$/.test(id)) {
            S.doc.fields[id.slice(6)] = v.replace(/\s+/g, ' ').trim();
        } else {
            return;
        }
        mark('field:' + id);
        redraw();
    });

    // Shield: size, placement (band layouts), backing and its colour, shadow,
    // the group name, and moving it.
    var SH_SIZES = { S: 'Small', M: 'Medium', L: 'Large' };
    var SH_PLACES = { band: 'on the band', 'break': 'rising', corner: 'in the corner' };
    function syncShieldControls() {
        var sh = S.doc.shield, p = pop('shield');
        var pick = function (name, v) { var r = p.querySelector('input[name="' + name + '"][value="' + v + '"]'); if (r) r.checked = true; };
        pick('imp-sh-size', sh.size);
        pick('imp-sh-place', sh.placement);
        pick('imp-sh-back', sh.backing);
        pick('imp-sh-shadow', shadowOn() ? 'soft' : 'off');
        $('imp-sh-color').value = hexOk(sh.color, '#ffffff');
        show($('imp-sh-color-row'), sh.backing !== 'none');
        $('imp-show-name').checked = !!S.doc.showName;
        pick('imp-sh-mark', sh.mark || '');
        var w = wordmark();
        $('imp-wordmark-preview').textContent = w ? ': ' + (w.rank ? w.rank + ' ' : '') + w.name : '';
    }
    // "Which mark", when the brand has more than one: the primary (automatic) or another.
    function renderMarkList() {
        var row = $('imp-sh-mark-row'), list = $('imp-sh-mark-list');
        if (!row || !list) return;
        var opts = SB ? SB.markOptions(B) : [];
        list.innerHTML = opts.map(function (o) {
            return '<label class="imp-check"><input type="radio" name="imp-sh-mark" value="' + esc(o.value) + '"'
                + (o.value === String(S.doc.shield.mark || '') ? ' checked' : '') + '><span>' + esc(o.label) + '</span></label>';
        }).join('');
        row.hidden = !opts.length;
    }
    renderMarkList();
    pop('shield').addEventListener('change', function (ev) {
        var t = ev.target, sh = S.doc.shield;
        if (t.name === 'imp-sh-mark') {
            sh.mark = t.value;
            S.brandTouched.mark = true;
            reloadBadgeIfChanged();
            updateToolValues();
            draw();
            return;
        }
        if (t.name === 'imp-sh-size') sh.size = t.value;
        else if (t.name === 'imp-sh-place') sh.placement = t.value;
        else if (t.name === 'imp-sh-back') sh.backing = t.value;
        else if (t.name === 'imp-sh-shadow') sh.shadow = t.value;
        else if (t.id === 'imp-show-name') S.doc.showName = t.checked;
        else return;
        syncShieldControls();
        updateToolValues();
        draw();
    });
    pop('shield').addEventListener('input', function (ev) {
        if (ev.target.id !== 'imp-sh-color') return;
        S.doc.shield.color = hexOk(ev.target.value, '#ffffff');
        mark('shield:color');
        redraw();
    });
    $('imp-flip-badge').addEventListener('click', flipBadge);

    // Border: none, thin or double rule, or a mat; banner colour, white or black.
    var BORDERS = { none: 'None', keyline: 'Thin line', 'double': 'Double line', mat: 'Wide edge' };
    function syncBorderControls() {
        var b = S.doc.border, p = pop('border');
        var r = p.querySelector('input[name="imp-border"][value="' + b.style + '"]');
        if (r) r.checked = true;
        r = p.querySelector('input[name="imp-border-color"][value="' + b.color + '"]');
        if (r) r.checked = true;
        show($('imp-border-color-row'), b.style !== 'none');
    }
    pop('border').addEventListener('change', function (ev) {
        if (ev.target.name === 'imp-border') S.doc.border.style = ev.target.value;
        else if (ev.target.name === 'imp-border-color') S.doc.border.color = ev.target.value;
        else return;
        syncBorderControls();
        updateToolValues();
        draw();
    });

    function renderCreditControl() {
        var el = els.creditCtl;
        if (!S.photo || !creditText()) {
            el.innerHTML = S.photo ? '<p class="imp-hint">This photo has no photographer credit to show.</p>' : '';
            return;
        }
        if (creditRequired()) {
            el.innerHTML = '<p class="imp-credit-lock" tabindex="0" data-tip="' + esc(CREDIT_TIP) + '">'
                + '<i class="fas fa-lock" aria-hidden="true"></i><span>Credit shown: <strong>' + esc(creditText()) + '</strong></span>'
                + '<span class="rp-sr-only">. ' + esc(CREDIT_TIP) + '.</span></p>';
            return;
        }
        el.innerHTML = '<label class="imp-check"><input type="checkbox" id="imp-credit-on"' + (S.doc.credit ? ' checked' : '')
            + '><span>Show the credit, <strong>' + esc(creditText()) + '</strong></span></label>';
    }

    // Font: grouped, each name set in its own face. The samples load the
    // first time the section opens; the face in use loads when it is picked.
    // The brand's title and body faces come first, as "Your brand"; a brand
    // font the studio doesn't have gets a note.
    var renderFontList = function () {};
    (function () {
        var list = $('imp-font-list');
        function group(id, label, fs) {
            return '<p class="imp-pop-group" id="imp-font-g-' + id + '">' + esc(label) + '</p>'
                + '<div role="group" aria-labelledby="imp-font-g-' + id + '">' + fs.map(function (f) {
                    return '<label class="imp-check imp-font-opt"><input type="radio" name="imp-font" value="' + f.key + '"'
                        + (f.key === S.doc.font ? ' checked' : '') + '><span class="imp-font-sample" data-font="' + f.key + '">'
                        + esc(f.label) + '</span></label>';
                }).join('') + '</div>';
        }
        function build() {
            var mine = SB ? SB.fontGroup(B) : [];
            list.innerHTML = (mine.length ? group('brand', 'Your brand', mine) : '') + FONT_GROUPS.map(function (g) {
                return group(g.key, g.label, FONTS.filter(function (f) { return f.group === g.key; }));
            }).join('');
            // Exactly one checked radio, the first that matches (the brand group when it has the face).
            var r = list.querySelector('input[name="imp-font"][value="' + S.doc.font + '"]');
            if (r) r.checked = true;
            setNote($('imp-font-note'), SB ? SB.fontNote(B) : '');
        }
        function sample(f) {
            return loadFont(f.key).then(function () {
                Array.prototype.forEach.call(list.querySelectorAll('[data-font="' + f.key + '"]'), function (el) {
                    if (fontState[f.key] === 'ready') {
                        el.style.fontFamily = '"' + f.family + '", "Open Sans", sans-serif';
                        el.style.fontWeight = f.weight;
                        if (f.scale > 1) el.style.fontSize = Math.round(16 * Math.min(f.scale, 1.3)) + 'px';
                    } else {
                        el.classList.add('is-unavailable');
                    }
                });
            });
        }
        build();
        renderFontList = function () {
            build();
            if (sampled) FONTS.forEach(sample);
        };
        var sampled = false;
        $('imp-t-font').addEventListener('click', function () {
            if (sampled) return;
            sampled = true;
            FONTS.forEach(sample);
        });
        list.addEventListener('change', function (ev) {
            if (ev.target.name !== 'imp-font') return;
            S.brandTouched.font = true;
            S.doc.font = ev.target.value;
            updateToolValues();
            var f = fontByKey(S.doc.font);
            var first = fontState[f.key] !== 'ready';
            if (first) setBusy(true, 'font');
            sample(f).then(function () {
                if (first) setBusy(false, 'font');
                if (fontState[f.key] === 'failed') say(f.label + " couldn't load, so the title shows in Open Sans.");
                draw();
            });
        });
    })();

    caretUpdates.push(moreCaret($('imp-font-list')));

    // Banner color: solid, tone on tone, fade into the photo or two colours;
    // the tincture swatches, the heraldry's own colours, a custom pick, and a
    // warning (never a block) when the text breaks the rule of tincture.
    function swatchHtml(hex, tip) {
        return '<button type="button" class="imp-sw" data-hex="' + esc(hex) + '" data-tip="' + esc(tip) + '" aria-label="' + esc(tip)
            + '" aria-pressed="false" style="background:' + esc(hex) + '"></button>';
    }
    function renderHeraldry() {
        var el = $('imp-heraldry'), h = $('imp-herald-h');
        var pal = S.badge && S.badge.palette ? Core.heraldrySwatches(S.badge.palette) : [];
        if (!el || !h) return;
        // A heraldry colour that repeats a "Your brand" swatch is left out.
        if (SB && pal.length) {
            var keep = SB.heraldryHexes(B, pal.map(function (sw) { return sw.hex; }));
            pal = pal.filter(function (sw) { return keep.indexOf(sw.hex) >= 0; });
        }
        // Tuned for a banner (hue kept); the badge's raw colour is in the tooltip.
        el.innerHTML = pal.map(function (sw) {
            return swatchHtml(sw.hex, 'From your heraldry (' + sw.raw.toUpperCase() + '), close to ' + Core.nearestTincture(sw.hex).hint);
        }).join('');
        el.hidden = h.hidden = !pal.length;
        syncSwatchPressed();
    }
    function syncSwatchPressed() {
        var c1 = hexOk(S.doc.fill.c1, NAVY).toLowerCase();
        Array.prototype.forEach.call(document.querySelectorAll('#imp-p-color .imp-sw'), function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-hex').toLowerCase() === c1 ? 'true' : 'false');
        });
    }
    // The status regions are rewritten only when their words change, so a
    // screen reader hears a warning once, not on every redraw.
    function setNote(el, text) {
        if (!el || el.getAttribute('data-text') === text) return;
        el.setAttribute('data-text', text);
        el.hidden = !text;
        el.innerHTML = text ? '<i class="fas fa-triangle-exclamation" aria-hidden="true"></i><span>' + esc(text) + '</span>' : '';
    }
    function syncTinctureWarn() {
        var r = Core.tinctureClash(fillStops());
        var on = r.bad.map(function (b) { return b.hex.toUpperCase(); }).join(' and ');
        setNote($('imp-tinct-warn'), !r.clash ? '' : (r.textMetal
            ? 'White text on ' + on + ' is metal on metal: it breaks the rule of tincture and may be hard to read. A darker color fixes it.'
            : 'Dark text on ' + on + ' is color on color: it breaks the rule of tincture and may be hard to read. A lighter or darker shade fixes it.'));
    }
    function syncShieldNote(L) {
        var edge = badgeEdge(L), mark = badgeLoader.state();
        setNote($('imp-shield-note'), mark === 'fallback' ? "Your heraldry couldn't be loaded, so the phoenix is in its place. Reload the page to try again."
            : mark === 'missing' ? "Your heraldry couldn't be loaded. Check your connection and try again."
            : edge
            ? 'Your shield blends into this color, so it has a thin ' + (edge === '#1b1b1b' ? 'black' : 'silver') + ' edge. Choose a backing to change it.'
            : '');
        // The brand's clear space around its mark (a note, never a block).
        setNote($('imp-clear-note'), SB && S.badge ? SB.clearSpaceNote(B, S.doc.shield.mark || '', L) : '');
    }
    function syncColorControls() {
        var f = S.doc.fill, p = pop('color');
        if (f.mode === 'gradient') f.mode = 'custom';
        var r = p.querySelector('input[name="imp-fill"][value="' + f.mode + '"]');
        if (r) r.checked = true;
        r = p.querySelector('input[name="imp-dir"][value="' + f.dir + '"]');
        if (r) r.checked = true;
        $('imp-c1').value = hexOk(f.c1, NAVY);
        $('imp-c2').value = hexOk(f.c2, NAVY);
        var two = f.mode === 'custom';
        show($('imp-c2-row'), two);
        show($('imp-dir-row'), two);
        $('imp-c1-label').textContent = two ? 'From' : 'Color';
        syncSwatchPressed();
        syncTinctureWarn();
    }
    // "Your brand": the first swatch row of Banner color, and the brand
    // colours above the Tint colour input; hidden on the floor. The reset
    // label follows the brand.
    function renderBrandSwatches() {
        var sw = SB ? SB.swatches(B) : [];
        var row = $('imp-brand-sw'), h = $('imp-brand-h');
        if (row && h) {
            row.innerHTML = sw.map(function (c) { return swatchHtml(c.hex, 'Your brand: ' + c.label); }).join('');
            row.hidden = h.hidden = !sw.length;
        }
        var look = $('imp-look-brand-sw');
        if (look) look.innerHTML = sw.map(function (c) { return swatchHtml(c.hex, 'Your brand: ' + c.label); }).join('');
        var reset = $('imp-color-reset');
        if (reset) reset.textContent = brandStart().resetLabel;
        syncSwatchPressed();
        syncLookBrand();
    }
    function colorChanged() {
        reloadBadgeIfChanged();
        updateToolValues();
        // The duotone's dark end is the banner colour.
        if (S.doc.look.kind === 'duotone') lookChanged(); else redraw();
    }
    (function () {
        var c1 = $('imp-c1'), c2 = $('imp-c2');
        $('imp-tinctures').innerHTML = Core.TINCTURES.map(function (t) {
            return swatchHtml(t.hex, t.label + ' (' + t.hint + ')');
        }).join('');
        renderBrandSwatches();
        pop('color').addEventListener('click', function (ev) {
            var b = ev.target.closest('.imp-sw');
            if (!b) return;
            S.brandTouched.fill = true;
            S.doc.fill.c1 = hexOk(b.getAttribute('data-hex'), NAVY);
            syncColorControls();
            colorChanged();
            say('Banner color: ' + b.getAttribute('data-tip') + '.');
        });
        pop('color').addEventListener('change', function (ev) {
            if (ev.target.name === 'imp-fill') S.doc.fill.mode = ev.target.value;
            else if (ev.target.name === 'imp-dir') S.doc.fill.dir = ev.target.value;
            else if (ev.target === c1 || ev.target === c2) { sealSoon(); return; }
            else return;
            S.brandTouched.fill = true;
            syncColorControls();
            colorChanged();
        });
        pop('color').addEventListener('input', function (ev) {
            if (ev.target === c1) S.doc.fill.c1 = hexOk(c1.value, NAVY);
            else if (ev.target === c2) S.doc.fill.c2 = hexOk(c2.value, NAVY);
            else return;
            S.brandTouched.fill = true;
            mark('color:' + ev.target.id);
            syncSwatchPressed();
            colorChanged();
        });
        // "Back to brand color" (or, with no brand or on the floor, "Back to navy").
        $('imp-color-reset').addEventListener('click', function () {
            S.doc.fill = SB ? SB.resetFill(B, S.doc.fill) : { mode: 'solid', c1: NAVY, c2: S.doc.fill.c2, dir: S.doc.fill.dir };
            S.brandTouched.fill = false;
            syncColorControls();
            colorChanged();
        });
        syncColorControls();
    })();

    // Photo: fit, flip, rotate and reset the crop, for the current size.
    function syncPhotoControls() {
        var f = fitFor(S.doc.size), p = pop('photo');
        var r = p.querySelector('input[name="imp-fit"][value="' + f.mode + '"]');
        if (r) r.checked = true;
        $('imp-flip').setAttribute('aria-pressed', f.flip ? 'true' : 'false');
        $('imp-reset-crop').disabled = !S.doc.crops[S.doc.size] || f.mode !== 'fill';
        // Nothing to fit or tone without a photo: the strip is where one is added.
        els.hint.firstElementChild.textContent = 'Tap the headline to type on it.' + (S.photo ? ' Drag the photo to move it; ' + (phone.on() ? '' : 'scroll or ') + 'pinch to zoom.' : '');
        // The phone's Photo tool is also where a photo is chosen.
        toolBtn('look').disabled = !S.open || !S.photo;
        toolBtn('photo').disabled = !S.open || (!S.photo && !phone.on());
    }
    function photoChanged(msg) {
        syncPhotoControls();
        updateToolValues();
        draw();
        if (msg) say(msg);
    }
    (function () {
        pop('photo').addEventListener('change', function (ev) {
            if (ev.target.name !== 'imp-fit') return;
            setFit(S.doc.size, { mode: ev.target.value });
            photoChanged(size().label + ': ' + FITS[ev.target.value] + '.');
        });
        $('imp-flip').addEventListener('click', function () {
            if (!S.photo) return;
            var key = S.doc.size, f = fitFor(key), o = od(key);
            // Keep the same part of the photo in view, mirrored.
            if (S.doc.crops[key]) S.doc.crops[key] = Core.flipCrop(S.doc.crops[key], o.w);
            setFit(key, { flip: !f.flip });
            photoChanged(f.flip ? 'Photo unflipped.' : 'Photo flipped.');
        });
        $('imp-rotate').addEventListener('click', function () {
            if (!S.photo) return;
            var key = S.doc.size, f = fitFor(key);
            delete S.doc.crops[key];
            setFit(key, { rot: (f.rot + 90) % 360 });
            photoChanged('Photo turned to ' + fitFor(key).rot + '\u00b0.');
        });
        $('imp-reset-crop').addEventListener('click', function () {
            delete S.doc.crops[S.doc.size];
            photoChanged('Crop reset for ' + size().label + '.');
        });
        if (els.photoOff) els.photoOff.addEventListener('click', function () {
            if (!S.photo || exporting()) return;
            closeAllPops();
            clearPhoto();
            if (curLayout() === 'none') setLayout('poster_headline');
            invalidateShare();
            syncControls();
            historyBaseline();
            dirty = true;
            syncSave();
            draftSoon();
            putUrl();
            draw();
            canvas.focus({ preventScroll: true });
            say('Photo taken off. Pick one from the strip to add it again.');
        });
    })();

    // Alt text: written from the photo and the words on the post until it is
    // edited (in the section, or under the caption after an export).
    function altAuto(L) {
        if (!S.open || !L) return '';
        if (L.ghost) L = Object.assign({}, L, { title: null, texts: L.texts.filter(function (b) { return b !== L.title; }) });
        var d = S.doc, w = d.showName ? wordmark() : null;
        var full = { title: d.title, subtitle: d.fields.subtitle, place: d.fields.place, award: d.fields.award, awardRank: d.fields.rank, when: d.fields.when, eyebrow: d.fields.eyebrow };
        if (w) { full.rank = w.rank; full.name = w.name; }
        if (!S.photo) return Core.altText({ noPhoto: true, words: Core.imageWords(L, full) });
        return Core.altText({ description: S.photo.Description, photoTitle: S.photo.Title, tags: S.photo.Tags, words: Core.imageWords(L, full) });
    }
    function altValue() { return S.doc.alt || altAuto(S.lastLayout); }
    function syncAlt() {
        var v = altValue();
        [els.alt, els.captionAlt].forEach(function (el) {
            if (el && document.activeElement !== el && el.value !== v) el.value = v;
        });
        if (els.altAuto) els.altAuto.disabled = !S.doc.alt;
        var tv = $('imp-v-alt');
        if (tv) tv.textContent = S.doc.alt ? 'Edited' : 'Auto';
    }
    [els.alt, els.captionAlt].forEach(function (el) {
        if (!el) return;
        el.addEventListener('input', function () {
            var v = el.value.replace(/\s+/g, ' ').trim();
            S.doc.alt = v && v !== altAuto(S.lastLayout) ? el.value : '';
            mark('alt');
            checkpoint();
            var other = el === els.alt ? els.captionAlt : els.alt;
            if (other) other.value = el.value;
            if (els.altAuto) els.altAuto.disabled = !S.doc.alt;
            $('imp-v-alt').textContent = S.doc.alt ? 'Edited' : 'Auto';
        });
    });
    if (els.altAuto) els.altAuto.addEventListener('click', function () {
        S.doc.alt = '';
        checkpoint();
        syncAlt();
        say('Picture description written again from the post.');
    });

    // ---- what the words are filled from: an event, or one of the park's days ----

    /** 'YYYY-MM-DD' -> 'Dec 7' */
    function shortDate(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
        return m ? new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) : '';
    }
    var EVENTS = Array.isArray(C.events) ? C.events : [];
    var DAYS = Words.parkDays(C.park);
    // An event's facts: the page's own for &event=, else Print Studio's read.
    // When that can't answer, the calendar row's date and place do.
    function eventFacts(id) {
        if (C.event && +C.event.id === +id) return Promise.resolve(C.event);
        var row = EVENTS.filter(function (e) { return +e.id === +id; })[0];
        return Api.post('ImpPrintAjax/event', { scope: C.scope, event_id: id }).then(function (d) {
            var e = d.event;
            return { id: e.id, name: e.name, start: e.start, end: e.end, time: e.start_time, place: e.place, fee: e.fee, url: e.qr_url };
        }).catch(function (err) {
            if (!row) throw err;
            return { id: row.id, name: row.name, start: row.date, end: row.date, time: '', place: { name: row.place }, fee: 0, url: '' };
        });
    }
    function applyEvent(f) {
        var d = S.doc;
        d.eventId = +f.id > 0 ? +f.id : 0;
        d.title = Core.clampText(String(f.name || '').replace(/\s+/g, ' ').trim(), 120);
        d.fields.when = Words.whenText(f);
        d.fields.place = Words.placeText(f.place, C.wordmark && C.wordmark.name);
        d.fields.date = /^\d{4}-\d{2}-\d{2}$/.test(String(f.start || '')) ? f.start : '';
        d.facts = { fee: +f.fee > 0 ? +f.fee : 0, url: String(f.url || '') };
    }
    function applyDay(day) {
        S.doc.eventId = 0;
        S.doc.fields.when = day ? day.when : '';
        S.doc.fields.place = day ? day.place : '';
        S.doc.fields.date = '';
        S.doc.facts = { fee: 0, url: '' };
    }
    // "Fill in from" in Words: the calendar's events, then the park's days.
    (function () {
        if (!els.fill) return;
        var evs = EVENTS.slice();
        if (C.event && !evs.some(function (e) { return +e.id === +C.event.id; })) evs.unshift({ id: C.event.id, name: C.event.name, date: C.event.start });
        els.fill.innerHTML = '<option value="">Choose\u2026</option>'
            + (evs.length ? '<optgroup label="Events">' + evs.map(function (e) { return '<option value="e:' + (+e.id) + '">' + esc(e.name + ' \u00b7 ' + shortDate(e.date)) + '</option>'; }).join('') + '</optgroup>' : '')
            + (DAYS.length ? '<optgroup label="Park days">' + DAYS.map(function (d, i) { return '<option value="d:' + i + '">' + esc(d.label) + '</option>'; }).join('') + '</optgroup>' : '');
    })();
    function fillFrom(v) {
        els.fill.value = '';
        var kind = v.slice(0, 2), id = +v.slice(2);
        if (kind === 'd:' && DAYS[id]) {
            applyDay(DAYS[id]);
            filled(DAYS[id].when);
        } else if (kind === 'e:' && id > 0) {
            setBusy(true, 'photo');
            eventFacts(id).then(function (f) { applyEvent(f); filled(f.name); }).catch(function (e) { setError(e.message); }).then(function () { setBusy(false, 'photo'); });
        }
    }
    function filled(what) {
        syncLayoutControls();
        updateToolValues();
        draw();
        say('Filled in from ' + what + '.');
    }

    // ---- start: what is the post for? ----

    var kinds = $('imp-start-kinds'), pick = $('imp-start-pick'), pickList = $('imp-event-list');
    var pickKind = null;
    function renderKinds() {
        $('imp-start-sub').innerHTML = S.photo
            ? '<span class="imp-start-photo"><img src="' + esc(fileUrl(S.photo.PhotoId, 'thumb')) + '" alt=""><span>Using \u201c' + esc(S.photo.Title) + '\u201d. Choose what the post is for.</span></span>'
            : 'Each one starts with the right words and layout. Add a photo now, later, or not at all.';
        $('imp-start-grid').innerHTML = Words.PURPOSES.filter(function (p) { return p.key !== 'photo' || S.photo; }).map(function (p) {
            return '<button type="button" class="imp-start-opt" data-purpose="' + p.key + '"><i class="fas ' + p.icon + '" aria-hidden="true"></i>'
                + '<span><strong>' + esc(p.label) + '</strong><span class="imp-start-hint">' + esc(p.hint) + '</span></span></button>';
        }).join('');
    }
    function showKinds() {
        pickKind = null;
        renderKinds();
        kinds.hidden = false;
        pick.hidden = true;
        renderSaved();
    }
    function showPick(p) {
        pickKind = p;
        var isEvent = p.from === 'event';
        // The Planner's count of items already planned for each event ({eventId: n}).
        var planned = C.planned && typeof C.planned === 'object' ? C.planned : {};
        $('imp-start-pick-h').textContent = isEvent ? 'Which event?' : 'Which day?';
        pickList.innerHTML = (isEvent ? EVENTS : DAYS).map(function (x, i) {
            var n = isEvent ? Math.floor(+planned[x.id] || 0) : 0;
            var count = n > 0 ? '<span class="imp-event-date imp-event-planned">' + n + ' planned post' + (n === 1 ? '' : 's') + '</span>' : '';
            return '<button type="button" class="imp-event-opt" data-i="' + i + '"><span class="imp-event-name">'
                + esc(isEvent ? x.name : x.label) + '</span>' + count + '<span class="imp-event-date">' + esc(isEvent ? shortDate(x.date) : x.place) + '</span></button>';
        }).join('');
        kinds.hidden = true;
        pick.hidden = false;
        $('imp-start-saved').hidden = true;
        $('imp-start-draft').hidden = true;
        $('imp-start-pick-h').focus();
    }
    // The post's words and layout for a purpose; fill: an event's facts or a park day.
    function begin(p, fill) {
        var photo = S.photo;
        S.doc = newDoc();
        S.doc.purpose = p.key;
        S.doc.lastLayout = p.layout;
        S.doc.title = p.title || '';
        S.doc.fields.subtitle = p.subtitle || '';
        if (C.sizeKey && Core.SIZES[C.sizeKey]) S.doc.size = C.sizeKey;
        if (fill && p.from === 'event') applyEvent(fill);
        else if (fill) applyDay(fill);
        S.brandTouched = { fill: false, font: false, mark: false };
        S.design = null;
        savedKey = null;
        dirty = false;
        openCanvas(true);
        if (photo || S.doc.eventId) putUrl();
        say(p.label + ' post started.');
    }
    $('imp-start-grid').addEventListener('click', function (ev) {
        var b = ev.target.closest('.imp-start-opt');
        var p = b && Words.purpose(b.getAttribute('data-purpose'));
        if (!p || isBusy()) return;
        if (p.from === 'event' && EVENTS.length) showPick(p);
        else if (p.from === 'day' && DAYS.length > 1) showPick(p);
        else begin(p, p.from === 'day' ? DAYS[0] : null);
    });
    pickList.addEventListener('click', function (ev) {
        var b = ev.target.closest('.imp-event-opt'), p = pickKind;
        if (!b || !p || isBusy()) return;
        var i = +b.getAttribute('data-i');
        if (p.from !== 'event') { begin(p, DAYS[i]); return; }
        setError('');
        setBusy(true, 'photo');
        eventFacts(EVENTS[i].id).then(function (f) { begin(p, f); }).catch(function (e) { setError(e.message); }).then(function () { setBusy(false, 'photo'); });
    });
    $('imp-start-back').addEventListener('click', function () { showKinds(); $('imp-start-h').focus(); });
    $('imp-start-type').addEventListener('click', function () { if (pickKind && !isBusy()) begin(pickKind, null); });

    // The canvas and its tools, on S.doc. focusWords: open Words ready to type
    // (on a phone only when there is no headline yet, so the post is seen first).
    function openCanvas(focusWords) {
        S.open = true;
        els.studio.classList.remove('is-starting');
        els.empty.hidden = true;
        els.box.hidden = false;
        els.hint.hidden = false;
        els.caption.hidden = false;
        phone.sync(true);
        setToolsEnabled(true);
        syncControls();
        rebuildLooked();
        historyBaseline();
        if (adoptSaved) savedKey = docKey(adoptSaved);
        adoptSaved = '';
        saveState(true);
        syncCaptionHelper();
        sheetHeight();
        fitCanvas();
        draw();
        reloadBadgeIfChanged();
        loadFont(S.doc.font).then(function () { if (S.open) draw(); });
        if (!focusWords) return;
        // "Just a photo" on a phone: the first thing to do is choose it.
        if (phone.on() && !S.photo && !hasTitle(curLayout())) { openPop('photo'); return; }
        var needs = hasTitle(curLayout()) && !S.doc.title;
        if (isSheet() ? needs : hasTitle(curLayout())) {
            openPop('words');
            $('imp-f-title').focus({ preventScroll: true });
        } else {
            canvas.focus({ preventScroll: true });
        }
    }
    function openStart() {
        if (exporting()) { say(HOLD); return; }
        if (S.editing) closeEditor(true);
        flushDraft();
        closeAllPops();
        openStyle(false);
        S.open = false;
        phone.sync(false);
        clearPhoto();
        S.doc = newDoc();
        // The next post is a new plan item, not another image on the last one.
        if (C.planNew && els.planAdd) { C.plan = null; els.planAdd.hidden = false; els.planDone.hidden = true; }
        S.design = null;
        dirty = false;
        invalidateShare();
        showOk('');
        els.studio.classList.add('is-starting');
        els.empty.hidden = false;
        [els.box, els.hint, els.caption, els.sizes].forEach(function (el) { el.hidden = true; });
        setToolsEnabled(false);
        putUrl();
        dropPhotoContext(0);
        showKinds();
        loadSaved();
        $('imp-start-h').focus();
    }
    if (els.newPost) els.newPost.addEventListener('click', openStart);

    // ---- keeping work: this browser's draft, and saved posts ----

    // A doc from storage or the server over today's defaults: only the keys a
    // post has, of the kind it has them in, and only sizes, layouts and faces
    // the studio knows.
    function adopt(raw) {
        var d = newDoc();
        raw = raw && typeof raw === 'object' ? raw : {};
        Object.keys(d).forEach(function (k) {
            var v = raw[k];
            if (v === undefined || v === null || typeof v !== typeof d[k] || Array.isArray(v)) return;
            if (typeof v !== 'object') { d[k] = v; return; }
            if (k === 'crops' || k === 'fits' || k === 'layouts' || k === 'sides') { d[k] = v; return; }
            Object.keys(d[k]).forEach(function (f) { if (typeof v[f] === typeof d[k][f]) d[k][f] = v[f]; });
        });
        var known = function (key) { return Core.LAYOUTS.some(function (l) { return l.key === key; }); };
        if (!Core.SIZES[d.size]) d.size = 'ig_portrait';
        if (!known(d.lastLayout)) d.lastLayout = 'poster_headline';
        if (!Core.WORDS[d.words]) d.words = /^poster_/.test(d.lastLayout) ? d.lastLayout.slice(7) : '';   // saved before posts kept it
        [['shape', Core.SHAPES], ['edge', Core.EDGES], ['pattern', Core.PATTERNS]].forEach(function (p) {
            if (!p[1].some(function (x) { return x.key === d[p[0]]; })) d[p[0]] = p[1][0].key;
        });
        ['crops', 'fits', 'layouts'].forEach(function (k) {
            Object.keys(d[k]).forEach(function (s) {
                var v = d[k][s];
                var good = !!Core.SIZES[s] && (k === 'layouts' ? known(v) : k === 'fits' ? !!v && !!FITS[v.mode]
                    : !!v && ['x', 'y', 'w', 'h'].every(function (f) { return typeof v[f] === 'number' && isFinite(v[f]); }) && v.w > 0 && v.h > 0);
                if (!good) delete d[k][s];
            });
        });
        if (!FONTS.some(function (f) { return f.key === d.font; })) d.font = brandStart().fontKey;
        if (!FILL_MODES[d.fill.mode]) d.fill.mode = 'solid';
        d.fill.c1 = hexOk(d.fill.c1, NAVY);
        d.fill.c2 = hexOk(d.fill.c2, '#3a6db5');
        d.look.tint = hexOk(d.look.tint, '#3a6db5');
        if (!LOOKS[d.look.kind]) d.look.kind = 'none';
        if (!Words.purpose(d.purpose)) d.purpose = 'news';
        return d;
    }

    var DRAFT_KEY = 'imp-post-draft:' + (+C.uid || 0) + ':' + C.scope;
    var DRAFT_DAYS = 14;
    var draftTimer = 0;
    function draftSoon() {
        clearTimeout(draftTimer);
        draftTimer = setTimeout(writeDraft, 500);
    }
    function flushDraft() {
        if (!draftTimer) return;
        clearTimeout(draftTimer);
        writeDraft();
    }
    function writeDraft() {
        draftTimer = 0;
        if (!S.open) return;
        try {
            window.localStorage.setItem(DRAFT_KEY, JSON.stringify({
                t: Date.now(), q: window.location.search, doc: S.doc, photoId: idOf(S.photo), design: S.design, unsaved: isUnsaved(), saved: savedKey
            }));
        } catch (e) { /* storage full or off: Save still works */ }
    }
    function readDraft() {
        try {
            var d = JSON.parse(window.localStorage.getItem(DRAFT_KEY) || 'null');
            return d && d.doc && Date.now() - d.t < DRAFT_DAYS * 864e5 ? d : null;
        } catch (e) { return null; }
    }
    function dropDraft() { try { window.localStorage.removeItem(DRAFT_KEY); } catch (e) { /* nothing to drop */ } }
    window.addEventListener('pagehide', flushDraft);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') flushDraft(); });

    function openDraft(d) {
        S.doc = adopt(d.doc);
        S.design = d.design && +d.design.id > 0 ? { id: +d.design.id, rev: +d.design.rev || 0, name: String(d.design.name || '') } : null;
        S.brandTouched = { fill: true, font: true, mark: true };
        savedKey = S.design && typeof d.saved === 'string' ? d.saved : null;
        adoptSaved = S.design && d.unsaved === false ? S.doc.size : '';
        return photoFor(+d.photoId || 0).then(function (p) { return openWith(p); }).then(function () { putUrl(); });
    }
    function photoFor(id) {
        if (!id) return Promise.resolve(null);
        if (C.photo && +C.photo.PhotoId === id) return Promise.resolve(C.photo);
        return Api.post('photo', { scope: C.scope, photo_id: id }).then(function (d) {
            if (!d.photo || d.photo.Status !== 'active') throw new Error(GONE);
            return d.photo;
        }).catch(function () { setError(LOST_PHOTO); return null; });
    }
    var LOST_PHOTO = 'The photo in this post is no longer available. Pick another, or keep just the words.';
    // Opens the canvas on S.doc, whose crops belong to this photo (or null).
    function openWith(p) {
        setBusy(true, 'photo');
        return (p ? setPhoto(p, 0, true).catch(function () { setError(LOST_PHOTO); }) : Promise.resolve()).then(function () {
            setBusy(false, 'photo');
            if (!S.photo) { S.doc.crops = {}; S.doc.fits = {}; if (curLayout() === 'none') S.doc.lastLayout = 'poster_headline'; }
            openCanvas(false);
        });
    }

    function syncSave() {
        var b = els.savePost;
        if (!b) return;
        b.disabled = !S.open || isBusy('save');
        saveState();
    }
    var saveCheck = window.ImpSave.track(els.savePost, $('imp-save-state'), function () {
        return !S.open ? '' : !S.design ? 'new' : isUnsaved() ? 'dirty' : 'saved';
    });
    function saveState(now) { if (!isBusy('save')) saveCheck(now); }   // while saving, the button says so
    function savePost() {
        if (!S.open || isBusy('save')) return;
        if (S.editing) closeEditor(true);
        checkpoint();
        if (!isUnsaved()) { window.ImpSave.done(els.savePost, 'Post saved'); return; }   // nothing new to send
        var p = Words.purpose(S.doc.purpose);
        var at = docKey();
        var post = JSON.parse(JSON.stringify(S.doc));
        var doc = { v: 1, job: S.doc.purpose, product: S.doc.size, layout: curLayout(), photos: S.photo ? [{ id: idOf(S.photo), slot: 'hero' }] : [], post: post };
        if (S.doc.eventId) doc.fill = { kind: 'event', eventId: S.doc.eventId };
        var name = Core.clampText(S.doc.title || (S.photo && S.photo.Title) || p.label, 100);
        setError('');
        var ok = false;
        setBusy(true, 'save');
        window.ImpSave.saving(els.savePost, true);
        Api.post('postsave', { scope: C.scope, design_id: S.design ? S.design.id : 0, rev: S.design ? S.design.rev : 0, name: name, doc: doc }).then(function (d) {
            S.design = { id: +d.design_id, rev: +d.rev, name: name };
            savedKey = at;   // anything typed since then is unsaved
            if (S.photo && (d.dropped || []).map(Number).indexOf(idOf(S.photo)) >= 0) {
                // The photo was taken down or stopped being shared: the post was stored without it.
                var asSent = !isUnsaved();
                clearPhoto();
                if (curLayout() === 'none') S.doc.lastLayout = 'poster_headline';
                if (asSent) savedKey = docKey();
                syncControls();
                draw();
                setError(LOST_PHOTO);
            }
            if (!isUnsaved()) dirty = false;
            savedAsked = false;   // the start screen asks for the list again
            putUrl();
            draftSoon();
            ok = true;
            say('Saved. It is under \u201cYour saved posts\u201d when you start a new one.');
        }).catch(function (e) {
            if (e.data && e.data.conflict) {
                // Someone else's save stays theirs; the next Save makes this one its own post.
                S.design = null;
                setError('Someone else saved this post while you had it open. Choose Save again to keep yours as a separate post.');
            } else {
                setError(e.message);
            }
        }).then(function () {
            setBusy(false, 'save');
            if (ok) window.ImpSave.done(els.savePost, false); else window.ImpSave.saving(els.savePost, false);
            syncSave();
            saveState(true);
        });
    }
    if (els.savePost) els.savePost.addEventListener('click', savePost);

    var savedPosts = null, savedAsked = false;
    // Is white readable on this color?
    function lightInk(hex) {
        var n = parseInt(hexOk(hex, NAVY).slice(1), 16);
        return 0.299 * (n >> 16) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255) < 150;
    }
    var savedQ = $('imp-saved-q'), savedAll = false;
    // One saved post as a card: its photo (or its headline on its color), what it is, and what can be done with it.
    function savedCard(d) {
        var p = Words.purpose(d.job), z = Core.SIZES[d.size], who = esc(d.name), no = '<span class="imp-saved-words">' + who + '</span>';
        return '<div class="imp-saved" role="listitem" data-id="' + (+d.id) + '"><a class="imp-saved-open" href="' + esc(C.studioUrl + '&design=' + (+d.id)) + '">'
            + '<span class="imp-saved-pic" aria-hidden="true" style="background-color:' + hexOk(d.color, NAVY) + (lightInk(d.color) ? '' : ';color:#1a202c') + '">'
            + (+d.photo ? '<img src="' + esc(C.uir + 'Imp/file/' + (+d.photo) + '.thumb') + '" alt="" loading="lazy" decoding="async">' : '') + no + '</span>'
            + '<strong>' + who + '</strong><span class="imp-start-hint">' + esc([p && p.label, z && z.label].filter(Boolean).join(' \u00b7 ')) + '</span><span class="imp-start-hint">' + esc(shortDate(d.updated_at)) + '</span></a>'
            + '<span class="imp-saved-acts"><button type="button" class="imp-btn imp-btn-secondary imp-btn-icon" data-copy="1" aria-label="Duplicate ' + who + '" data-tip="Duplicate"><i class="fas fa-clone" aria-hidden="true"></i></button>'
            + (d.can_delete ? '<button type="button" class="imp-btn imp-btn-secondary imp-btn-icon" data-del="1" aria-label="Delete ' + who + '" data-tip="Delete"><i class="fas fa-trash" aria-hidden="true"></i></button>' : '') + '</span></div>';
    }
    function renderSaved() {
        var draft = readDraft(), box = $('imp-start-saved'), all = savedPosts || [];
        var going = $('imp-start-draft');
        var on = !!draft && draft.unsaved !== false;
        if (on) {
            var dt = Words.purpose(draft.doc.purpose);
            going.innerHTML = '<div class="imp-saved is-draft"><button type="button" class="imp-saved-open" data-draft="1"><strong>Continue your last post</strong><span class="imp-start-hint">'
                + esc((draft.doc.title || (dt ? dt.label : 'Untitled')) + ' \u00b7 not saved') + '</span></button>'
                + '<button type="button" class="imp-btn imp-btn-secondary imp-btn-icon" data-forget="1" aria-label="Discard your last post" data-tip="Discard"><i class="fas fa-xmark" aria-hidden="true"></i></button></div>';
        } else going.innerHTML = '';
        going.hidden = !on || kinds.hidden;
        var q = savedQ.value.trim().toLowerCase();
        var rows = q ? all.filter(function (d) {
            var p = Words.purpose(d.job), z = Core.SIZES[d.size];
            return [d.name, p && p.label, z && z.label].join(' ').toLowerCase().indexOf(q) >= 0;
        }) : all;
        savedQ.parentNode.hidden = all.length < 7;
        // The newest few; the rest are one press, or a search, away.
        var few = !q && !savedAll && rows.length > 8;
        $('imp-saved-list').innerHTML = (few ? rows.slice(0, 8) : rows).map(savedCard).join('');
        $('imp-saved-more').hidden = !few;
        $('imp-saved-more').lastElementChild.textContent = 'Show all ' + rows.length;
        $('imp-saved-none').hidden = !q || rows.length > 0;
        box.hidden = !all.length || kinds.hidden;
    }
    savedQ.addEventListener('input', renderSaved);
    $('imp-saved-more').addEventListener('click', function () {
        savedAll = true;
        renderSaved();
        var next = $('imp-saved-list').children[8];
        if (next) next.querySelector('a').focus();
    });
    function loadSaved() {
        if (savedAsked) return;
        savedAsked = true;
        Api.post('posts', { scope: C.scope }).then(function (d) {
            savedPosts = d.posts || [];
            renderSaved();
        }, function () { savedAsked = false; });
    }
    $('imp-stage-empty').addEventListener('click', function (ev) {
        var b = ev.target.closest('.imp-saved button');
        if (!b || isBusy()) return;
        var row = b.closest('.imp-saved'), id = +row.getAttribute('data-id');
        if (b.hasAttribute('data-draft')) {
            var d = readDraft();
            if (d) openDraft(d);
        } else if (b.hasAttribute('data-forget')) {
            dropDraft();
            renderSaved();
            $('imp-start-h').focus();
        } else if (b.hasAttribute('data-copy')) {
            b.disabled = true;
            Api.post('postcopy', { scope: C.scope, design_id: id }).then(function (d) {
                window.location.href = C.studioUrl + '&design=' + (+d.design_id);
            }, function (e) { b.disabled = false; setError(e.message); });
        } else if (b.hasAttribute('data-del')) {
            // The first tap asks, the second deletes.
            if (!b.classList.contains('is-sure')) {
                b.classList.add('is-sure');
                b.innerHTML = 'Delete?';
                b.setAttribute('aria-label', 'Delete it? Choose again to delete');
                b.addEventListener('blur', renderSaved, { once: true });
                return;
            }
            Api.post('postdelete', { design_id: id }).then(function () {
                savedPosts = savedPosts.filter(function (d) { return +d.id !== id; });
                renderSaved();
                $('imp-start-h').focus();
                say('Deleted.');
            }, function (e) { setError(e.message); });
        }
    });

    // Switches the canvas to another size (the size list and the preview strip).
    function switchSize(key) {
        if (!Core.SIZES[key]) return;
        if (S.editing) closeEditor(true);
        if (key !== S.doc.size) invalidateShare();   // a rendered share file is for one size
        if (key !== S.doc.size) draftSoon();
        S.doc.size = key;
        revealCurrent = true;   // renderSizes scrolls the rail to the new current thumbnail
        var r = $('imp-size-list').querySelector('input[name="imp-size"][value="' + key + '"]');
        if (r) r.checked = true;
        syncLayoutControls();
        syncPhotoControls();
        syncLookControls();
        updateToolValues();
        fitCanvas();
        draw();
    }

    // ---- preview strip: every size of the current group ----

    // Each thumbnail is redrawn only when something it shows changed (its
    // signature: the doc without the other sizes' crops, fits and layouts,
    // plus the looked source, the badge and the font's state), one per
    // animation frame, so a drag on one size redraws one thumbnail.
    var sizesTimer = 0, sizesQueue = [], sizesRaf = 0, sizesSig = {}, lookedVer = 0;
    var lastRail = null, revealCurrent = false;
    // The sizes row is a column (a rail beside the canvas) from 1280px.
    function sizesInRail() {
        return !!els.sizesRow && getComputedStyle(els.sizesRow).flexDirection === 'column';
    }
    // Scrolls the row (never the page) so the current size's thumbnail is in view.
    function revealThumb(key) {
        var row = els.sizesRow, b = row && row.querySelector('[data-size="' + key + '"]');
        if (!b) return;
        var rb = row.getBoundingClientRect(), bb = b.getBoundingClientRect();
        if (bb.top < rb.top) row.scrollTop -= rb.top - bb.top;
        else if (bb.bottom > rb.bottom) row.scrollTop += bb.bottom - rb.bottom;
        if (bb.left < rb.left) row.scrollLeft -= rb.left - bb.left;
        else if (bb.right > rb.right) row.scrollLeft += bb.right - rb.right;
    }
    function scheduleSizes() {
        clearTimeout(sizesTimer);
        sizesTimer = setTimeout(renderSizes, gesture ? 260 : 80);
    }
    var ISSUE_WORDS = { title: 'the headline', when: 'the date', eyebrow: 'the top line', subtitle: 'the subtitle', place: 'the place', rank: 'the rank line', award: 'the award' };
    function issueText(list) {
        return list.map(function (i) {
            return ISSUE_WORDS[i.role] + (i.kind === 'dropped' ? " doesn't fit and is left out" : ' is shortened to fit');
        }).join('; ');
    }
    function sizeSig(key) {
        var d = {};
        Object.keys(S.doc).forEach(function (k) {
            if (k === 'size' || k === 'alt' || k === 'caption' || k === 'crops' || k === 'fits' || k === 'layouts') return;
            d[k] = S.doc[k];
        });
        d.crop = S.doc.crops[key] || null;
        d.fit = S.doc.fits[key] || null;
        d.layout = layoutFor(key);
        // The credit is part of every size; a correction picked up at export repaints the strip.
        d.v = [S.photo ? S.photo.PhotoId : 0, lookedVer, S.badge ? S.badgeUrl : '', fontState[S.doc.font] || '', S.photo ? S.photo.Credit : '', creditRequired()];
        return JSON.stringify(d);
    }
    // The words the image should carry (ImpCore.layoutIssues).
    function imageWant() {
        var f = S.doc.fields;
        return { title: S.doc.title, subtitle: f.subtitle, place: f.place, rank: f.rank, award: f.award, when: f.when, eyebrow: f.eyebrow };
    }
    function renderSizes() {
        if (!S.open || (S.photo && !S.display) || !els.sizesRow) return;
        var g = groupOf(S.doc.size);
        var keys = SIZE_KEYS.filter(function (k) { return groupOf(k) === g; });
        var row = els.sizesRow;
        if (row.getAttribute('data-group') !== g) {
            row.setAttribute('data-group', g);
            sizesSig = {};
            row.innerHTML = keys.map(function (k) {
                var z = Core.SIZES[k];
                return '<button type="button" class="imp-size-tb' + (z.circle ? ' is-circle' : '') + '" data-size="' + k + '">'
                    + '<span class="imp-size-tb-frame"><canvas aria-hidden="true"></canvas>'
                    + '<span class="imp-size-tb-flag" hidden><i class="fas fa-triangle-exclamation" aria-hidden="true"></i></span></span>'
                    + '<span class="imp-size-tb-label">' + esc(z.label) + '</span></button>';
            }).join('');
        }
        els.sizes.hidden = false;
        // The current size first; then the rest, each only if it changed.
        sizesQueue = [S.doc.size].concat(keys.filter(function (k) { return k !== S.doc.size; }));
        keys.forEach(function (k) { markCurrent(row.querySelector('[data-size="' + k + '"]'), k); });
        if (revealCurrent) { revealCurrent = false; revealThumb(S.doc.size); }
        if (!sizesRaf) sizesRaf = window.requestAnimationFrame(sizesStep);
    }
    function markCurrent(b, key) {
        if (!b) return;
        if (key === S.doc.size) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current');
        var z = Core.SIZES[key], tip = b.getAttribute('data-issue') || '';
        b.setAttribute('aria-label', z.label + (tip ? ': ' + tip : ''));
    }
    function sizesStep() {
        sizesRaf = 0;
        while (sizesQueue.length) {
            var key = sizesQueue.shift();
            var b = els.sizesRow.querySelector('[data-size="' + key + '"]');
            if (!b || !S.open) continue;
            var sig = sizeSig(key);
            if (sizesSig[key] === sig) continue;
            sizesSig[key] = sig;
            renderThumb(b, key);
            break;   // one thumbnail per frame
        }
        if (sizesQueue.length) sizesRaf = window.requestAnimationFrame(sizesStep);
    }
    function renderThumb(b, key) {
        var r = S.photo ? S.display.naturalWidth / S.photo.Width : 1;
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        var want = imageWant();
        var z = Core.SIZES[key];
        // In the 132px rail (a column) thumbnails are smaller: 56px tall, 104px wide at most,
        // and never wider than the rail's inside; in the strip below 1280px, 68 and 160.
        var rail = sizesInRail();
        lastRail = rail;
        var hCss = rail ? 56 : phone.on() ? 44 : 68, wMax = rail ? 104 : phone.on() ? 72 : 160;
        if (rail && els.sizesRow.clientWidth) wMax = Math.max(40, Math.min(wMax, els.sizesRow.clientWidth - 18));
        var wCss = hCss * z.w / z.h;
        if (wCss > wMax) { wCss = wMax; hCss = wCss * z.h / z.w; }
        var cv = b.querySelector('canvas');
        cv.style.width = Math.round(wCss) + 'px';
        cv.style.height = Math.round(hCss) + 'px';
        cv.width = Math.round(wCss * dpr);
        cv.height = Math.round(hCss * dpr);
        var x = cv.getContext('2d');
        var k = cv.width / z.w;
        x.setTransform(k, 0, 0, k, 0, 0);
        var L = paint(x, key, k, S.looked || S.display, r, 'thumb');
        var iss = Core.layoutIssues(L, want);
        b.querySelector('.imp-size-tb-flag').hidden = !iss.length;
        b.classList.toggle('has-issue', !!iss.length);
        var text = iss.length ? issueText(iss) : '';
        if (text) {
            b.setAttribute('data-tip', text.charAt(0).toUpperCase() + text.slice(1) + '.');
            b.setAttribute('data-issue', text);
        } else {
            b.removeAttribute('data-tip');
            b.removeAttribute('data-issue');
        }
        markCurrent(b, key);
    }
    if (els.sizesRow) els.sizesRow.addEventListener('click', function (ev) {
        var b = ev.target.closest('.imp-size-tb');
        if (!b) return;
        var key = b.getAttribute('data-size');
        if (key !== S.doc.size) switchSize(key);
        say(Core.SIZES[key].label + '.');
    });

    $('imp-sizes-all').addEventListener('click', function () { openPop('size'); });

    // ---- filmstrip ----

    var stripSeq = 0;
    var stripTimer = 0;

    function stripSearch() {
        var mine = ++stripSeq;
        Api.post('search', { scope: C.scope, q: els.q.value.trim(), page: 1, per: 60 }).then(function (d) {
            if (mine !== stripSeq) return;
            var photos = d.photos || [];
            els.strip.innerHTML = photos.map(function (p) {
                var on = S.photo && +S.photo.PhotoId === +p.id;
                return '<div role="listitem"><button type="button" class="imp-strip-item" data-id="' + (+p.id) + '" aria-pressed="'
                    + (on ? 'true' : 'false') + '"><img src="' + esc(p.thumb) + '" alt="" loading="lazy" decoding="async">'
                    + '<span class="rp-sr-only">' + esc(p.title) + (p.credit ? ', Photo: ' + esc(p.credit) : '') + '</span></button></div>';
            }).join('');
            var note = '';
            if (!photos.length) {
                note = els.q.value.trim() ? 'No photos match.' : 'No photos in this library yet.';
            } else if (d.total > photos.length) {
                note = 'Showing ' + photos.length + ' of ' + d.total + '. Search to find others.';
            }
            els.stripNote.innerHTML = esc(note) + (!photos.length && !els.q.value.trim()
                ? ' <a href="' + esc(C.uploadUrl) + '">Upload a photo</a>' : '');
            els.stripNote.hidden = !note;
        }, function (e) {
            if (mine !== stripSeq) return;
            els.stripNote.textContent = e.message;
            els.stripNote.hidden = false;
        });
    }
    els.q.addEventListener('input', function () {
        clearTimeout(stripTimer);
        stripTimer = setTimeout(stripSearch, 300);
    });
    els.q.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); clearTimeout(stripTimer); stripSearch(); }
    });
    els.strip.addEventListener('click', function (ev) {
        var b = ev.target.closest('.imp-strip-item');
        if (!b) return;
        var id = +b.getAttribute('data-id');
        if (S.photo && +S.photo.PhotoId === id) return;
        pickPhoto(id);
    });
    var HOLD = 'Wait for the image to finish, then pick another photo.';

    function markStrip() {
        var items = els.strip.querySelectorAll('.imp-strip-item');
        for (var i = 0; i < items.length; i++) {
            items[i].setAttribute('aria-pressed', S.photo && +items[i].getAttribute('data-id') === +S.photo.PhotoId ? 'true' : 'false');
        }
    }

    // The last photo asked for wins: a slower answer for an earlier tap is
    // dropped (pickSeq), so quick taps never end on the wrong photo.
    var pickSeq = 0;
    function pickPhoto(id) {
        // An export is bound to the photo it started on: no switching under it.
        if (exporting()) { say(HOLD); return; }
        var mine = ++pickSeq;
        setError('');
        setBusy(true, 'photo');
        Api.post('photo', { scope: C.scope, photo_id: id }).then(function (d) {
            if (mine !== pickSeq) return;
            var p = d.photo;
            if (!p || p.Status !== 'active') throw new Error(GONE);
            return setPhoto(p, mine).then(function (done) {
                if (!done) return;
                putUrl();
                dropPhotoContext(p.PhotoId);
            });
        }).catch(function (e) {
            if (mine === pickSeq) setError(e.message || GONE);
        }).then(function () { setBusy(false, 'photo'); });
    }

    // The studio's own URL for a photo, keeping the handoff parameters the
    // page was opened with (&plan= ties it to a plan item, &size= its size,
    // &replace= the plan image it replaces), so a reload does not turn a
    // Replace into an add. With a live handoff &replace= is the handoff's own
    // (checked by the server) and goes once the replace has been attached.
    function studioUrlFor(photoId) {
        var q = new URLSearchParams(window.location.search);
        var keep = '';
        ['plan', 'size', 'replace'].forEach(function (k) {
            var v = q.get(k);
            if (k === 'replace' && Link && Link.ctx) {
                v = !replaceAttached && Number(Link.ctx.ReplaceAssetId) > 0 ? String(Number(Link.ctx.ReplaceAssetId)) : '';
            }
            if (v) keep += '&' + k + '=' + encodeURIComponent(v);
        });
        return C.studioUrl + (photoId ? '&photo=' + photoId : '') + (S.doc.eventId ? '&event=' + S.doc.eventId : '') + (S.design ? '&design=' + S.design.id : '') + keep;
    }
    function putUrl() {
        if (window.history && history.replaceState) history.replaceState(null, '', studioUrlFor(idOf(S.photo)));
    }
    // A photo context ("Making a post with …") no longer applies once the
    // studio is on another photo; a plan context stays.
    function dropPhotoContext(photoId) {
        if (!C.context || C.context.kind !== 'photo' || +C.context.photoId === +photoId || +C.context.id === +photoId) return;
        C.context = null;
        if (Shell && typeof Shell.clearContext === 'function') Shell.clearContext();
    }

    // Resolves true once the photo is in the studio; false when a later pick
    // (token) or a running export means it must not replace the current one.
    function dropMaster() {
        if (S.master && S.master.close) { try { S.master.close(); } catch (e) { /* already closed */ } }
        S.master = null;
        S.masterFor = 0;
    }
    function clearPhoto() {
        S.photo = null;
        S.display = null;
        S.looked = null;
        dropMaster();
        S.doc.crops = {};
        S.doc.fits = {};
        markStrip();
    }
    // keep: the doc's crops and alt text are this photo's (a saved post or a draft).
    function setPhoto(p, token, keep) {
        var photo = {
            PhotoId: +p.PhotoId,
            Title: String(p.Title || ''),
            Description: String(p.Description || ''),
            Tags: Array.isArray(p.Tags) ? p.Tags.map(function (t) { return String(t && t.name != null ? t.name : t); }) : [],
            Credit: String(p.Credit || ''),
            CreditRequired: !!p.CreditRequired,
            FocalX: +p.FocalX,
            FocalY: +p.FocalY,
            Width: +p.Width,
            Height: +p.Height,
            Status: String(p.Status || 'active')
        };
        return ImpFile.loadImage(fileUrl(photo.PhotoId, 'display')).then(function (img) {
            if ((token && token !== pickSeq) || exporting()) return false;
            if (!(photo.Width > 0 && photo.Height > 0)) {
                photo.Width = img.naturalWidth;
                photo.Height = img.naturalHeight;
            }
            S.photo = photo;
            S.display = img;
            dropMaster();
            showOk('');
            if (!keep) {
                S.doc.crops = {};
                S.doc.fits = {};
                S.doc.alt = '';
                S.doc.credit = true;
            }
            invalidateShare();
            markStrip();
            if (!S.open) { renderKinds(); return true; }   // still choosing what the post is for
            rebuildLooked();
            renderCreditControl();
            syncPhotoControls();
            // A new photo starts a new history (crops belong to a photo).
            historyBaseline();
            dirty = true;
            draftSoon();
            setToolsEnabled(true);
            updateToolValues();
            fitCanvas();
            draw();
            return true;
        }, function () {
            if (token && token !== pickSeq) return false;
            throw new Error(GONE);
        });
    }

    // ---- export ----

    function slug(t) {
        var s = String(t || '');
        if (s.normalize) s = s.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
        s = s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60).replace(/-+$/, '');
        return s || 'amtgard-post';
    }

    // Busy is counted per reason, so a font or photo load finishing never
    // clears an export's busy (or the other way round). Exports wait for all
    // of them; the spinner over the canvas shows for photo and font loads.
    function isBusy(why) { return why ? (S.busy[why] || 0) > 0 : Object.keys(S.busy).some(function (k) { return S.busy[k] > 0; }); }
    function exporting() { return isBusy('export'); }
    function setBusy(on, why) {
        S.busy[why] = Math.max(0, (S.busy[why] || 0) + (on ? 1 : -1));
        els.busy.hidden = !(isBusy('photo') || isBusy('font'));
        var ex = exporting();
        if (els.makeFlyer) els.makeFlyer.disabled = isBusy() || !S.open;   // no spinner: it doesn't export
        if (els.planAdd) els.planAdd.disabled = isBusy() || !S.open;
        [els.planAttach, els.planAttachAll].forEach(function (b) {
            if (!b) return;
            b.disabled = isBusy() || !S.open;
            var icon = b.querySelector('i');
            if (icon) icon.className = ex ? 'fas fa-spinner' : 'fas fa-paperclip';
        });
        [els.dl, els.dlAll, els.share].forEach(function (b) {
            if (!b) return;
            b.disabled = isBusy() || !S.open;
            var icon = b.querySelector('i');
            if (icon) icon.className = ex ? 'fas fa-spinner' : 'fas ' + ({ 'imp-dl': 'fa-download', 'imp-dl-all': 'fa-file-zipper', 'imp-share': 'fa-share-nodes' })[b.id];
        });
        // While an export runs the photo can't change under it: the strip is held.
        if (els.strip) {
            els.strip.setAttribute('aria-busy', ex ? 'true' : 'false');
            els.strip.classList.toggle('is-held', ex);
        }
    }

    // ---- one export = one photo ----
    //
    // run() takes a job: the photo and a copy of S.doc as they are at the
    // click (and the font they need). ready() checks the photo is still
    // ours to post and loads its master into the job; every size of the
    // export (one, a zip, or a share) is rendered from that job, never from
    // live state, so a photo switch, a font load or an edit made while it
    // runs can't mix one photo's pixels with another's credit or settings.
    function makeJob() {
        return {
            photo: S.photo,                          // replaced (never mutated) by setPhoto
            doc: JSON.parse(JSON.stringify(S.doc)),
            render: renderJSON,                      // what was drawn: a later edit makes a share file stale
            master: null,
            badge: null                              // set by badgeReady
        };
    }
    function idOf(photo) { return photo ? +photo.PhotoId : 0; }
    function sameJob(job) { return S.open && idOf(S.photo) === idOf(job.photo); }
    function jobCredit(job) { return job.photo ? String(job.photo.Credit || '').trim() : ''; }
    // The job's face, and Open Sans (the rank line), before anything is drawn.
    function jobFonts(job) {
        return Promise.all([loadFont(job.doc.font), loadFont('open-sans')]).then(function () { return job; });
    }

    // Is the photo still ours to post, and is the master loaded? Every export
    // asks the server first, so a photo taken down in another tab stops here.
    function decodeMaster(blob, photo) {
        if (!/^image\//i.test(blob.type || 'image/')) return Promise.reject(userError(GONE));   // an HTML error page is not a photo
        return ImpFile.decodeBounded(blob, photo.Width, photo.Height).catch(function () {
            // Out of memory, or a body that won't decode: not "removed".
            throw userError(TOO_LARGE);
        });
    }
    // The post must carry the mark it asks for: wait for it, trying again if it failed.
    function badgeReady(job) {
        reloadBadgeIfChanged(true);
        return badgeLoader.settled().then(function () {
            if (!S.badge) throw userError("Your heraldry couldn't be loaded. Check your connection and try again.");
            job.badge = S.badge;
            return job;
        });
    }
    function ready(job) {
        if (!job.photo) return jobFonts(job);   // a words-only post: nothing to check or fetch
        var id = job.photo.PhotoId;
        return Api.post('photo', { scope: C.scope, photo_id: id }).then(function (d) {
            if (!d.photo || d.photo.Status !== 'active') throw userError(GONE);
            // A manager may have corrected the credit since this studio opened:
            // the export always carries the credit the server holds now.
            job.photo = Object.assign({}, job.photo, { Credit: d.photo.Credit, CreditRequired: !!d.photo.CreditRequired });
            if (S.photo && S.photo.PhotoId === id
                && (S.photo.Credit !== d.photo.Credit || S.photo.CreditRequired !== !!d.photo.CreditRequired)) {
                S.photo.Credit = d.photo.Credit;
                S.photo.CreditRequired = !!d.photo.CreditRequired;
                // Show the corrected credit: the control (lock or checkbox) and the preview.
                renderCreditControl();
                redraw();
                scheduleSizes();
            }
            if (S.master && S.masterFor === id) return S.master;
            return fetch(fileUrl(id, 'master'), { credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
                if (!r.ok) throw userError(GONE);
                return r.blob();
            }, function () {
                throw userError(RETRY);   // network failure (TypeError)
            }).then(function (blob) {
                return decodeMaster(blob, job.photo);
            }).then(function (img) {
                // Kept for the next export only while the studio is still on this photo.
                if (!sameJob(job)) {
                    if (img.close) img.close();
                    throw userError(SWITCHED);
                }
                dropMaster();
                S.master = img;
                S.masterFor = id;
                return img;
            });
        }, function (e) {
            // status 1 is "not visible from here"; signed-out, IMP-off and offline keep ImpApi's words.
            throw e && e.status !== 1 && e.message ? userError(e.message) : userError(GONE);
        }).then(function (m) {
            job.master = m;
            return jobFonts(job);
        });
    }

    // Draws with the job's photo and doc in place of the live ones. paint()
    // is synchronous, so nothing else can run (or see the swap) in between.
    function withJob(job, fn) {
        var photo = S.photo, doc = S.doc, badge = S.badge;
        S.photo = job.photo;
        S.doc = job.doc;
        S.badge = job.badge;
        try { return fn(); } finally { S.photo = photo; S.doc = doc; S.badge = badge; }
    }

    function renderSize(key, job) {
        if (!sameJob(job) || (job.photo && S.masterFor !== job.photo.PhotoId)) return Promise.reject(userError(SWITCHED));
        var z = Core.SIZES[key];
        var c = document.createElement('canvas');
        c.width = z.w;
        c.height = z.h;
        var x = c.getContext('2d', { willReadFrequently: true });
        var m = job.master;
        var scale = m ? (m.naturalWidth || m.width) / job.photo.Width : 1;
        withJob(job, function () { paint(x, key, 1, m, scale, 'export'); });
        return new Promise(function (resolve, reject) {
            c.toBlob(function (b) { if (b) resolve(b); else reject(new Error('blob')); }, 'image/jpeg', JPEG_Q);
        });
    }
    function jobName(job) { return slug(job.doc.title || (job.photo && job.photo.Title)); }

    // After an export: a visible confirmation, then the caption and the alt
    // text scrolled into view (on a phone they would otherwise sit behind the
    // sheet), and "Copy caption" in the pinned export row.
    function reduceMotion() { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); }
    function showOk(text) {
        var el = $('imp-export-ok');
        if (!el) return;
        el.hidden = !text;
        el.innerHTML = text ? '<i class="fas fa-circle-check" aria-hidden="true"></i><span>' + esc(text) + '</span>' : '';
        if (!text && els.copyCaption) els.copyCaption.hidden = true;
    }
    function afterExport(what, job) {
        var credit = jobCredit(job), words = captionOut();
        els.captionCopy.querySelector('span').textContent = 'Copy';
        if (els.copyCaption) {
            els.copyCaption.hidden = !words;
            els.copyCaption.querySelector('span').textContent = 'Copy caption';
            // On phones it sits in the More list: open it, or the caption
            // that carries the credit would be offered unseen.
            if (words && moreShowing()) setMore(true, false);
        }
        if (els.captionAltCopy) els.captionAltCopy.querySelector('span').textContent = 'Copy';
        syncAlt();
        syncCaption();
        showOk(what + (credit ? ' Paste the caption with it so the photographer is credited.' : ''));
        sheetHeight();
        say(what);
        els.caption.scrollIntoView({ block: 'nearest', behavior: reduceMotion() ? 'auto' : 'smooth' });
    }

    // The caption: written from the post's words, its event and the brand's
    // hashtags until it is edited. A required credit is put back into whatever
    // is copied or shared (captionOut), so an edit can't lose it.
    var tagsHelper = null;
    function captionAuto() {
        var d = S.doc;
        return Words.draftCaption({
            purpose: d.purpose, title: d.title, subtitle: d.fields.subtitle, eyebrow: d.fields.eyebrow, award: d.fields.award,
            when: d.fields.when, place: d.fields.place, group: C.scopeName, fee: d.facts.fee, url: d.facts.url,
            credit: creditText(), tags: SB ? SB.hashtags(B) : ''
        });
    }
    function captionOut() { return Words.withCredit(S.doc.caption || captionAuto(), creditRequired() ? creditText() : ''); }
    function syncCaption() {
        var v = S.doc.caption || captionAuto();
        if (document.activeElement !== els.captionText && els.captionText.value !== v) els.captionText.value = v;
        els.captionAuto.hidden = !S.doc.caption;
        var hint = creditRequired()
            ? 'Written from your post; change anything. \u201c' + creditText() + '\u201d is added back if you take it out, because the photo\u2019s release asks for it.'
            : 'Written from your post; change anything, then copy it.';
        if (els.captionHint.textContent !== hint) els.captionHint.textContent = hint;
    }
    function setCaption(v) {
        S.doc.caption = String(v || '').trim() && v !== captionAuto() ? String(v) : '';
        mark('caption');
        checkpoint();
        syncCaption();
    }
    function syncCaptionHelper() {
        var host = $('imp-hashtags-help');
        var also = B && BC ? BC.alsoTagLine(B, 'instagram') : '';
        host.hidden = !B || (!also && !SB.hashtags(B));
        if (host.hidden || !window.ImpBrandUi || typeof window.ImpBrandUi.captionHelper !== 'function') return;
        var opts = { brand: B, platform: 'instagram', getText: function () { return els.captionText.value; }, setText: function (v) { setCaption(v); els.captionText.value = v; } };
        if (tagsHelper) tagsHelper.update(opts); else tagsHelper = window.ImpBrandUi.captionHelper(host, opts);
    }
    els.captionText.addEventListener('input', function () { setCaption(els.captionText.value); });
    els.captionAuto.addEventListener('click', function () {
        setCaption('');
        els.captionText.focus();
        els.captionText.value = captionAuto();
        say('Caption written again from the post.');
    });

    // Tells the shell (and any listener, e.g. Recently made) what was exported.
    function exported(job, keys, files) {
        dirty = false;
        draftSoon();
        if (!Shell || typeof Shell.emit !== 'function') return;
        Shell.emit('export', {
            module: 'image',
            kind: 'image',
            sizes: keys,
            photoIds: job.photo ? [idOf(job.photo)] : [],
            credit: jobCredit(job),
            alt: job.doc.alt || altValue(),
            files: files
        });
    }

    function failExport(e) {
        if (e && e.name === 'AbortError') return;
        // Only messages written for people are shown; never raw exception text.
        var msg = e && e.user ? e.message : "The image couldn't be made. Please try again.";
        setError(msg);
    }

    function run(task) {
        if (!S.open || isBusy()) return;
        if (S.editing) closeEditor(true);
        if (isSheet()) closeAllPops();
        checkpoint();
        setError('');
        var job = makeJob();
        setBusy(true, 'export');
        badgeReady(job).then(ready).then(task).catch(failExport).then(function () { setBusy(false, 'export'); });
    }

    els.dl.addEventListener('click', function () {
        run(function (job) {
            var key = job.doc.size;
            return renderSize(key, job).then(function (b) {
                var name = jobName(job) + '-' + key + '.jpg';
                ImpFile.save(b, name);
                afterExport('Downloaded ' + Core.SIZES[key].label + '.', job);
                exported(job, [key], [{ name: name, blob: b }]);
            });
        });
    });

    els.dlAll.addEventListener('click', function () {
        run(function (job) {
            var files = [];
            var blobs = [];
            var name = jobName(job);
            // With 14 sizes, "Download all sizes" zips the current size's group.
            var group = groupOf(job.doc.size);
            var keys = SIZE_KEYS.filter(function (k) { return groupOf(k) === group; });
            return keys.reduce(function (p, key) {
                return p.then(function () { return renderSize(key, job); }).then(function (b) {
                    blobs.push({ name: name + '-' + key + '.jpg', blob: b });
                    return ImpFile.blobBytes(b);
                }).then(function (bytes) {
                    files.push({ name: name + '-' + key + '.jpg', data: bytes });
                });
            }, Promise.resolve()).then(function () {
                var zip = Core.zipStore(files, new Date());
                ImpFile.save(new Blob([zip], { type: 'application/zip' }), name + '-' + group + '.zip');
                afterExport('Downloaded every ' + groupLabel(group).toLowerCase() + ' size (' + keys.length + ').', job);
                exported(job, keys, blobs);
            });
        });
    });

    var canShareFiles = false;
    try {
        canShareFiles = !!(navigator.canShare && navigator.share
            && navigator.canShare({ files: [new File([new Uint8Array([255, 216, 255])], 'post.jpg', { type: 'image/jpeg' })] }));
    } catch (e) {
        canShareFiles = false;
    }
    els.share.hidden = !canShareFiles;
    // Share renders the file first; "Share now" then calls navigator.share
    // straight from its own click (WebKit needs the user's tap to be the
    // share's activation, so nothing async may come before it). Any edit
    // after the render hides it again.
    var shareFile = null, shareJob = null;
    function invalidateShare() {
        shareFile = null;
        shareJob = null;
        if (els.shareNow) els.shareNow.hidden = true;
        if (els.share) els.share.hidden = !canShareFiles;
    }
    els.share.addEventListener('click', function () {
        run(function (job) {
            var key = job.doc.size;
            return renderSize(key, job).then(function (b) {
                // An edit (or a size switch) while it rendered: this file is not the post on screen.
                if (renderJSON !== job.render || S.doc.size !== key) throw userError('You changed the post while it was being made. Choose Share again.');
                var file = new File([b], jobName(job) + '-' + key + '.jpg', { type: 'image/jpeg' });
                if (!navigator.canShare({ files: [file] })) throw userError("This browser can't share this image. Use Download instead.");
                shareFile = file;
                shareJob = job;
                afterExport(Core.SIZES[key].label + ' is ready. Choose Share now.', job);
                if (els.shareNow) {
                    // Share now takes Share's place (the phone row has room for one).
                    els.shareNow.hidden = false;
                    els.share.hidden = true;
                    // On phones it sits in the More list: open it (a tap
                    // elsewhere may have closed it during the render), or the
                    // button would be focused unseen.
                    if (moreShowing()) setMore(true, false);
                    els.shareNow.focus({ preventScroll: true });
                }
            });
        });
    });
    if (els.shareNow) els.shareNow.addEventListener('click', function () {
        var file = shareFile, job = shareJob;
        if (!file || !job || !sameJob(job)) { invalidateShare(); return; }
        var data = { files: [file] }, words = captionOut();
        if (words) data.text = words;
        setError('');
        var p;
        try {
            p = navigator.share(data);
        } catch (e) {
            failExport(e && e.name === 'NotAllowedError' ? userError('Your browser stopped the share. Choose Share again, or use Download.') : e);
            return;
        }
        Promise.resolve(p).then(function () {
            invalidateShare();
            say('Shared ' + Core.SIZES[job.doc.size].label + '.');
            exported(job, [job.doc.size], [{ name: file.name, blob: file }]);
        }, function (e) {
            if (e && e.name === 'AbortError') { say('Share cancelled.'); return; }
            failExport(e && e.name === 'NotAllowedError' ? userError('Your browser stopped the share. Choose Share again, or use Download.') : e);
        });
    });

    // ---- Attach to plan (suite spec §7.4, §9) ----
    //
    // The same export path as Download: run() checks the photo and loads the
    // master, renderSize() draws each size with the credit, and only then is
    // each JPEG handed to ImpPlanLink.attach, one at a time (the first one
    // carries the handoff's replace id). The server decides what may be
    // attached; its refusals are shown as they are.
    function planSizes() {
        return Link ? Link.sizesNeeded().filter(function (k) { return !!Core.SIZES[k]; }) : [];
    }
    // Opened from "Replace": one image is swapped, so there is no "Attach all".
    function planReplacing() {
        return !!(Link && Link.ctx && Number(Link.ctx.ReplaceAssetId) > 0);
    }
    function attachToPlan(keysOf, done) {
        if (!Link) return;
        done = done || function (n, readyOk) { Link.done(els.planDone, n, readyOk); };
        run(function (job) {
            var keys = keysOf(job);
            if (!keys.length) throw userError('There is no size to attach.');
            var name = jobName(job);
            var alt = job.doc.alt || altValue();
            var files = [];
            var n = 0, readyOk = false;
            return keys.reduce(function (p, key) {
                return p.then(function () { return renderSize(key, job); }).then(function (b) {
                    var file = name + '-' + key + '.jpg';
                    files.push({ name: file, blob: b });
                    return Promise.resolve().then(function () {
                        return Link.attach({ blob: b, kind: 'image', origin: 'studio', sizeKey: key, altText: alt, photoIds: job.photo ? [idOf(job.photo)] : [], filename: file });
                    }).catch(function (e) {
                        // ImpPlanLink and ImpApi word their errors for people.
                        throw e && e.message && !e.user ? userError(e.message) : e;
                    });
                }).then(function (reply) {
                    n++;
                    // The first attach carried the replace id (ImpPlanLink): it is done.
                    if (planReplacing()) replaceAttached = true;
                    readyOk = !!(reply && reply.ready_ok);
                });
            }, Promise.resolve()).then(function () {
                afterExport(keys.length > 1 ? 'Attached ' + keys.length + ' sizes to the plan.' : 'Attached ' + Core.SIZES[keys[0]].label + ' to the plan.', job);
                done(n, readyOk);
                exported(job, keys, files);
            }, function (e) {
                // Some sizes went before one failed: say what is on the plan now.
                if (n > 0) done(n, false);
                throw e;
            });
        });
    }
    (function () {
        if (!els.planAttach && !els.planAttachAll) return;
        var ctxNow = Shell && typeof Shell.context === 'function' ? Shell.context() : null;
        var can = !!Link && !(ctxNow && ctxNow.canAttach === false);
        if (!can) {
            // No attaching from here: the row is Task 53's, Download its one primary.
            [els.planAttach, els.planAttachAll].forEach(function (b) { if (b) b.hidden = true; });
            els.dl.classList.remove('imp-btn-secondary');
            els.dl.classList.add('imp-btn-primary');
            return;
        }
        if (els.planAttach) {
            els.planAttach.hidden = false;
            els.planAttach.addEventListener('click', function () {
                attachToPlan(function (job) { return [job.doc.size]; });
            });
        }
        if (els.planAttachAll) {
            els.planAttachAll.hidden = planSizes().length < 2 || planReplacing();
            els.planAttachAll.addEventListener('click', function () {
                attachToPlan(function () { return planSizes(); });
            });
        }
    })();

    // Add to the plan: a post made on its own becomes a draft on the Planner, due
    // today with the usual channels, and the image goes on it like any attach. The
    // item is made once: a second tap, or a retry after a failed attach, reuses it.
    function addedToPlan() {
        var a = document.createElement('a');
        els.planDone.textContent = 'On the plan as a draft for today. ';
        a.className = 'imp-plan-done-link';
        a.href = Link.backUrl();
        a.setAttribute('data-imp-guard', '');
        a.textContent = 'Choose the day and where to post it';
        els.planDone.appendChild(a);
        els.planDone.hidden = false;
        els.planAdd.hidden = true;
        // On a phone the note can sit below the fold.
        els.planDone.scrollIntoView({ block: 'nearest', behavior: reduceMotion() ? 'auto' : 'smooth' });
    }
    function attachNew() {
        Link = window.ImpPlanLink;
        attachToPlan(function (job) { return [job.doc.size]; }, addedToPlan);
    }
    if (els.planAdd && C.planNew && window.ImpPlanLink) {
        els.planAdd.addEventListener('click', function () {
            if (isBusy() || !S.open) return;
            if (S.editing) closeEditor(true);
            if (C.plan) { attachNew(); return; }
            var purpose = Words.purpose(S.doc.purpose), now = new Date(), tz = '';
            var title = (S.doc.title || (purpose && purpose.label) || (S.photo && S.photo.Title) || 'New post').replace(/\s+/g, ' ').trim().slice(0, 80);
            try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { tz = ''; }
            els.planAdd.disabled = true;
            Api.post('ImpPlanAjax/itemsave', {
                scope: C.scope, item_id: 0, version: 0,
                item: {
                    Type: 'social', Title: title, Caption: captionOut(), Time: '', Tz: tz,
                    Date: [now.getFullYear(), ('0' + (now.getMonth() + 1)).slice(-2), ('0' + now.getDate()).slice(-2)].join('-'),
                    ChannelIds: C.planNew.ChannelIds, AssigneeId: C.planNew.AssigneeId
                }
            }).then(function (r) {
                els.planAdd.disabled = false;
                C.plan = { ItemId: r.item_id, Title: title, Sizes: [], ReplaceAssetId: 0, BackUrl: C.uir + 'ImpPlan/item/' + C.scope + '&id=' + r.item_id };
                attachNew();
            }, function (e) {
                els.planAdd.disabled = false;
                failExport(userError((e && e.message) || 'That couldn’t be added to the plan. Please try again.'));
            });
        });
    }

    // Copies a text, saying so on the button; falls back to selecting it.
    function copyText(text, btn, field, what) {
        var done = function () {
            window.ImpSave.copied(btn);
            say(what + ' copied.');
        };
        var fallback = function () {
            if (field) field.select();
            say('Select the ' + what.toLowerCase() + ' and copy it.');
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            if (field) field.select();
            try { document.execCommand('copy'); done(); } catch (e) { fallback(); }
        }
    }
    [[els.altCopy, els.alt], [els.captionAltCopy, els.captionAlt]].forEach(function (pair) {
        if (!pair[0]) return;
        pair[0].addEventListener('click', function () { copyText(pair[1] ? pair[1].value : altValue(), pair[0], pair[1], 'Picture description'); });
    });

    // Undo, redo, reset all: buttons, and Ctrl/Cmd+Z, Shift+Ctrl/Cmd+Z (or
    // Ctrl+Y) anywhere but in a text field (which keeps its own undo).
    if (els.undo) els.undo.addEventListener('click', undo);
    if (els.redo) els.redo.addEventListener('click', redo);
    if (els.resetAll) els.resetAll.addEventListener('click', resetAll);
    els.shuffles.forEach(function (b) { b.addEventListener('click', surprise); });
    document.addEventListener('keydown', function (ev) {
        if (!(ev.ctrlKey || ev.metaKey) || ev.altKey) return;
        var key = String(ev.key || '').toLowerCase();
        // Ctrl/Cmd+S saves the post, from a text field too, not the web page.
        if (key === 's' && !ev.shiftKey && S.open) {
            ev.preventDefault();
            if (!ev.repeat) els.savePost.click();
            return;
        }
        if (key !== 'z' && key !== 'y') return;
        var t = ev.target;
        if (t && (t.isContentEditable || t.tagName === 'TEXTAREA'
            || (t.tagName === 'INPUT' && /^(text|search|date|email|number|url|tel|password)$/i.test(t.type)))) return;
        if (!S.open) return;
        ev.preventDefault();
        if (key === 'y' || ev.shiftKey) redo(); else undo();
    });

    els.captionCopy.addEventListener('click', function () {
        copyText(captionOut(), els.captionCopy, els.captionText, 'Caption');
    });
    // The same caption from the pinned export row (always in reach on a phone).
    if (els.copyCaption) els.copyCaption.addEventListener('click', function () {
        copyText(captionOut(), els.copyCaption, els.captionText, 'Caption');
    });

    // ---- phone bottom sheet height ----

    // On a phone the tool row scrolls sideways: fade its right edge while
    // more tools are past it.
    var toolRow = document.querySelector('.imp-tools');
    function toolRowHint() {
        if (!toolRow) return;
        // Never while a section is open: the mask would clip its sheet too
        // (the sheet is a fixed-position child of the row).
        var more = isSheet() && !openTool && toolRow.scrollWidth - toolRow.scrollLeft - toolRow.clientWidth > 4;
        toolRow.classList.toggle('has-more', more);
    }
    if (toolRow) toolRow.addEventListener('scroll', toolRowHint, { passive: true });

    function sheetHeight() {
        var h = isSheet() ? els.toolbar.offsetHeight : 0;
        els.studio.style.setProperty('--imp-sheet-h', h + 'px');
    }

    // The sidebar is sticky at top:8px, but on load it starts below the page
    // header. Its height follows the room actually left under it on screen, so
    // the exports pinned at its foot are always visible and the tools scroll.
    var sideRaf = 0;
    function sideHeight() {
        sideRaf = 0;
        if (isSheet()) { els.toolbar.style.maxHeight = ''; return; }
        var top = Math.max(8, els.toolbar.getBoundingClientRect().top);
        els.toolbar.style.maxHeight = Math.max(280, window.innerHeight - top - 8) + 'px';
    }
    window.addEventListener('scroll', function () {
        if (!sideRaf) sideRaf = window.requestAnimationFrame(sideHeight);
    }, { passive: true });

    var resizeTimer = 0;
    function onResize() {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
            if (S.open && phone.on() !== isSheet()) { closeAllPops(); openStyle(false); phone.sync(true); syncPhotoControls(); }
            sheetHeight();
            sideHeight();
            toolRowHint();
            if (S.open) { fitCanvas(); draw(); }
            // Crossing 1280px turns the sizes row into a rail (or back): thumbnails change size.
            if (lastRail !== null && sizesInRail() !== lastRail) {
                lastRail = sizesInRail();
                sizesSig = {};
                renderSizes();
            }
        }, 80);
    }
    if (window.ResizeObserver) new ResizeObserver(onResize).observe(els.area);
    window.addEventListener('resize', onResize);

    // Every control from S.doc (on load, and when a snapshot is restored).
    function syncControls() {
        var d = S.doc;
        var pick = function (root, name, v) {
            var r = root && root.querySelector('input[name="' + name + '"][value="' + v + '"]');
            if (r) r.checked = true;
        };
        pick($('imp-size-list'), 'imp-size', d.size);
        pick($('imp-font-list'), 'imp-font', d.font);
        syncLookControls();
        syncColorControls();
        syncPhotoControls();
        syncLayoutControls();
        syncShieldControls();
        syncBorderControls();
        renderCreditControl();
        updateToolValues();
        syncAlt();
    }

    // ---- brand updated elsewhere (S2) ----

    // "Your group's brand was updated. Apply it?": Apply takes the new brand
    // and re-reads fill, font and mark only where the user has not changed
    // them. One undo step.
    function applyBrand(nb) {
        if (!SB || !nb || typeof nb !== 'object') return;
        window.ImpBrand = nb;
        B = nb;
        S.doc = SB.reapply(S.doc, S.brandTouched, B);
        renderBrandSwatches();
        renderFontList();
        renderMarkList();
        renderHeraldry();
        syncControls();
        rebuildLooked();
        reloadBadgeIfChanged();
        syncCaptionHelper();
        loadFont(S.doc.font).then(function () { if (S.open) draw(); });
        if (S.open) { fitCanvas(); draw(); }
        say('Your brand is applied. Anything you changed yourself stays as it is.');
    }
    if (B && SB && window.ImpBrandUi && typeof window.ImpBrandUi.watch === 'function') {
        window.ImpBrandUi.watch({
            scope: C.scope,
            onChange: function (nb) {
                window.ImpBrandUi.changedBar($('imp-brand-bar'), function () { applyBrand(nb); });
            }
        });
    }

    // ---- the export row's More list (phones) ----
    //
    // At 600px and under the row is Download and More; More opens the list
    // that holds the rest. Above 600px the list's items sit in the row (CSS
    // display: contents) and More is hidden, so its state does not matter.
    function moreShowing() {
        return !!els.more && !!els.moreList && window.getComputedStyle(els.more).display !== 'none';
    }
    function setMore(open, focusBack) {
        if (!els.more || !els.moreList) return;
        els.more.setAttribute('aria-expanded', open ? 'true' : 'false');
        els.moreList.classList.toggle('is-open', !!open);
        if (!open && focusBack) els.more.focus();
    }
    if (els.more && els.moreList) {
        els.more.addEventListener('click', function () {
            setMore(els.more.getAttribute('aria-expanded') !== 'true', false);
        });
        els.moreList.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && els.more.getAttribute('aria-expanded') === 'true') { ev.stopPropagation(); setMore(false, true); }
        });
        els.more.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && els.more.getAttribute('aria-expanded') === 'true') { ev.stopPropagation(); setMore(false, false); }
        });
        // A choice from the list closes it; so does a tap anywhere else.
        // Share stays open: Share now appears in its place once the file is made.
        els.moreList.addEventListener('click', function (ev) {
            var b = ev.target.closest('button');
            if (b && b !== els.share) setMore(false, false);
        });
        document.addEventListener('click', function (ev) {
            if (els.more.getAttribute('aria-expanded') !== 'true') return;
            if (els.more.contains(ev.target) || els.moreList.contains(ev.target)) return;
            setMore(false, false);
        });
    }

    // ---- studio to studio (suite spec §7.5, print-design §11.2) ----
    //
    // "Make a flyer from this" writes the handoff (photo, crop, title, date,
    // place, font, banner fill, look) to sessionStorage and goes to Print
    // Studio on the same photo and event. A page opened with &from=print
    // takes Print Studio's handoff ("Make the matching post") at start.
    var Handoff = window.ImpHandoff || null;
    function session() {
        try { return window.sessionStorage || null; } catch (e) { return null; }
    }
    function printUrl(query) {
        if (!Shell || typeof Shell.url !== 'function') return '';
        try { return String(Shell.url('print', query) || ''); } catch (e) { return ''; }
    }
    // Where the subject is, as a point on the unturned photo (0..1): the photo's
    // own focal point, until the view is framed by hand; then the middle of that
    // crop, or an art layout's own point in it.
    function cropFocus() {
        var key = S.doc.size, f = fitFor(key), own = { fx: clamp(+S.photo.FocalX || 0.5, 0, 1), fy: clamp(+S.photo.FocalY || 0.5, 0, 1) };
        if (!S.doc.crops[key]) return own;
        var R = photoFrame(), r = cropFor(key, R, R.at);
        if (R.at) r = { x: r.x + r.w * R.at.x, y: r.y + r.h * R.at.y, w: 0, h: 0 };
        if (f.rot || f.flip) r = Core.unorientRect(r, S.photo.Width, S.photo.Height, f.rot, f.flip);
        var fx = (r.x + r.w / 2) / S.photo.Width, fy = (r.y + r.h / 2) / S.photo.Height;
        if (!isFinite(fx) || !isFinite(fy)) return own;
        return { fx: clamp(fx, 0, 1), fy: clamp(fy, 0, 1) };
    }
    function studioHandoff() {
        var d = S.doc, l = d.look;
        return {
            from: 'studio',
            scope: String(C.scope || ''),
            photoId: S.photo ? +S.photo.PhotoId : 0,
            focus: S.photo ? cropFocus() : null,
            title: String(d.title || ''),
            eventId: +S.doc.eventId || 0,
            date: /^\d{4}-\d{2}-\d{2}$/.test(String(d.fields.date || '')) ? d.fields.date : '',
            place: String(d.fields.place || ''),
            font: d.font,
            fill: { mode: d.fill.mode, c1: d.fill.c1, c2: d.fill.c2, dir: d.fill.dir },
            look: {
                kind: l.kind, tint: l.tint, strength: l.strength, brightness: l.brightness, contrast: l.contrast,
                saturation: l.saturation || 0, warmth: l.warmth || 0,
                dark: l.kind === 'duotone' ? hexOk(d.fill.c1, NAVY) : ''
            }
        };
    }
    if (els.makeFlyer && Handoff && printUrl()) {
        els.makeFlyer.hidden = false;
        els.makeFlyer.addEventListener('click', function () {
            if (!S.open || isBusy()) return;
            var url = printUrl({ photo: S.photo ? +S.photo.PhotoId : '', event: +S.doc.eventId || '', from: 'studio' });
            if (!url) return;
            // The post as it is now; written only once leaving is settled, so a
            // Stay in the leave bar leaves nothing behind in storage. Without
            // storage Print Studio still opens on the same photo and event.
            var h = studioHandoff();
            var asked = typeof Shell.confirmLeave === 'function' ? Shell.confirmLeave() : Promise.resolve(true);
            asked.then(function (ok) {
                if (!ok) return;
                Handoff.write(session(), h, Date.now());
                Shell.go(url);   // Leave was chosen (or nothing to lose): goes without asking again
            });
        });
    }
    // Print Studio's handoff, read once at start. Applied before the photo
    // loads, so nothing in it has been touched by the user yet; the event and
    // plan prefills it follows are the page's, not the user's.
    function takePrintHandoff() {
        if (!Handoff) return null;
        var q;
        try { q = new URLSearchParams(window.location.search); } catch (e) { return null; }
        if (q.get('from') !== 'print') return null;
        return Handoff.take(session(), { now: Date.now(), scope: String(C.scope || ''), photoId: C.photo ? +C.photo.PhotoId : 0, want: 'print' });
    }
    function applyPrintHandoff(h) {
        var d = S.doc;
        var title = String(h.title == null ? '' : h.title).trim();
        if (title) d.title = Core.clampText(title, 120);
        if (/^\d{4}-\d{2}-\d{2}$/.test(String(h.date || ''))) {
            d.fields.date = String(h.date);
            if (!d.fields.when) d.fields.when = Words.whenText({ start: h.date });
        }
        if (typeof h.place === 'string' && h.place.trim()) d.fields.place = h.place.trim().slice(0, 80);
        if (FONTS.some(function (f) { return f.key === h.font; })) { d.font = h.font; S.brandTouched.font = true; }
        var hf = h.fill && typeof h.fill === 'object' ? h.fill : null;
        if (hf) {
            var c1 = hexOk(hf.c1 || (Array.isArray(hf.stops) ? hf.stops[0] : ''), '');
            if (c1) {
                var c2 = hexOk(hf.c2 || (Array.isArray(hf.stops) ? hf.stops[1] : ''), d.fill.c2);
                d.fill = { mode: FILL_MODES[hf.mode] ? hf.mode : 'solid', c1: c1, c2: c2, dir: hf.dir === 'diagonal' ? 'diagonal' : 'across' };
                S.brandTouched.fill = true;
            }
        }
        var hl = h.look && typeof h.look === 'object' ? h.look : null;
        if (hl && LOOKS[hl.kind]) {
            var n = function (v, lo, hi, dflt) { v = +v; return isFinite(v) ? clamp(v, lo, hi) : dflt; };
            d.look.kind = hl.kind;
            d.look.tint = hexOk(hl.tint, d.look.tint);
            d.look.strength = n(hl.strength, 0, 1, 1);
            d.look.brightness = n(hl.brightness, -1, 1, 0);
            d.look.contrast = n(hl.contrast, -1, 1, 0);
            d.look.saturation = n(hl.saturation, -1, 1, 0);
            d.look.warmth = n(hl.warmth, -1, 1, 0);
        }
        // Each size's first crop centres on the flyer's focus.
        var hfo = h.focus && typeof h.focus === 'object' ? h.focus : null;
        if (C.photo && hfo && isFinite(+hfo.fx) && isFinite(+hfo.fy)) {
            C.photo.FocalX = clamp(+hfo.fx, 0, 1);
            C.photo.FocalY = clamp(+hfo.fy, 0, 1);
        }
        if (+h.eventId > 0 && !(+d.eventId > 0)) d.eventId = +h.eventId;
        if (d.fields.when || d.fields.place) { d.purpose = 'event'; d.lastLayout = 'poster_event'; }
        say('Started from your flyer.');
    }

    // ---- start ----

    setToolsEnabled(false);
    syncControls();
    updateToolValues();
    sheetHeight();
    sideHeight();
    toolRowHint();
    // Did this page load as a reload, or by the browser's Back or Forward?
    function returning() {
        try {
            var n = performance.getEntriesByType('navigation')[0];
            return !!n && (n.type === 'reload' || n.type === 'back_forward');
        } catch (e) { return false; }
    }
    if (Shell && typeof Shell.registerDirty === 'function') {
        Shell.registerDirty('post', function () { return dirty && S.open && isUnsaved(); });
    }
    var starting = Promise.all([badgeLoader.want(markUrlNow()), loadFont(S.doc.font)]);
    stripSearch();
    loadSaved();

    // How to open, first match wins: Print Studio's handoff, the draft of this
    // very page after a reload, a saved post, an event, a plan item; else ask
    // what the post is for (with &photo='s photo in hand).
    var printHandoff = takePrintHandoff();
    var draft = !printHandoff && returning() ? readDraft() : null;
    if (draft && draft.q !== window.location.search) draft = null;
    var plan = C.context && C.context.kind === 'plan' ? C.context : null;
    var opens = !!(printHandoff || draft || C.saved || C.event || plan);
    els.studio.classList.toggle('is-starting', !opens);
    els.empty.hidden = opens;
    showKinds();
    if (C.savedMissing) setError('That saved post is no longer here. It may have been deleted.');

    if (opens) {
        if (draft) {
            starting.then(function () { return openDraft(draft); });
        } else {
            if (C.saved && !printHandoff) {
                S.doc = adopt(C.saved.post);
                S.design = { id: C.saved.id, rev: C.saved.rev, name: C.saved.name };
                S.brandTouched = { fill: true, font: true, mark: true };
                adoptSaved = S.doc.size;   // before &size= below: another size is a change
                if (C.saved.photoGone) setError(LOST_PHOTO);
            } else {
                if (plan && /^thank/i.test(String(plan.title || '')) && C.event) {
                    // The Planner's thank-you after an event: not another "come to this".
                    var ty = Words.purpose('thanks');
                    S.doc.purpose = 'thanks';
                    S.doc.lastLayout = ty.layout;
                    S.doc.title = ty.title;
                    S.doc.fields.subtitle = 'To everyone who came to ' + C.event.name;
                    S.doc.eventId = +C.event.id;
                } else if (C.event) {
                    S.doc.purpose = 'event';
                    S.doc.lastLayout = 'poster_event';
                    applyEvent(C.event);
                } else if (plan && plan.title) {
                    // The plan item's date is when to post, not something to put on the picture.
                    S.doc.title = Core.clampText(String(plan.title), 120);
                }
                if (printHandoff) applyPrintHandoff(printHandoff);
            }
            // &size= (or the plan item's size): open on that size.
            if (C.sizeKey && Core.SIZES[C.sizeKey]) S.doc.size = C.sizeKey;
            starting.then(function () { return openWith(C.photo); });
        }
    } else if (C.photo) {
        setBusy(true, 'photo');
        starting.then(function () { return setPhoto(C.photo); }).catch(function (e) {
            setError(e.message || GONE);
        }).then(function () { setBusy(false, 'photo'); });
    }
})();
