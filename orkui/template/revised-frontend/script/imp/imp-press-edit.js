/*
 * Press Kit item editor (ImpPress_edit.tpl; spec §5.6, presskit-design §8.2).
 *
 * Reads window.ImpConfig = {uir, csrf, scope, kitUrl, editBase, attest,
 * softWords, press:{item, type, isNew, date, isManager}, plan}.
 *
 * Text items (factsheet, release, statement) are typed on the page in the
 * shape they are read; this file only grows the fields, counts words (soft
 * targets: a warning, never a block), adds or removes quotes (three at most),
 * shows the About from window.ImpBrand under a release, and collects the
 * body as plain text for ImpPressAjax/savetext. A first save replaces the URL
 * with &item={id} (history.replaceState) and dispatches
 * 'imp:press-item-saved' {itemId, type, title, scope, plan}.
 *
 * Documents, graphics and press photos save their fields with setmeta;
 * "Replace file" pre-checks with ImpPressCore.precheckFile and uploads with
 * ImpApi.upload('ImpPressAjax/replace', …); a manager deletes an old version
 * after an inline confirm.
 *
 * Publish saves first when there is unsaved work, then publishes at the
 * chosen audience. "Ask an officer to make this public" posts requestpublic.
 * Unpublish, archive and delete open their inline confirm rows first.
 * Unsaved work is ImpShell.registerDirty('press item', fn). After a change
 * the page reloads with one line saying what happened
 * (sessionStorage 'imppk.flash'). No native dialogs.
 *
 * Second wave (ImpConfig.tools, Task 81):
 * - Highlights: the body of a release or fact sheet gets a mirror layer
 *   behind it whose <mark>s are ImpPressCore.highlightRanges(text,
 *   factStrings): the words that came from the ORK (an event's name, dates
 *   and place; the fact lines). The legend shows while anything is marked.
 * - Facts (managers, fact sheet): "Update facts" posts ImpPressAjax/facts
 *   and shows the proposed lines beside the current ones; "Use the ORK's
 *   numbers" saves unsaved work, then posts approvefacts with the token;
 *   "Add them to the text" appends the lines to the body.
 * - Schedule (tools.canSchedule): "Publish at" (Flatpickr enableTime) goes
 *   with publish as publish_at, with the browser's IANA zone as tz (the lib
 *   stores UTC); a stored time (tools.publishAtUtc) opens in the browser's
 *   zone. The sentence under the audience says when.
 * - An audience the viewer may not choose (an officer's Players statement)
 *   is a read-only [data-audience-fixed] line; audience() answers it as
 *   stored, so nothing here narrows it.
 * - Copy the link; Copy the email subject / text (tools.email, a saved release): unsaved
 *   work is saved first and the page reloads, so the copy matches the words.
 *
 * Opened for a plan item (ImpConfig.plan, Task 70): when
 * ImpPlanLink.active(), "Attach to plan" (#imppk-plan-attach) shows. A tap
 * saves what is unsaved (an editable item), then calls
 * ImpPlanLink.attachKit({kitItemId, label: title}) and fills
 * #imppk-plan-done with ImpPlanLink.done(). Attaching is only ever that
 * explicit tap: saving never attaches.
 *
 * "Used in" (Task 87): each #imppk-used-in [data-plan-item] row becomes a
 * guarded link into the Planner, ImpShell.url('planner', {item}); with no
 * Planner in the shell the row stays plain text.
 */
(function (root) {
    'use strict';

    var doc = root.document;
    if (!doc) return;
    var rootEl = doc.getElementById('imppk-edit-root');
    if (!rootEl) return;

    var C = root.ImpConfig || {};
    var P = C.press || {};
    var Api = root.ImpApi;
    var Core = root.ImpPressCore;
    var Shell = root.ImpShell;
    var jq = root.jQuery;
    var FLASH = 'imppk.flash';
    var TEXT = { factsheet: 1, release: 1, statement: 1 };
    var MAX_QUOTES = 3;
    var CAPTION_MAX = 40;

    var T = C.tools || {};
    var item = P.item || null;
    var type = String(P.type || '');
    var itemId = item ? Number(item.ItemId) || 0 : 0;
    var rev = String((item && item.Rev) || '');   // the draft as this page knows it
    var isText = !!TEXT[type];
    var isPhoto = type === 'photo';

    if (Api) Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });

    function $(id) { return doc.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || doc).querySelectorAll(sel)); }
    function closest(el, sel) { return el && el.closest ? el.closest(sel) : null; }
    function field(name) { return rootEl.querySelector('[data-field="' + name + '"]'); }
    function val(name) {
        var el = field(name);
        if (!el) return null;
        if (el.type === 'checkbox') return !!el.checked;
        return String(el.value || '').replace(/\r\n?/g, '\n').trim();
    }

    // -------------------------------------------------------------------
    // Messages
    // -------------------------------------------------------------------

    var statusEl = $('imppk-status'), errorEl = $('imppk-error');
    function say(text) {
        if (errorEl) errorEl.hidden = true;
        if (!statusEl) return;
        statusEl.textContent = text;
        statusEl.hidden = !text;
    }
    function fail(text) {
        if (statusEl) statusEl.hidden = true;
        if (!errorEl) return;
        errorEl.textContent = text;
        errorEl.hidden = !text;
        errorEl.scrollIntoView && errorEl.scrollIntoView({ block: 'nearest' });
    }
    function formError(form, text) {
        var box = form && form.querySelector('.imp-msg-error');
        if (!box) { fail(text); return; }
        box.textContent = text || '';
        box.hidden = !text;
    }
    function errText(e) { return (e && e.message) || 'Something went wrong. Please try again.'; }

    function setFlash(text) {
        try { root.sessionStorage.setItem(FLASH, String(text || '')); } catch (e) { /* private mode */ }
    }
    try {
        var flash = root.sessionStorage.getItem(FLASH);
        root.sessionStorage.removeItem(FLASH);
        if (flash) say(flash);
    } catch (e) { /* private mode */ }

    function busy(btn, on) {
        if (!btn) return;
        btn.disabled = !!on;
        if (on) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }

    // -------------------------------------------------------------------
    // Unsaved work
    // -------------------------------------------------------------------

    var dirty = false, edits = 0;   // edits counts them, so one made during a save is still unsaved after it
    function touch() { dirty = true; edits++; }
    var replaceDirty = false;
    Shell.registerDirty('press item', function () { return dirty || replaceDirty; });

    // The Save button is green while there is something to save.
    var paintSave = root.ImpSave.watch(rootEl, rootEl.querySelector('[data-act="save"]'), function () { return dirty; });

    // editBase already carries &plan= when the editor was opened for a plan item.
    function editUrl(id) { return String(C.editBase || '') + '&item=' + id; }

    function goWith(text, url) {
        dirty = replaceDirty = false;
        setFlash(text);
        if (url) root.location.href = url;
        else root.location.reload();
    }

    // -------------------------------------------------------------------
    // Fields: grow, count, dates, quotes, the About appendix
    // -------------------------------------------------------------------

    function grow(ta) {
        if (!ta || ta.tagName !== 'TEXTAREA') return;
        ta.style.height = 'auto';
        ta.style.height = Math.max(ta.scrollHeight, 24) + 'px';
    }

    function counts() {
        if (!Core) return;
        qa('.imppk-wc[data-wc-for]', rootEl).forEach(function (out) {
            var name = out.getAttribute('data-wc-for');
            var el = field(name);
            if (!el) return;
            var soft = Number(out.getAttribute('data-soft')) || 0;
            var n = Core.wordCount(el.value);
            if (name === 'caption') {
                out.textContent = n + ' of ' + CAPTION_MAX + ' words';
                out.classList.toggle('imppk-wc-over', n > CAPTION_MAX);
                return;
            }
            var st = Core.limitState(n, soft);
            out.textContent = st.text;
            out.classList.toggle('imppk-wc-over', st.over);
        });
    }

    // ---- ORK-derived words: a highlight mirror behind the body ----

    var factStrings = Array.isArray(T.factStrings) ? T.factStrings.filter(function (f) { return typeof f === 'string' && f; }) : [];
    var hlArea = (type === 'release' || type === 'factsheet') ? field('body') : null;
    var hlMirror = null;
    var hlLegend = rootEl.querySelector('[data-hl-legend]');
    if (hlArea && hlArea.parentNode && Core && typeof Core.highlightRanges === 'function') {
        var wrap = doc.createElement('div');
        wrap.className = 'imppk-hl';
        hlArea.parentNode.insertBefore(wrap, hlArea);
        hlMirror = doc.createElement('div');
        hlMirror.className = 'imppk-hl-mirror imppk-f imppk-f-body';
        hlMirror.setAttribute('aria-hidden', 'true');
        wrap.appendChild(hlMirror);
        wrap.appendChild(hlArea);
    }
    function paintHighlights() {
        if (!hlMirror || !hlArea) return;
        var text = hlArea.value;
        var ranges = factStrings.length ? Core.highlightRanges(text, factStrings) : [];
        hlMirror.textContent = '';
        var at = 0;
        ranges.forEach(function (r) {
            if (r.start > at) hlMirror.appendChild(doc.createTextNode(text.slice(at, r.start)));
            var m = doc.createElement('mark');
            m.textContent = text.slice(r.start, r.end);
            hlMirror.appendChild(m);
            at = r.end;
        });
        // A trailing newline needs a character after it to take up its line.
        hlMirror.appendChild(doc.createTextNode(text.slice(at) + '\u200b'));
        if (hlLegend) hlLegend.hidden = ranges.length === 0;
    }

    qa('textarea.imppk-f', rootEl).forEach(grow);
    counts();
    paintHighlights();

    qa('[data-date]', rootEl).forEach(function (el) {
        if (typeof root.flatpickr !== 'function') { if (!el.readOnly) el.type = 'date'; return; }
        root.flatpickr(el, {
            altInput: true, altFormat: 'F j, Y', dateFormat: 'Y-m-d', allowInput: false, disableMobile: true,
            clickOpens: !el.readOnly,
            onChange: function () { touch(); }
        });
        Shell.labelPicker(el);
    });

    // The dateline hugs its words. CSS field-sizing does it where the browser has it; elsewhere
    // each visible dateline input (flatpickr's alt input carries the same classes) is sized by
    // its text now and whenever it changes (flatpickr fires change on the hidden original,
    // which bubbles up to the dateline).
    (function dateline() {
        var line = rootEl.querySelector('.imppk-dateline');
        if (!line) return;
        function fit() {
            qa('input', line).forEach(function (el) {
                if (el.type === 'hidden') return;
                el.size = Math.max(4, el.value.length + 1);
            });
        }
        fit();
        line.addEventListener('input', fit);
        line.addEventListener('change', fit);
    })();

    var quotesEl = $('imppk-quotes');
    var quoteAdd = rootEl.querySelector('[data-act="quote-add"]');
    function quoteRows() { return qa('[data-quote-row]', quotesEl || rootEl); }
    function quotesChanged() {
        if (quoteAdd) quoteAdd.hidden = quoteRows().length >= MAX_QUOTES;
    }
    function addQuote() {
        var tpl = $('imppk-quote-tpl');
        if (!tpl || !quotesEl || quoteRows().length >= MAX_QUOTES) return;
        var row = tpl.content.firstElementChild.cloneNode(true);
        quotesEl.appendChild(row);
        quotesChanged();
        var ta = row.querySelector('textarea');
        if (ta) ta.focus();
        touch();
    }

    // Under a release, the About that publishing appends: Brand's short About, own rung first.
    (function about() {
        var el = $('imppk-about');
        var b = root.ImpBrand;
        var list = b && b.words && Array.isArray(b.words.about) ? b.words.about : [];
        for (var i = 0; i < list.length; i++) {
            var t = list[i] && (list[i].short || list[i].one);
            if (t && el) { el.textContent = String(t); return; }
        }
    })();

    // What publishing will do, in one sentence.
    var noteEl = $('imppk-publish-note');
    var live = !!(C.press && C.press.live);
    var canRead = isText ? 'read' : 'download';
    var NOTES = {
        team: 'Your Marketing team will see it in the press kit.',
        players: 'Players who are signed in will be able to ' + canRead + ' this.',
        public: live ? 'It goes on your public press page now, for anyone.'
            : 'Anyone with the link can ' + (isPhoto ? 'see' : canRead) + ' it. Your press page isn’t live yet, so nothing lists it until you finish setting that page up.'
    };
    function audience() {
        var r = rootEl.querySelector('input[name="audience"]:checked');
        if (r) return r.value;
        // Set by an officer and not the viewer's to choose: kept exactly as stored.
        var fixed = rootEl.querySelector('[data-audience-fixed]');
        return fixed ? String(fixed.getAttribute('data-audience-fixed') || 'team') : 'team';
    }
    /** The browser's IANA time zone ('' when the browser can't say: the server's zone then). */
    function browserZone() {
        try {
            var z = root.Intl && root.Intl.DateTimeFormat ? root.Intl.DateTimeFormat().resolvedOptions().timeZone : '';
            return typeof z === 'string' ? z : '';
        } catch (e) { return ''; }
    }
    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    /** A stored UTC 'Y-m-d H:i' as 'Y-m-d H:i' on the browser's clock ('' when unreadable). */
    function utcToLocalInput(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(v || ''));
        if (!m) return '';
        var d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5])));
        if (isNaN(d.getTime())) return '';
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()) + ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }
    var publishAtEl = T.canSchedule ? $('imppk-publish-at') : null;
    if (publishAtEl && T.publishAtUtc) {
        var atHere = utcToLocalInput(T.publishAtUtc);
        if (atHere) publishAtEl.value = atHere;
    }
    function publishAt() {
        var v = publishAtEl ? String(publishAtEl.value || '').trim() : '';
        return /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(v) ? v : '';
    }
    function whenText(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})$/.exec(v);
        if (!m) return '';
        var d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]));
        try {
            return d.toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' })
                + ' at ' + d.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
        } catch (e) { return v; }
    }
    var LATER = {
        team: 'Your Marketing team will see it in the press kit on {when}.',
        players: 'Players who are signed in will be able to read it from {when}.',
        public: live ? 'It goes on your public press page on {when}.' : 'Anyone with the link can read it from {when}.'
    };
    // The button names the place too, so nobody has to read the note to know.
    var publishLabel = rootEl.querySelector('[data-publish-label]');
    var WORDS = (C.press && C.press.publishWords) || {};
    function noteAudience() {
        if (!noteEl) return;
        var at = publishAt();
        if (publishLabel) publishLabel.textContent = at ? 'Schedule it' : (WORDS[audience()] || 'Publish');
        noteEl.textContent = at ? (LATER[audience()] || '').replace('{when}', whenText(at)) : (NOTES[audience()] || '');
    }
    // The Flatpickr's visible input is read-only, so "Publish now instead" is the
    // way back from a chosen (or already scheduled) time to publishing now.
    var publishAtPicker = null;
    var publishNowBtn = rootEl.querySelector('[data-act="publish-now"]');
    function scheduleChanged() {
        if (publishNowBtn) publishNowBtn.hidden = !publishAt();
        noteAudience();
    }
    function clearPublishAt() {
        if (!publishAtEl) return;
        if (publishAtPicker && typeof publishAtPicker.clear === 'function') publishAtPicker.clear();
        else publishAtEl.value = '';
        scheduleChanged();
        var shown = (publishAtPicker && publishAtPicker.altInput) || publishAtEl;
        if (shown && shown.focus) shown.focus();
    }
    if (publishAtEl) {
        if (typeof root.flatpickr === 'function') {
            publishAtPicker = root.flatpickr(publishAtEl, {
                enableTime: true, dateFormat: 'Y-m-d H:i', altInput: true, altFormat: 'F j, Y \\a\\t h:i K',
                minDate: 'today', allowInput: false, disableMobile: true,
                onChange: function () { scheduleChanged(); }
            });
            Shell.labelPicker(publishAtEl);
        } else {
            publishAtEl.placeholder = 'YYYY-MM-DD HH:MM';
            publishAtEl.addEventListener('input', scheduleChanged);
        }
    }
    scheduleChanged();

    // A release or statement needs a one-line description. It follows the first sentence
    // until someone writes their own.
    var summaryEl = field('summary');
    var summaryAuto = !!summaryEl && !summaryEl.readOnly && !summaryEl.value.trim()
        && (type === 'release' || type === 'statement');
    var summaryHint = $('imppk-summary-auto');
    function autoSummary() {
        if (summaryAuto && Core) summaryEl.value = Core.firstSentence(val('body') || '', 240);
        if (summaryHint) summaryHint.hidden = !(summaryAuto && summaryEl.value);
    }
    autoSummary();
    counts();

    rootEl.addEventListener('input', function (ev) {
        var t = ev.target;
        if (!t || !closest(t, '#imppk-doc, .imppk-settings')) return;
        touch();
        if (t === summaryEl) summaryAuto = false;
        else if (t.getAttribute('data-field') === 'body') autoSummary();
        grow(t);
        counts();
        if (t === hlArea) paintHighlights();
    });
    rootEl.addEventListener('change', function (ev) {
        var t = ev.target;
        if (t && t.name === 'audience') { noteAudience(); if (isText) touch(); }
        if (t && closest(t, '.imppk-settings')) touch();
    });

    // -------------------------------------------------------------------
    // Saving
    // -------------------------------------------------------------------

    function body() {
        if (type === 'release') {
            var quotes = quoteRows().map(function (row) {
                var t = row.querySelector('[data-quote="text"]'), w = row.querySelector('[data-quote="who"]');
                return { text: t ? t.value.trim() : '', who: w ? w.value.trim() : '' };
            }).filter(function (q) { return q.text || q.who; });
            return {
                headline: val('headline') || '', subhead: val('subhead') || '', city: val('city') || '',
                date: val('date') || '', body: val('body') || '', quotes: quotes
            };
        }
        return { body: val('body') || '' };
    }

    function titleNow() {
        if (type === 'release') return val('headline') || '';
        var t = val('title');
        return t !== null ? t : String((item && item.Title) || '');
    }

    function announce(id) {
        try {
            if (root.history && root.history.replaceState) root.history.replaceState(null, '', editUrl(id));
        } catch (e) { /* a sandboxed frame */ }
        rootEl.setAttribute('data-item', String(id));
        var preview = $('imppk-preview');
        if (preview) { preview.href = String(C.uir || '') + 'ImpPress/read/' + id + '&preview=1'; preview.hidden = false; }
        var heading = $('imppk-edit-title');
        if (heading && titleNow()) heading.textContent = titleNow();
        var detail = { itemId: id, type: type, title: titleNow(), scope: C.scope || '', plan: C.plan || null };
        var ev;
        try { ev = new root.CustomEvent('imp:press-item-saved', { detail: detail }); } catch (e) { ev = null; }
        if (ev) doc.dispatchEvent(ev);
    }

    // The description as loaded (or last saved): a press photo posts it only when it changed.
    var summaryLoaded = val('summary') || '';

    function dateFields(out) {
        out.show_until = val('show_until') || '';
        out.review_by = val('review_by') || '';
        out.names_officers = !!val('names_officers');
        return out;
    }

    /** Save what is on the page; resolves with the item id. */
    function save() {
        var at = edits;
        if (isText) {
            var wasNew = itemId === 0;
            var fields = dateFields({
                scope: C.scope, item_id: itemId, rev: rev, type: type, title: titleNow(), summary: val('summary') || '', body: body(),
                audience: audience()
            });
            // A release started from an event keeps its link to that event (first save only).
            if (wasNew && T.event && Number(T.event.id) > 0) {
                fields.event_id = Number(T.event.id);
                if (Number(T.event.detailId) > 0) fields.event_detail_id = Number(T.event.detailId);
            }
            return Api.post('ImpPressAjax/savetext', fields).then(function (r) {
                itemId = Number(r.item_id) || itemId;
                rev = String(r.rev || '');
                if (wasNew && itemId) announce(itemId);
                var sb = field('show_below');
                var next = Promise.resolve();
                if (sb && itemId) next = Api.post('ImpPressAjax/setmeta', { item_id: itemId, show_below: !!sb.checked });
                return next.then(function () {
                    dirty = edits !== at;
                    var w = Array.isArray(r.warnings) ? r.warnings.filter(Boolean) : [];
                    var done = item && item.Status === 'live' ? 'Saved. People still see the published version until you publish your changes.' : 'Draft saved.';
                    say(w.length ? done + ' ' + w.join(' ') : done);
                    return itemId;
                });
            }, function (e) {
                // Saving again after the message is the person's own choice to replace the other draft.
                if (e && e.data && e.data.conflict) rev = String(e.data.rev || '');
                throw e;
            });
        }
        var meta = dateFields({ item_id: itemId });
        // A press photo's description follows its caption (setMeta) unless the field itself was changed.
        var summaryNow = val('summary') || '';
        if (!isPhoto || summaryNow !== summaryLoaded) meta.summary = summaryNow;
        var t = val('title');
        if (t !== null && !isPhoto) meta.title = t;
        if (isPhoto) {
            var cap = val('caption') || '';
            if (Core && Core.wordCount(cap) > CAPTION_MAX) return Promise.reject(new Error('A press photo caption can be at most 40 words.'));
            meta.caption = cap;
        }
        var sb2 = field('show_below');
        if (sb2) meta.show_below = !!sb2.checked;
        return Api.post('ImpPressAjax/setmeta', meta).then(function (r) {
            var saved = r && r.item && typeof r.item.Summary === 'string' ? r.item.Summary : summaryNow;
            var sf = field('summary');
            if (sf && isPhoto && sf.value !== saved) { sf.value = saved; counts(); }
            summaryLoaded = val('summary') || '';
            dirty = edits !== at;
            say('Changes saved.');
            return itemId;
        });
    }

    function saveIfNeeded() {
        return dirty || itemId === 0 ? save() : Promise.resolve(itemId);
    }

    // -------------------------------------------------------------------
    // Attach to plan (the Planner's press deep link)
    // -------------------------------------------------------------------

    var Link = root.ImpPlanLink;
    var planOn = !!(Link && typeof Link.active === 'function' && Link.active());
    var canSave = !!rootEl.querySelector('[data-act="save"], [data-act="publish"]');
    var planBtn = $('imppk-plan-attach');
    var planDone = $('imppk-plan-done');
    if (planBtn) planBtn.hidden = !planOn || (itemId === 0 && !canSave);

    function planLabel() {
        var t = titleNow();
        if (t) return t;
        var h = $('imppk-edit-title');
        return h ? String(h.textContent || '').trim() : '';
    }

    function planAttach(btn) {
        if (!planOn) return;
        busy(btn, true);
        if (planDone) planDone.hidden = true;
        var first = canSave ? saveIfNeeded() : Promise.resolve(itemId);
        first.then(function (id) {
            return Link.attachKit({ kitItemId: id, label: planLabel() });
        }).then(function () {
            busy(btn, false);
            if (errorEl) errorEl.hidden = true;
            // Ruling: readyOk is always false here. A press item is not a post, so a kit
            // link never changes post readiness and there is no post-now kit to open
            // (attachkit answers {kit} only, no ready_ok).
            Link.done(planDone, 1, false);
        }, function (e) { busy(btn, false); fail(errText(e)); });
    }

    // -------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------

    function act(name, btn) {
        switch (name) {
            case 'save':
                root.ImpSave.saving(btn, true);
                save().then(function () { root.ImpSave.done(btn, false); paintSave(); }, function (e) {
                    root.ImpSave.saving(btn, false);
                    fail(errText(e));
                });
                return;
            case 'publish':
                busy(btn, true);
                saveIfNeeded().then(function (id) {
                    var at = publishAt();
                    return Api.post('ImpPressAjax/publish', { item_id: id, audience: audience(), publish_at: at, tz: at ? browserZone() : '' }).then(function (r) {
                        var where = { team: 'for your team', players: 'for signed-in players', public: live ? 'on your public press page' : 'for anyone with the link' }[audience()] || '';
                        var later = at && r && r.item && r.item.State === 'scheduled';
                        goWith((later ? 'Scheduled ' + where + ' for ' + whenText(at) + '.' : 'Published ' + where + '.')
                            + (audience() === 'public' && !live ? ' Use Copy the link to send it. To list it on your press page, finish setting that page up.' : ''), editUrl(id));
                    });
                }).then(null, function (e) { busy(btn, false); fail(errText(e)); });
                return;
            case 'requestpublic':
                busy(btn, true);
                saveIfNeeded().then(function (id) {
                    return Api.post('ImpPressAjax/requestpublic', { item_id: id }).then(function () {
                        goWith('Saved for the team. An officer needs to make it public.', editUrl(id));
                    });
                }).then(null, function (e) { busy(btn, false); fail(errText(e)); });
                return;
            case 'markreviewed':
                simple(btn, 'markreviewed', 'Marked as still right. It will ask again in six months.');
                return;
            case 'restore':
                simple(btn, 'restore', 'Restored as a draft.');
                return;
            case 'unpublish':
            case 'archive':
            case 'delete':
                confirmOpen(name, btn);
                return;
            case 'plan-attach': planAttach(btn); return;
            case 'publish-now': clearPublishAt(); return;
            case 'copy-link': copyLink(btn); return;
            case 'copy-email': copyEmail(btn, false); return;
            case 'copy-subject': copyEmail(btn, true); return;
            case 'facts-check': factsCheck(btn); return;
            case 'facts-use': factsUse(btn); return;
            case 'facts-insert': factsInsert(); return;
            case 'facts-cancel': factsOpen(false); return;
            case 'quote-add': addQuote(); return;
            case 'quote-remove': {
                var row = closest(btn, '[data-quote-row]');
                if (row && row.parentNode) row.parentNode.removeChild(row);
                quotesChanged();
                touch();
                if (quoteAdd && !quoteAdd.hidden) quoteAdd.focus();
                return;
            }
            case 'open-replace': replaceOpen(true); return;
            case 'close-replace': replaceOpen(false); return;
            case 'deleteversion': versionConfirm(btn); return;
            default:
        }
    }

    // ---- Copy as email (a saved release) ----

    function copyText(text) {
        if (root.navigator && root.navigator.clipboard && root.navigator.clipboard.writeText) {
            return root.navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            var ta = doc.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.top = '-1000px';
            doc.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = doc.execCommand('copy'); } catch (e) { ok = false; }
            doc.body.removeChild(ta);
            if (ok) resolve(); else reject(new Error('copy'));
        });
    }

    // Who can open the link: the audience it was published for, not a choice that is still unsaved.
    var OPENS = { team: 'Only your Marketing team can open it.', players: 'Anyone signed in to the ORK can open it.', public: 'Anyone can open it.' };
    function copyLink(btn) {
        var said = rootEl.querySelector('.imppk-email-said'), url = btn.getAttribute('data-link');
        copyText(url).then(function () {
            if (said) said.textContent = 'Link copied. ' + (OPENS[String((item && item.Audience) || '')] || '');
        }, function () { if (said) said.textContent = 'Couldn’t copy here. The link is ' + url; });
    }

    function copyEmail(btn, subjectOnly) {
        var mail = T.email || null;
        var said = rootEl.querySelector('.imppk-email-said');
        if (!mail) return;
        if (dirty) {
            // The email is made from the saved words: save, then come back to copy.
            busy(btn, true);
            save().then(function (id) {
                goWith('Saved. Copy it again and you’ll get your latest words.', editUrl(id));
            }, function (e) { busy(btn, false); fail(errText(e)); });
            return;
        }
        var text = subjectOnly ? String(mail.Subject || '') : String(mail.Body || '');
        copyText(text).then(function () {
            if (said) said.textContent = subjectOnly ? 'Subject copied. Paste it into the subject line of your email.' : 'Text copied. Paste it into your email.';
        }, function () {
            if (said) said.textContent = "Couldn't copy here. Open Preview and copy the text from there.";
        });
    }

    // ---- Facts from the ORK (managers, fact sheet) ----

    var factsPanel = $('imppk-facts-panel');
    var factsNow = null;   // {lines, as_of, token} from ImpPressAjax/facts

    function factsOpen(open) {
        if (!factsPanel) return;
        factsPanel.hidden = !open;
        var b = rootEl.querySelector('[data-act="facts-check"]');
        if (b) {
            b.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (!open) b.focus();
        }
    }

    function fillList(ul, lines) {
        if (!ul) return;
        ul.textContent = '';
        lines.forEach(function (t) {
            var li = doc.createElement('li');
            li.textContent = t;
            ul.appendChild(li);
        });
    }

    function lineTexts(lines) {
        return (Array.isArray(lines) ? lines : []).map(function (l) {
            return l && typeof l === 'object' ? String(l.text || '') : String(l || '');
        }).filter(Boolean);
    }

    function factsCheck(btn) {
        if (!factsPanel) return;
        if (!factsPanel.hidden) { factsOpen(false); return; }
        busy(btn, true);
        formError(factsPanel, '');
        Api.post('ImpPressAjax/facts', { scope: C.scope }).then(function (r) {
            busy(btn, false);
            factsNow = { lines: lineTexts(r.lines), as_of: String(r.as_of || ''), token: String(r.token || '') };
            fillList(factsPanel.querySelector('[data-facts="proposed"]'), factsNow.lines);
            var asof = factsPanel.querySelector('[data-facts="asof"]');
            if (asof) {
                var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(factsNow.as_of);
                var day = m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : null;
                var txt = day ? day.toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' }) : factsNow.as_of;
                asof.textContent = 'Counted from the ORK as of ' + txt + '. Check them before you use them.';
            }
            factsOpen(true);
            var use = factsPanel.querySelector('[data-act="facts-use"]');
            if (use) use.focus();
        }, function (e) { busy(btn, false); fail(errText(e)); });
    }

    function factsUse(btn) {
        if (!factsNow) return;
        busy(btn, true);
        var first = dirty ? save() : Promise.resolve(itemId);
        first.then(function () {
            return Api.post('ImpPressAjax/approvefacts', { scope: C.scope, token: factsNow.token });
        }).then(function (r) {
            var id = Number(r.item_id) || itemId;
            goWith('The ORK\'s numbers are on your fact sheet. Publish it to put them on the press page.', editUrl(id));
        }, function (e) {
            busy(btn, false);
            formError(factsPanel, errText(e));
        });
    }

    function factsInsert() {
        if (!factsNow || !hlArea || hlArea.readOnly) return;
        var add = factsNow.lines.join('\n');
        if (!add) return;
        var cur = hlArea.value.replace(/\s+$/, '');
        hlArea.value = cur ? cur + '\n\n' + add : add;
        factsNow.lines.forEach(function (t) { if (factStrings.indexOf(t) === -1) factStrings.push(t); });
        touch();
        grow(hlArea);
        counts();
        paintHighlights();
        say('Added to the text. Save the draft to keep them.');
    }

    function simple(btn, action, done) {
        busy(btn, true);
        Api.post('ImpPressAjax/' + action, { item_id: itemId }).then(function () {
            goWith(done, editUrl(itemId));
        }, function (e) { busy(btn, false); fail(errText(e)); });
    }

    // ---- Inline confirm rows: unpublish, archive, delete ----

    var DONE = {
        unpublish: 'Unpublished. It is a draft again.',
        archive: 'Archived. Restore it from the press kit any time.',
        delete: 'Deleted.'
    };
    function confirmOpen(name, btn) {
        var box = $('imppk-confirm-' + name);
        if (!box) return;
        qa('.imppk-confirm', rootEl).forEach(function (b) { if (b !== box) b.hidden = true; });
        qa('[aria-controls^="imppk-confirm-"]', rootEl).forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
        box.hidden = !box.hidden;
        btn.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
        if (!box.hidden) {
            var go = box.querySelector('[data-confirm-go]');
            if (go) go.focus();
        }
    }
    rootEl.addEventListener('click', function (ev) {
        var go = closest(ev.target, '[data-confirm-go]');
        var cancel = closest(ev.target, '[data-confirm-cancel]');
        if (cancel) {
            var box = closest(cancel, '.imppk-confirm');
            if (box) {
                box.hidden = true;
                var opener = rootEl.querySelector('[aria-controls="' + box.id + '"]');
                if (opener) { opener.setAttribute('aria-expanded', 'false'); opener.focus(); }
            }
            return;
        }
        if (!go) return;
        var name = go.getAttribute('data-confirm-go');
        busy(go, true);
        Api.post('ImpPressAjax/' + name, { item_id: itemId }).then(function () {
            goWith(DONE[name] || 'Done.', name === 'delete' ? String(C.kitUrl || '') : editUrl(itemId));
        }, function (e) { busy(go, false); fail(errText(e)); });
    });

    // ---- Versions: replace the file, delete an old version ----

    var replaceForm = $('imppk-replace-form');
    function replaceOpen(open) {
        if (!replaceForm) return;
        replaceForm.hidden = !open;
        var btn = rootEl.querySelector('[data-act="open-replace"]');
        if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            var f = replaceForm.querySelector('input[type="file"]');
            if (f) f.focus();
        } else {
            replaceForm.reset();
            replaceDirty = false;
            formError(replaceForm, '');
            if (btn) btn.focus();
        }
    }
    if (replaceForm) {
        replaceForm.addEventListener('input', function () { replaceDirty = true; });
        replaceForm.addEventListener('change', function (ev) {
            var t = ev.target;
            if (!t || t.type !== 'file') return;
            var file = t.files && t.files[0];
            formError(replaceForm, '');
            if (!file || !Core) return;
            var chk = Core.precheckFile(file.name, file.size);
            if (!chk.ok) { formError(replaceForm, chk.error); return; }
            if (chk.family !== type) {
                formError(replaceForm, type === 'graphic'
                    ? 'A new version must be an image too: PNG, JPEG or WebP.'
                    : 'A new version must be a document too: PDF, DOCX or ODT.');
            }
        });
        replaceForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var fileEl = replaceForm.elements.namedItem('file');
            var noteEl2 = replaceForm.elements.namedItem('note');
            var attestEl = replaceForm.elements.namedItem('attest');
            var file = fileEl && fileEl.files && fileEl.files[0];
            if (!file) { formError(replaceForm, 'Choose a file to upload.'); return; }
            var chk = Core ? Core.precheckFile(file.name, file.size) : { ok: true, family: type };
            if (!chk.ok) { formError(replaceForm, chk.error); return; }
            if (chk.family && chk.family !== type) {
                formError(replaceForm, type === 'graphic'
                    ? 'A new version must be an image too: PNG, JPEG or WebP.'
                    : 'A new version must be a document too: PDF, DOCX or ODT.');
                return;
            }
            var note = noteEl2 ? noteEl2.value.trim() : '';
            if (!note) { formError(replaceForm, "Say what changed, like 'New park day time'."); if (noteEl2) noteEl2.focus(); return; }
            if (!attestEl || !attestEl.checked) { formError(replaceForm, 'Confirm the statement to upload.'); return; }
            var fd = new root.FormData();
            fd.append('file', file, file.name);
            fd.append('item_id', String(itemId));
            fd.append('note', note);
            fd.append('attest', '1');
            var btn = replaceForm.querySelector('button[type="submit"]');
            var prog = replaceForm.querySelector('.imppk-progress');
            var bar = prog && prog.querySelector('span');
            busy(btn, true);
            if (prog) prog.hidden = false;
            Api.upload('ImpPressAjax/replace', fd, function (frac) {
                if (bar) bar.style.width = Math.round(Math.max(0, Math.min(1, frac)) * 100) + '%';
            }).then(function (r) {
                goWith('Version ' + (Number(r.version) || '') + ' uploaded. The link now serves it.', editUrl(itemId));
            }, function (e) {
                busy(btn, false);
                if (prog) prog.hidden = true;
                formError(replaceForm, errText(e));
            });
        });
    }

    function versionConfirm(btn) {
        var n = Number(btn.getAttribute('data-version')) || 0;
        var cell = closest(btn, 'td');
        if (!n || !cell || cell.querySelector('.imppk-vconfirm')) return;
        var box = doc.createElement('div');
        box.className = 'imp-confirm imppk-vconfirm';
        var p = doc.createElement('p');
        p.textContent = 'Delete version ' + n + '? Its file is removed to free space. The item keeps its link.';
        var acts = doc.createElement('div');
        acts.className = 'imp-form-actions';
        var go = doc.createElement('button');
        go.type = 'button';
        go.className = 'imp-btn imp-btn-danger';
        go.textContent = 'Delete version';
        var keep = doc.createElement('button');
        keep.type = 'button';
        keep.className = 'imp-btn imp-btn-secondary';
        keep.textContent = 'Keep';
        acts.appendChild(go);
        acts.appendChild(keep);
        box.appendChild(p);
        box.appendChild(acts);
        cell.appendChild(box);
        btn.setAttribute('aria-expanded', 'true');
        go.focus();
        keep.addEventListener('click', function () {
            cell.removeChild(box);
            btn.setAttribute('aria-expanded', 'false');
            btn.focus();
        });
        go.addEventListener('click', function () {
            busy(go, true);
            Api.post('ImpPressAjax/deleteversion', { item_id: itemId, version: n }).then(function (r) {
                var freed = Core && r && r.freed_bytes ? ' ' + Core.formatBytes(r.freed_bytes) + ' freed.' : '';
                goWith('Version ' + n + ' deleted.' + freed, editUrl(itemId));
            }, function (e) { busy(go, false); fail(errText(e)); });
        });
    }

    // -------------------------------------------------------------------
    // Wiring
    // -------------------------------------------------------------------

    rootEl.addEventListener('click', function (ev) {
        var btn = closest(ev.target, '[data-act]');
        if (!btn || !rootEl.contains(btn) || btn.tagName === 'A') return;
        act(btn.getAttribute('data-act'), btn);
    });

    // Enter in a one-line field never submits the document form.
    var docForm = $('imppk-doc');
    if (docForm) docForm.addEventListener('submit', function (ev) { ev.preventDefault(); });

    var versions = $('imppk-versions');
    if (versions && jq && jq.fn && jq.fn.DataTable) {
        jq(versions).DataTable({
            dom: 't',
            paging: false,
            info: false,
            autoWidth: false,
            order: [[0, 'desc']],
            columnDefs: [{ targets: 'imp-col-actions', orderable: false, searchable: false }]
        });
    }

    // The headline and subheading grow to fit but are one line each: Enter moves on instead of breaking them.
    rootEl.addEventListener('keydown', function (ev) {
        var id = ev.target && ev.target.id;
        if (ev.key !== 'Enter' || ev.isComposing || (id !== 'imppk-f-headline' && id !== 'imppk-f-subhead')) return;
        ev.preventDefault();
        var next = $(id === 'imppk-f-headline' ? 'imppk-f-subhead' : 'imppk-f-city');
        if (next) next.focus();
    });

    doc.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') return;
        qa('.imppk-confirm', rootEl).forEach(function (b) {
            if (b.hidden) return;
            b.hidden = true;
            var opener = rootEl.querySelector('[aria-controls="' + b.id + '"]');
            if (opener) { opener.setAttribute('aria-expanded', 'false'); opener.focus(); }
        });
    });

    // "Used in: Pitch to {outlet}, {date}": each row links into the Planner.
    qa('#imppk-used-in [data-plan-item]', rootEl).forEach(function (row) {
        var planId = Number(row.getAttribute('data-plan-item')) || 0;
        var href = planId > 0 ? root.ImpShell.url('planner', { item: planId }) : '';
        if (!href) return;
        var a = doc.createElement('a');
        a.className = 'imp-link imppk-used-row';
        a.href = href;
        a.setAttribute('data-imp-guard', '');
        a.setAttribute('data-plan-item', String(planId));
        a.textContent = row.textContent;
        row.parentNode.replaceChild(a, row);
    });

    rootEl.setAttribute('data-ready', '1');
})(typeof window !== 'undefined' ? window : this);
