/* ==========================================================================
   survey-settings.js — the survey settings modal, shared by the builder and
   the survey list (spec §7 "Settings").

   Shell and config: _survey_settings_modal.tpl (window.SvSettingsConfig =
   {uir, csrf, shareBase}).

     SvSettings.open({
       surveyId,        required
       section,         'basics' | 'audience' | 'schedule' | 'privacy' |
                        'credit' | 'promotion' | 'experience'
       data,            {survey, locked, edit_available}; fetched when absent
       pre,             the last SurveyAjax/preflight reply, when the host has one
       opener,          what gets the focus back on close: a node, or a function
                        for one the host may have redrawn
       onSurvey(row),   after every save, with the fresh survey row
       onPreflight(p),  when the audience size was read again
       onCredit(on),    the owner's bonus credit was switched
       onClose(changed)
     })
     SvSettings.facts(survey, extra)   the one-line summary both hosts show
     SvSettings.dirty()                anything unsaved or on the wire?

   Every field saves itself, as in the builder: edits to one field are held for
   400 ms and sent once, the state in the header says Saving / Saved / Not
   saved, and a refusal is shown beside its field. The queue here is separate
   from the builder's because the list has no builder.

   A change to who may answer, or to privacy, on an OPEN survey asks first (once
   per section per visit): it reaches respondents the moment it is saved.

   window.SvFields holds the small field-markup helpers this file shares with
   survey-build.js.
   ========================================================================== */

(function (window, document) {
    'use strict';

    var LOCK_TIP = 'Locked: this survey has been opened. Wording stays editable; structure does not.';

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', '\'': '&#39;' }[c];
        });
    }
    function $(id) { return document.getElementById(id); }
    function el(sel, root) { return (root || document).querySelector(sel); }
    function els(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
    function truthy(v) { return v === 1 || v === true || v === '1'; }
    function hasKeys(o) { return Object.keys(o).length > 0; }
    function plural(n, one, many) { return Number(n).toLocaleString() + ' ' + (n === 1 ? one : many); }

    /* -------------------------------------------------------- field markup */

    function fieldRow(inner, label, hint, forId) {
        var body;
        if (!label) {
            body = inner;
        } else if (forId) {
            body = '<label class="svb-label" for="' + forId + '">' + esc(label) + '</label>' + inner;
        } else {
            body = '<label class="svb-label svb-label-wrap"><span>' + esc(label) + '</span>' + inner + '</label>';
        }
        return '<div class="svb-field">' + body +
               (hint ? '<p class="svb-hint">' + esc(hint) + '</p>' : '') + '</div>';
    }

    function textInput(attrs, value, extra) {
        return '<input type="' + (attrs.type || 'text') + '" class="sv-input" ' + (extra || '') +
               (attrs.id ? ' id="' + attrs.id + '"' : '') +
               (attrs.max ? ' maxlength="' + attrs.max + '"' : '') +
               (attrs.placeholder ? ' placeholder="' + esc(attrs.placeholder) + '"' : '') +
               (attrs.min !== undefined && attrs.min !== null ? ' min="' + attrs.min + '"' : '') +
               (attrs.hi !== undefined && attrs.hi !== null ? ' max="' + attrs.hi + '"' : '') +
               (attrs.step ? ' step="' + attrs.step + '"' : '') +
               (attrs.disabled ? ' disabled data-tip="' + esc(LOCK_TIP) + '"' : '') +
               ' value="' + esc(value === null || value === undefined ? '' : value) + '">';
    }

    function checkRow(label, checked, extra, disabled, hint) {
        return '<div class="svb-field svb-field-check">' +
               '<label class="svb-check">' +
               '<input type="checkbox" ' + extra + (checked ? ' checked' : '') +
               (disabled ? ' disabled data-tip="' + esc(LOCK_TIP) + '"' : '') + '>' +
               '<span>' + esc(label) + '</span></label>' +
               (hint ? '<p class="svb-hint">' + esc(hint) + '</p>' : '') +
               '</div>';
    }

    function selectRow(label, options, value, extra, disabled, hint) {
        var html = '<select class="sv-select" ' + extra +
                   (disabled ? ' disabled data-tip="' + esc(LOCK_TIP) + '"' : '') + '>';
        options.forEach(function (o) {
            html += '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(value) ? ' selected' : '') + '>' +
                    esc(o[1]) + '</option>';
        });
        html += '</select>';
        return fieldRow(html, label, hint);
    }

    /** A labelled radio group; every radio carries `extra` (its data-sv-field), and change saves the checked one. */
    function radioRow(label, name, options, value, extra, hint) {
        var html = '<fieldset class="svb-field svb-radios"><legend class="svb-label">' + esc(label) + '</legend>';
        options.forEach(function (o) {
            html += '<label class="svb-check svb-radio"><input type="radio" name="' + esc(name) + '" value="' + esc(o[0]) + '" ' + extra +
                    (String(o[0]) === String(value) ? ' checked' : '') + '><span>' + esc(o[1]) + '</span></label>';
        });
        html += (hint ? '<p class="svb-hint">' + esc(hint) + '</p>' : '') + '</fieldset>';
        return html;
    }

    /** Clipboard, with `say(message, ok)` for the outcome; the link itself when it was refused. */
    function copyText(text, say, done) {
        function manual() { say('Copy this link: ' + text, false); }
        if (window.navigator.clipboard && window.navigator.clipboard.writeText) {
            window.navigator.clipboard.writeText(text).then(function () { say(done || 'Share link copied.', true); }, manual);
        } else {
            manual();
        }
    }

    /**
     * copyText() for a link still being fetched. The clipboard is claimed at
     * once: some browsers refuse a write that starts after the click is over.
     */
    function copyLater(promise, say, done) {
        var clip = window.navigator.clipboard, claimed;
        function quiet() { /* whoever made the promise reports its failure */ }
        try {
            claimed = clip.write([new window.ClipboardItem({
                'text/plain': promise.then(function (text) { return new window.Blob([text], { type: 'text/plain' }); })
            })]);
        } catch (e) {
            claimed = window.Promise.reject(e);   // no such API here: copy once the link is known
        }
        claimed['catch'](quiet);
        promise.then(function (text) {
            claimed.then(function () { say(done, true); }, function () { copyText(text, say, done); });
        })['catch'](quiet);
    }

    window.SvFields = {
        LOCK_TIP: LOCK_TIP, fieldRow: fieldRow, textInput: textInput, checkRow: checkRow,
        selectRow: selectRow, radioRow: radioRow, copyText: copyText
    };

    /* ---------------------------------------------------------------- state */

    var CFG = window.SvSettingsConfig || {};
    var SAVE_MS = 400;

    var host    = null;     // the open() options while the modal is up
    var S       = {};       // the survey row
    var locked  = false;
    var editAvailable = true;
    var creator = '';       // kept from the first row: an update reply has no creator
    var pre     = null;     // SurveyAjax/preflight
    var scopes  = null;     // SurveyAjax/scopes, null until it lands
    var managerLabel = '';
    var events  = null;     // SurveyAjax/event_options
    var eventsFailed = false;
    var scopesFailed = false;
    var creditOn = null;    // null until credit_status answers
    var section = 'basics';
    var changed = false;
    var opener  = null;
    var visit   = 0;        // guards replies that land after a close or reopen

    var pending  = {};      // field -> {fields, node, timer}
    var failed   = {};      // field -> message
    var held     = {};      // field -> message (a blank title, never sent)
    var inflight = 0;
    var waiters  = [];
    var cleared  = {};      // section -> true once its open-survey question was answered
    var ask      = null;    // {yes, no}
    var paneOfKey = {};     // field -> the section it was last edited in
    var pressed  = false;   // a pointer is down on the panel
    var stale    = {};      // section -> true: repaint it once nothing in it is unsaved
    var fps      = [];
    var errSeq   = 0;

    /* What the runner shows (survey-take.js, spec §2), repeated here word for
       word so an owner can read exactly what respondents are asked. The runner
       is where it is authored: change it there first. */
    var CONSENT_COPY = {
        intro:   'Your answers are recorded either way. Choose what the ORK may attach to them:',
        notice:  'At the end you\'ll choose whether your answers are linked to your profile, kept to your kingdom and years played, or fully anonymous.',
        full:    'Link my answers to my ORK profile. The {scope} officers and ORK administrators who run this survey, now and in future reigns, will see my name beside my answers, including in exported spreadsheets.',
        // {managers} is the server's manager_label, the whole management chain.
        fullChain: 'Link my answers to my ORK profile. {managers} who run this survey, now and in future reigns, will see my name beside my answers, including in exported spreadsheets.',
        fullOrk: 'Link my answers to my ORK profile. The ORK administrators who run this survey, now and in future administrations, will see my name beside my answers, including in exported spreadsheets.',
        partial: 'Record only my kingdom and a years-played range, such as 3–5 years. No name, no profile link.',
        anon:    'Record nothing about me.',
        anonEdit: 'Record nothing about me, apart from a private link kept only so I can change my answers; it is wiped when the survey closes.',
        credit:  'This survey gives a bonus credit toward your class levels, which will appear on your ORK profile. It is only given when you choose “With my name”.',
        creditMaybe: 'This survey may later give a bonus credit toward your class levels, which would appear on your ORK profile. It is only given when you choose “With my name”.'
    };

    var SECTIONS = [
        { id: 'basics',     title: 'Basics',       icon: 'fa-circle-info',           html: basicsHtml },
        { id: 'audience',   title: 'Audience',     icon: 'fa-users',                 html: audienceHtml },
        { id: 'schedule',   title: 'Schedule',     icon: 'fa-calendar-days',         html: scheduleHtml },
        { id: 'privacy',    title: 'Privacy',      icon: 'fa-user-shield',           html: privacyHtml },
        { id: 'credit',     title: 'Bonus credit', icon: 'fa-award',                 html: creditHtml },
        { id: 'promotion',  title: 'Promotion',    icon: 'fa-bullhorn',              html: promotionHtml },
        { id: 'experience', title: 'Experience',   icon: 'fa-wand-magic-sparkles',   html: experienceHtml }
    ];

    /** Fields whose change on an open survey reaches people at once. */
    var ASK_FIRST = {
        AudienceKingdomIds: 'audience', AudienceActiveOnly: 'audience', AudienceRecentMonths: 'audience',
        AudienceEventCalendardetailId: 'audience', AudienceMinTenureMonths: 'audience',
        DataGateEnabled: 'privacy', ResultsShare: 'sharing', ResultsShareTiming: 'sharing'
    };
    var ASK_TEXT = {
        audience: 'This survey is open, so a new audience applies right away. Players it leaves out can no longer answer. Answers already sent stay.',
        privacy:  'This survey is open, so this applies to everyone who answers from now on. Answers already sent keep the choice made with them.',
        sharing:  'This survey is open and may already have answers. Sharing covers those answers too, not only new ones.'
    };

    /* ----------------------------------------------------------- networking */

    function post(action, fields) {
        var fd = new window.FormData();
        Object.keys(fields || {}).forEach(function (k) {
            var v = fields[k];
            fd.append(k, v === null || v === undefined ? '' : v);
        });
        return window.fetch(CFG.uir + 'SurveyAjax/' + action, {
            method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': CFG.csrf || '' }
        }).then(function (r) { return r.json(); });
    }

    function setState() {
        var node = $('svs-state');
        var what = (inflight || hasKeys(pending)) ? 'saving' : (hasKeys(failed) || hasKeys(held) ? 'error' : 'saved');
        if (!node) { return; }
        node.className = 'svs-state svs-state-' + what;
        node.textContent = what === 'saving' ? 'Saving…' : (what === 'error' ? 'Not saved' : (changed ? 'Saved' : ''));
    }

    function drain() {
        var list;
        setState();
        if (inflight || hasKeys(pending)) { return; }
        repaintStale();
        list = waiters;
        waiters = [];
        list.forEach(function (fn) { fn(); });
    }

    /** Does a section hold a refused value, which a redraw would lose? */
    function hasUnsaved(id) {
        return (id === 'basics' && hasKeys(held)) || Object.keys(failed).some(function (key) { return paneOfKey[key] === id; });
    }

    /** Redraw a section from the saved row, but never over a choice still on its way there. */
    function repaint(id) {
        stale[id] = true;
        repaintStale();
    }

    function repaintStale() {
        // Not under a press either: the control would be gone before its click lands.
        if (!host || ask || pressed || hasKeys(pending) || inflight) { return; }
        Object.keys(stale).forEach(function (id) {
            if (!hasUnsaved(id) && paint(id)) { delete stale[id]; }
        });
    }

    function whenIdle(fn) {
        waiters.push(fn);
        flush(false);
        drain();
    }

    function flush(keepalive) {
        Object.keys(pending).forEach(function (key) {
            window.clearTimeout(pending[key].timer);
            send(key, keepalive);
        });
    }

    function fail(key, node, msg, data) {
        if (data && data.csrf) {
            failed[key] = 'Your security token expired.';
            note('Your security token expired, so changes cannot be saved. <a href="" class="sv-notice-link" data-svs-reload>Reload the page</a> and try again.', 'error');
            return;
        }
        /* A refused switch goes back to what is stored, so nothing is left
           unsaved: the reason stays, "Not saved" does not. */
        if (node && node.type === 'checkbox' && node.hasAttribute('data-sv-field')) {
            node.checked = !node.checked;
        } else if (key === 'Scope') {
            if (node) { node.value = scopeKey(S); }
        } else if (key === 'ResultsShare' || key === 'ResultsShareTiming') {
            paint('privacy');
            node = el('[data-sv-field="' + key + '"]', $('svb-settings'));
        } else {
            failed[key] = msg;
        }
        if (node && document.contains(node)) { fieldError(node, msg); } else { note(esc(msg), 'error'); }
    }

    function send(key) {
        var p = pending[key], mine = visit, sid, keep = arguments[1], fd, fetchOpts;
        if (!p) { return; }
        delete pending[key];
        sid = p.fields.SurveyId;
        inflight++;
        setState();
        fd = new window.FormData();
        Object.keys(p.fields).forEach(function (k) { fd.append(k, p.fields[k]); });
        fetchOpts = { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': CFG.csrf || '' } };
        if (keep) { fetchOpts.keepalive = true; }
        window.fetch(CFG.uir + 'SurveyAjax/update', fetchOpts).then(function (r) { return r.json(); }).then(function (data) {
            inflight--;
            if (data && parseInt(data.status, 10) === 0) {
                if (mine === visit && host && parseInt(sid, 10) === host.surveyId) { saved(key, p, data.survey); }
            } else if (mine === visit) {
                fail(key, p.node, (data && data.error) || 'That change could not be saved.', data);
            }
            drain();
        })['catch'](function (err) {
            if (window.console) { window.console.error(err); }
            inflight = Math.max(0, inflight - 1);
            if (mine === visit) { fail(key, p.node, 'The ORK could not be reached, so this was not saved.', null); }
            drain();
        });
    }

    function saved(key, p, row) {
        changed = true;
        delete failed[key];
        if (p.node && !pending[key]) { fieldError(p.node, ''); }
        // Redrawn since: what is on screen may be the value before this one.
        if (p.pane && !document.contains(p.node)) { stale[p.pane] = true; }
        S = row || S;
        if (host.onSurvey) { host.onSurvey(S); }
        if (key === 'OpenAt' || key === 'CloseAt') { clearSync(p.node); }
        // The credit panel says whether the privacy question is on.
        if (key === 'DataGateEnabled') { paint('credit'); }
        if (key === 'Scope') {
            /* These sections read the scope: the kingdom list, the event list,
               the consent wording, the share options, credit. The first two are
               redrawn once nothing in them is being typed or is unsaved. */
            events = creditOn = null;
            eventsFailed = false;
            managerLabel = '';
            stale.audience = stale.privacy = true;
            paint('credit');
            loadLazies();
        }
        if (ASK_FIRST[key] === 'audience' || key === 'Scope') { loadPreflight(); }
        paintNav();
    }

    /** Queue one field. Repeated edits inside SAVE_MS go out as one request. */
    function save(key, fields, node) {
        var p = pending[key];
        if (p) { window.clearTimeout(p.timer); } else { p = pending[key] = { fields: { SurveyId: host.surveyId } }; }
        Object.keys(fields).forEach(function (k) { p.fields[k] = fields[k]; });
        p.node = node;
        p.pane = node.closest('.svs-pane') ? node.closest('.svs-pane').getAttribute('data-svs-pane') : p.pane;
        paneOfKey[key] = p.pane;
        p.timer = window.setTimeout(function () { send(key); }, SAVE_MS);
        setState();
    }

    var preSeq = 0;   // only the latest count may be shown

    function loadPreflight() {
        var mine = visit, seq = ++preSeq;
        post('preflight', { SurveyId: host.surveyId }).then(function (d) {
            if (mine !== visit || seq !== preSeq || !d || parseInt(d.status, 10) !== 0) { return; }
            pre = d;
            if (host.onPreflight) { host.onPreflight(d); }
            paintNav();
        })['catch'](function () { /* the summary just goes without a number */ });
    }

    /** The type word stands in for the name; only the kingdom list has to say so. */
    function noScopes() {
        scopesFailed = true;
        repaint('audience');
    }

    function loadLazies() {
        var mine = visit, sid = host.surveyId;
        post('scopes', { SurveyId: sid }).then(function (d) {
            if (mine !== visit) { return; }
            if (!d || parseInt(d.status, 10) !== 0) { noScopes(); return; }
            scopes = d.scopes || [];
            scopesFailed = false;
            managerLabel = String(d.manager_label || '').trim();
            repaint('audience');
            repaint('privacy');
        })['catch'](function () { if (mine === visit) { noScopes(); } });
        post('event_options', { SurveyId: sid }).then(function (d) {
            if (mine !== visit) { return; }
            eventsFailed = !d || parseInt(d.status, 10) !== 0;
            events = eventsFailed ? null : (d.events || []);
            fillEvents();
        })['catch'](function () {
            if (mine !== visit) { return; }
            eventsFailed = true;
            fillEvents();
        });
        if (window.SvCredit && S.scope_type !== 'ork') {
            window.SvCredit.status(sid, grantor()).then(function (c) {
                if (mine !== visit || !c) { return; }
                creditOn = !!(c.mine && c.mine.enabled);
                paintNav();
            });
        }
    }

    /* -------------------------------------------------------------- summary */

    function shortDate(ts) {
        return new Date(ts * 1000).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    }

    /**
     * The settings that decide who sees a survey and when, one short phrase
     * each: {section, icon, text, tip}. `extra` = {pre, creditOn}.
     */
    function facts(s, extra) {
        var p = (extra && extra.pre) || null;
        var now = Date.now() / 1000;
        var out = [], open = parseInt(s.open_ts, 10), close = parseInt(s.close_ts, 10), when;
        out.push({
            section: 'audience', icon: 'fa-users',
            text: p ? 'About ' + plural(p.audience, 'player', 'players') : 'Audience',
            tip: !p ? 'Who can take this survey'
                : p.audience_recent ? 'Players in scope who signed in during the past year. Anyone in scope can answer.'
                : 'Players who match the audience rules right now.'
        });
        when = isFinite(close) ? (close < now ? 'Closed ' : 'Closes ') + shortDate(close) : 'No closing date';
        if (isFinite(open) && open > now) { when = 'Opens ' + shortDate(open) + (isFinite(close) ? ', closes ' + shortDate(close) : ''); }
        out.push({ section: 'schedule', icon: 'fa-calendar-days', text: when, tip: isFinite(close) ? 'When this survey can be answered' : 'It stays open until you close it' });
        out.push({
            section: 'privacy', icon: 'fa-user-shield',
            text: truthy(s.data_gate_enabled) ? 'Privacy question on' : 'All answers anonymous',
            tip: truthy(s.data_gate_enabled) ? 'Respondents choose what is attached to their answers' : 'No names are recorded for anyone'
        });
        if (extra && extra.creditOn) {
            out.push({ section: 'credit', icon: 'fa-award', text: 'Bonus credit on', tip: 'Respondents who share their name earn a class credit' });
        }
        out.push({
            section: 'promotion', icon: 'fa-bullhorn', text: truthy(s.show_banner) ? 'Banner on' : 'Banner off',
            tip: truthy(s.show_banner) ? 'A strip at the top of every page tells players about it while it is open' : 'Players reach it from Available Surveys or your link'
        });
        return out;
    }

    /* ------------------------------------------------------------- sections */

    function basicsHtml() {
        return fieldRow(textInput({ id: 'svs-f-title', max: 200 }, S.title, 'data-sv-field="Title" aria-required="true"'), 'Title', null, 'svs-f-title') +
            fieldRow('<textarea class="sv-textarea" id="svb-f-desc" rows="3" maxlength="500" data-sv-field="Description">' +
                     esc(S.description || '') + '</textarea>',
                     'Short description', 'Plain text. Shown in lists, the Available Surveys widget and the banner.', 'svb-f-desc') +
            (creator ? '<p class="svb-hint">Created by ' + esc(creator) + '.</p>' : '') +
            '<p class="svb-hint">The welcome and thank-you screens are edited in the builder, above and below the questions.</p>';
    }

    function scopeKey(s) { return String(s.scope_type) + ':' + (parseInt(s.scope_id, 10) || 0); }

    /** The scope's real name once `scopes` has landed, its type word until then. */
    function scopeName(s) {
        var i;
        for (i = 0; i < (scopes || []).length; i++) {
            if (scopeKey(scopes[i]) === scopeKey(s)) { return scopes[i].name; }
        }
        if (String(s.scope_type) === 'park') { return 'Park'; }
        return String(s.scope_type) === 'ork' ? 'All of Amtgard' : 'Kingdom';
    }

    /* A select while the survey is a draft and its editor has somewhere else
       to put it; otherwise a chip. The options are the editor's own manageable
       scopes, and the current one stays listed even when it is not among them. */
    function scopeHtml() {
        var list = scopes || [], icon, opts;
        if (locked || String(S.status) !== 'draft' || list.length < 2) {
            icon = S.scope_type === 'park' ? 'fa-campground' : (S.scope_type === 'ork' ? 'fa-globe' : 'fa-crown');
            return '<div class="svb-field"><span class="svb-label">Scope</span>' +
                   '<span class="svb-scope-chip"><i class="fas ' + icon + '" aria-hidden="true"></i> ' + esc(scopeName(S)) + '</span>' +
                   (locked ? '<p class="svb-hint">Scope is fixed once a survey has opened. Clone it to run it elsewhere.</p>' : '') + '</div>';
        }
        opts = list.map(function (sc) { return [scopeKey(sc), sc.name]; });
        if (!opts.some(function (o) { return o[0] === scopeKey(S); })) { opts.unshift([scopeKey(S), scopeName(S)]); }
        return selectRow('Scope', opts, scopeKey(S), 'data-sv-field="Scope" id="svb-f-scope"', false,
                         'Who this survey is for, and whose officers manage it. It can change until the survey opens.');
    }

    function kingdomsHtml() {
        var list = (scopes || []).filter(function (x) { return x.scope_type === 'kingdom'; });
        var raw = S.audience_kingdom_ids, on = {}, html;
        if (typeof raw === 'string' && raw !== '') { try { raw = JSON.parse(raw); } catch (e) { raw = []; } }
        (Array.isArray(raw) ? raw : []).forEach(function (id) { on[parseInt(id, 10)] = true; });
        if (scopes === null && scopesFailed) { return '<p class="svb-hint" role="alert">The kingdom list could not be loaded. Close this window and open it again to choose kingdoms.</p>'; }
        if (scopes === null) { return '<p class="svb-hint">Loading kingdoms…</p>'; }
        html = '<fieldset class="svb-field svb-radios" id="svs-kingdoms"><legend class="svb-label">Kingdoms</legend><div class="svs-checklist">';
        list.forEach(function (k) {
            var id = parseInt(k.scope_id, 10);
            html += '<label class="svb-check"><input type="checkbox" data-svs-kingdom value="' + id + '"' + (on[id] ? ' checked' : '') + '>' +
                    '<span>' + esc(k.name) + '</span></label>';
        });
        return html + '</div><p class="svb-hint">Tick none to invite every kingdom.</p></fieldset>';
    }

    function eventOptions() {
        var cur  = parseInt(S.audience_event_calendardetail_id, 10) || 0, seen = false;
        var html = '<option value=""' + (cur ? '' : ' selected') + '>Any player in scope</option>';
        (events || []).forEach(function (ev) {
            var id = parseInt(ev.event_calendardetail_id, 10) || 0;
            if (!id) { return; }
            if (id === cur) { seen = true; }
            html += '<option value="' + id + '"' + (id === cur ? ' selected' : '') + '>' + esc(ev.label) + '</option>';
        });
        if (cur && !seen) {
            html += '<option value="' + cur + '" selected>' + (events || eventsFailed ? 'The saved event' : 'Loading events…') + '</option>';
        }
        return html;
    }

    function fillEvents() {
        var node = $('svb-f-event');
        if (!node || document.activeElement === node) { return; }
        node.innerHTML = eventOptions();
        node.disabled = events === null && !eventsFailed;
        fieldError(node, eventsFailed ? 'The event list could not load. Reload the page to choose an event.' : '', true);
    }

    function audienceHtml() {
        var where = S.scope_type === 'ork' ? 'anywhere' : 'in this ' + (S.scope_type === 'park' ? 'park' : 'kingdom');
        return scopeHtml() +
            (S.scope_type === 'ork' ? kingdomsHtml() : '') +
            /* The account flag is "not retired", not "has played lately". */
            checkRow('Exclude retired accounts', truthy(S.audience_active_only), 'data-sv-field="AudienceActiveOnly"', false,
                     'Leaves out accounts marked retired. It does not look at attendance; use the rule below for that.') +
            '<div class="svs-pair">' +
            fieldRow(textInput({ id: 'svb-f-recent', type: 'number', min: 0, hi: 120, step: 1 }, parseInt(S.audience_recent_months, 10) || 0,
                               'data-sv-field="AudienceRecentMonths" inputmode="numeric"'),
                     'Attended in the last … months', '0 = any. Otherwise a player needs a sign-in ' + where + ' within that many months (up to 120).', 'svb-f-recent') +
            fieldRow(textInput({ id: 'svb-f-tenure', type: 'number', min: 0, hi: 1200, step: 1 }, S.audience_min_tenure_months,
                               'data-sv-field="AudienceMinTenureMonths" inputmode="numeric"'),
                     'Minimum months played', '0 lets everyone in scope answer.', 'svb-f-tenure') +
            '</div>' +
            fieldRow('<select class="sv-select" id="svb-f-event" data-sv-field="AudienceEventCalendardetailId"' +
                     (events === null && !eventsFailed ? ' disabled' : '') + '>' + eventOptions() + '</select>',
                     'Attended an event',
                     S.scope_type === 'ork'
                         ? 'Only players signed in at this event can answer, wherever they play.'
                         : 'Only players signed in at this event can answer. That includes visitors from other parks and kingdoms, ' +
                           'who are otherwise outside this survey\'s scope.', 'svb-f-event');
    }

    function dateField(id, field, value, placeholder, ts) {
        return '<div class="svb-daterow">' +
               '<input type="text" class="sv-input svb-date" id="' + id + '" data-sv-field="' + field + '" autocomplete="off"' +
               (typeof ts === 'number' && isFinite(ts) ? ' data-ts="' + ts + '"' : '') +
               ' placeholder="' + esc(placeholder) + '" value="' + esc(value || '') + '">' +
               '<button type="button" class="svb-link svb-date-clear" data-svs-clear="' + field + '"' + (value ? '' : ' disabled') + '>' +
               '<i class="fas fa-xmark" aria-hidden="true"></i> Clear</button></div>';
    }

    function scheduleHtml() {
        return '<div class="svs-pair">' +
            fieldRow(dateField('svb-f-openat', 'OpenAt', S.open_at, 'No opening date set.', S.open_ts),
                     'Opens', 'A survey never opens by itself. This only stops it being taken early.', 'svb-f-openat') +
            fieldRow(dateField('svb-f-closeat', 'CloseAt', S.close_at, 'No closing date set.', S.close_ts),
                     'Closes', 'Responses stop at this time. Leave it empty to close the survey yourself.', 'svb-f-closeat') +
            '</div>';
    }

    /**
     * The three options exactly as the runner words them for this survey. A
     * scope name that already starts with "The" replaces the copy's own "The".
     */
    function consentOptions() {
        var name = scopes === null ? 'survey\'s' : scopeName(S);
        var full = S.scope_type === 'ork' ? CONSENT_COPY.fullOrk
            : managerLabel ? CONSENT_COPY.fullChain.replace('{managers}', managerLabel)
            : /^the\s/i.test(name) ? CONSENT_COPY.full.replace('The {scope}', name) : CONSENT_COPY.full.replace('{scope}', name);
        return [
            ['With my name', full],
            ['Kingdom and years played only', CONSENT_COPY.partial],
            ['Anonymous', truthy(S.allow_edit) ? CONSENT_COPY.anonEdit : CONSENT_COPY.anon]
        ];
    }

    function consentHtml() {
        return '<details class="svs-details"><summary>See exactly what respondents read</summary>' +
            '<div class="svb-consent-quote"><span class="svb-label">Before the first question</span>' +
            '<p class="svb-consent-lead">“' + esc(CONSENT_COPY.notice) + '”</p>' +
            '<span class="svb-label">At the end</span><p class="svb-consent-lead">' + esc(CONSENT_COPY.intro) + '</p><ul>' +
            consentOptions().map(function (o) { return '<li><strong>' + esc(o[0]) + '</strong> — ' + esc(o[1]) + '</li>'; }).join('') +
            '</ul><span class="svb-label svb-consent-credit-label">Shown when this survey gives the respondent a credit</span>' +
            '<p class="svb-consent-lead">' + esc(CONSENT_COPY.credit) + '</p>' +
            '<span class="svb-label svb-consent-credit-label">Shown otherwise (only respondents told about credits are ever given one)</span>' +
            '<p class="svb-consent-lead">' + esc(CONSENT_COPY.creditMaybe) + '</p></div></details>';
    }

    function privacyHtml() {
        var html = checkRow('Ask the privacy question before submitting', truthy(S.data_gate_enabled), 'data-sv-field="DataGateEnabled"', false,
                            'Respondents choose whether their name, or only their kingdom and years played, goes with their answers. Turn this off and every response is stored anonymously.') +
                   consentHtml();
        var down, one, each, share = S.results_share || 'none';
        if (S.scope_type !== 'ork' && S.scope_type !== 'kingdom') { return html; }
        down = S.scope_type === 'ork' ? 'kingdoms' : 'parks';
        one  = S.scope_type === 'ork' ? 'kingdom' : 'park';
        each = 'Each ' + one + ' sees its own players';
        return html +
            radioRow('Share results with ' + down, 'svb-results-share',
                     [['none', 'Don’t share'], ['scoped', each], ['all', 'Every ' + one + ' sees all results']],
                     share, 'data-sv-field="ResultsShare"',
                     'Shared ' + down + ' see charts and stats only, never names, individual responses or the spreadsheet.') +
            radioRow('When shared ' + down + ' see results', 'svb-results-timing',
                     [['ongoing', 'Ongoing, as results come in'], ['after_close', 'After close, 24 hours after the survey ends']],
                     S.results_share_timing || 'after_close', 'data-sv-field="ResultsShareTiming"' + (share === 'none' ? ' disabled' : ''),
                     'The survey ends when you close it or its closing date passes, whichever comes first. Ongoing shared results update in batches of at least 5 responses. Your own results are always live.');
    }

    /** The survey's owner acts for its own org; an ORK survey's owner only reads. */
    function grantor() {
        return S.scope_type === 'ork' ? '' : (S.scope_type === 'kingdom' ? 'Kingdom/' : 'Park/') + S.scope_id;
    }

    function creditHtml() {
        return '<p class="svb-hint svs-lead">Give respondents who choose “With my name” a bonus credit toward their class levels, dated the day they answer. ' +
               'It counts for levels only, not attendance or voting, and can be turned off later.</p><div id="svs-credit"></div>';
    }

    function mountCredit() {
        var box = $('svs-credit');
        if (!box || !window.SvCredit) { return; }
        window.SvCredit.mount(box, {
            surveyId: host.surveyId, grantor: grantor(), title: S.title,
            // A switch on its way counts as a save, so closing waits for it.
            onBusy: function (on) {
                inflight = Math.max(0, inflight + (on ? 1 : -1));
                if (on) { setState(); } else { drain(); }
            },
            onChange: function (on) {
                creditOn = !!on;
                changed = true;
                paintNav();
                if (host && host.onCredit) { host.onCredit(creditOn); }
            }
        });
    }

    function shareLink() { return (CFG.shareBase || '') + encodeURIComponent(String(S.slug || '')); }

    function previewLink(row) {
        return row && row.preview_token ? (CFG.previewBase || '') + encodeURIComponent(String(row.preview_token)) : '';
    }

    /**
     * Copy the survey's preview link, turning it on first if it is off. The
     * server is always asked: another manager may have replaced the link since
     * this page loaded. say(message, ok, link); onRow(row) with the survey row.
     */
    function copyPreviewLink(surveyId, say, onRow) {
        var link = '';
        var asked = post('preview_link', { SurveyId: surveyId, Action: 'on' }).then(function (d) {
            if (!d || parseInt(d.status, 10) !== 0 || !previewLink(d.survey)) {
                throw { said: (d && d.error) || 'The preview link could not be made.' };
            }
            if (onRow) { onRow(d.survey); }
            link = previewLink(d.survey);
            return link;
        });
        asked['catch'](function (e) {
            say((e && e.said) || 'The ORK could not be reached, so the link was not copied.', false, '');
        });
        copyLater(asked, function (msg, ok) { say(msg, ok, link); }, 'Preview link copied. Anyone logged in to the ORK can open it.');
    }

    function previewLinkHtml() {
        var link = previewLink(S);
        return '<div class="svb-field svs-previewlink">' +
            (link
                ? '<label class="svb-label" for="svb-f-preview">Preview link</label>' +
                  '<div class="svb-sharelink"><input type="text" class="sv-input" id="svb-f-preview" readonly value="' + esc(link) + '">' +
                  '<button type="button" class="sv-btn" id="svs-preview-copy" data-svs-preview="copy"><i class="fas fa-link" aria-hidden="true"></i> Copy</button></div>'
                : '<div class="svb-label">Preview link</div>' +
                  '<button type="button" class="sv-btn" id="svs-preview-on" data-svs-preview="on"><i class="fas fa-eye" aria-hidden="true"></i> Create a preview link</button>') +
            '<p class="svb-hint">For getting feedback, even on a draft. Anyone logged in to the ORK who has the link can look through the survey. ' +
            'Nothing they enter is saved, and they can\'t edit it or see results.</p>' +
            (link ? '<div class="svs-previewlink-more"><button type="button" class="sv-btn" id="svs-preview-replace" data-svs-preview="replace" data-tip="Makes a new link; the old one stops working">Replace link</button>' +
                    '<button type="button" class="sv-btn" id="svs-preview-off" data-svs-preview="off" data-tip="The link stops working for everyone who has it">Turn off</button></div>' : '') +
            '<p class="svb-hint" id="svs-preview-said" role="status"></p></div>';
    }

    /** The Copy button beside the link, which follows if another manager replaced it. */
    function copyShownPreviewLink() {
        var mine = visit;
        copyPreviewLink(host.surveyId, function (msg, ok, link) {
            if (mine !== visit) { return; }
            $('svs-preview-said').textContent = ok || !link ? msg : 'Press Ctrl+C to copy the link.';
            if (!ok && link) { $('svb-f-preview').focus(); $('svb-f-preview').select(); }
        }, function (row) {
            var moved = mine === visit && previewLink(row) !== previewLink(S);
            if (mine !== visit) { return; }
            S.preview_token = row.preview_token;
            if (host.onSurvey) { host.onSurvey(S); }
            if (moved) { paint('promotion'); }
        });
    }

    /** Create, replace or turn off the preview link from the Promotion section. */
    function setPreviewLink(action) {
        var mine = visit;
        function said(msg) { if ($('svs-preview-said')) { $('svs-preview-said').textContent = msg; } }
        els('[data-svs-preview]', $('svb-settings')).forEach(function (b) { b.disabled = true; });
        post('preview_link', { SurveyId: host.surveyId, Action: action }).then(function (d) {
            var ok = d && parseInt(d.status, 10) === 0, next;
            if (mine !== visit) { return; }
            if (ok) {
                S = d.survey || S;
                if (host.onSurvey) { host.onSurvey(S); }
            }
            paint('promotion');
            next = $(action === 'off' ? 'svs-preview-on' : 'svs-preview-copy') || $('svs-preview-on');
            if (next) { next.focus({ preventScroll: true }); }
            said(!ok ? ((d && d.error) || 'The preview link could not be changed.')
                : { on: 'The link is ready to copy.', replace: 'New link made. The old one no longer works.', off: 'Turned off. The link no longer works.' }[action]);
        })['catch'](function () {
            if (mine !== visit) { return; }
            paint('promotion');
            said('The ORK could not be reached, so nothing changed.');
        });
    }

    function promotionHtml() {
        return checkRow('Promote with a site banner', truthy(S.show_banner), 'data-sv-field="ShowBanner"', false,
                        'Shows a dismissible strip at the top of every page for everyone in scope, while the survey is open.') +
            fieldRow('<div class="svb-sharelink"><input type="text" class="sv-input" id="svb-f-share" readonly value="' + esc(shareLink()) + '">' +
                     '<button type="button" class="sv-btn" data-svs-copy><i class="fas fa-link" aria-hidden="true"></i> Copy</button></div>',
                     'Share link', null, 'svb-f-share') +
            '<p class="svb-hint" id="svs-copied" role="status"></p>' + previewLinkHtml();
    }

    function experienceHtml() {
        return checkRow('Show a progress bar', truthy(S.show_progress), 'data-sv-field="ShowProgress"', false) +
            checkRow('Let respondents resume a part-finished survey', truthy(S.allow_resume), 'data-sv-field="AllowResume"', false) +
            (editAvailable
                ? checkRow('Allow respondents to change their answers before the survey closes', truthy(S.allow_edit), 'data-sv-field="AllowEdit"', false,
                           'Responses can be reopened from the survey link until it closes. While open, the server keeps a private link from each response to its player, removed once the survey closes. If results are shared while the survey is open, an edit can change the shared totals by one person\'s answers. Responses sent before this was turned on can\'t be changed.')
                : checkRow('Allow respondents to change their answers before the survey closes', false, 'data-sv-field="AllowEdit" disabled', false,
                           'Not available on this ORK yet: its administrators need to set a survey edit secret (SURVEY_EDIT_SECRET) in the server configuration.')) +
            fieldRow('<div class="svb-color"><input type="color" class="svb-color-input" id="svb-f-accent" data-sv-field="AccentColor" value="' +
                     esc(S.accent_color || '#2c5282') + '"><button type="button" class="sv-btn" data-svs-accent>Use the ORK default</button></div>',
                     'Accent colour', null, 'svb-f-accent');
    }

    /* ------------------------------------------------------------- painting */

    function paneOf(id) { return el('.svs-pane[data-svs-pane="' + id + '"]', $('svb-settings')); }

    /** Draw one section; false when it was left alone because someone is typing in it. */
    function paint(id) {
        var pane = paneOf(id), def, focusSel, a = document.activeElement;
        if (!pane) { return true; }
        def = SECTIONS.filter(function (x) { return x.id === id; })[0];
        if (a && pane.contains(a) && (a.id || a.getAttribute('data-sv-field'))) {
            // Never repaint over text someone is typing.
            if (/^(TEXTAREA)$/.test(a.tagName) || (a.tagName === 'INPUT' && /^(text|number)$/.test(a.type) && !a.readOnly)) { return false; }
            focusSel = a.id ? '#' + a.id : '[data-sv-field="' + a.getAttribute('data-sv-field') + '"]';
        }
        if (id === 'schedule') { destroyPickers(); }
        el('.svs-pane-body', pane).innerHTML = def.html();
        if (id === 'schedule') { initPickers(); }
        if (id === 'audience') {
            if (window.SvScopePicker && $('svb-f-scope') && scopes && scopes.length) { window.SvScopePicker.attach($('svb-f-scope'), scopes); }
            if (eventsFailed) { fillEvents(); }
        }
        if (id === 'credit') { mountCredit(); }
        if (focusSel && el(focusSel, pane)) { el(focusSel, pane).focus({ preventScroll: true }); }
        return true;
    }

    function paintAll() {
        var box = $('svb-settings');
        box.innerHTML = SECTIONS.map(function (x) {
            return '<section class="svs-pane" data-svs-pane="' + x.id + '" aria-labelledby="svs-h-' + x.id + '"' + (x.id === section ? '' : ' hidden') + '>' +
                   '<div class="svs-pane-title" id="svs-h-' + x.id + '" role="heading" aria-level="3">' + esc(x.title) + '</div>' +
                   '<div class="svs-pane-body"></div></section>';
        }).join('');
        SECTIONS.forEach(function (x) { paint(x.id); });
        paintNav();
    }

    /** The section list, each with what it is set to now. */
    function paintNav() {
        var nav = $('svs-nav'), said = {}, hadFocus = nav.contains(document.activeElement);
        facts(S, { pre: pre, creditOn: creditOn }).forEach(function (f) { said[f.section] = f.text; });
        if (creditOn === false) { said.credit = 'Off'; }
        nav.innerHTML = SECTIONS.map(function (x) {
            return '<button type="button" class="svs-nav-item" data-svs-go="' + x.id + '"' + (x.id === section ? ' aria-current="true"' : '') + '>' +
                   '<i class="fas ' + x.icon + '" aria-hidden="true"></i><span class="svs-nav-text"><span class="svs-nav-title">' + esc(x.title) + '</span>' +
                   (said[x.id] ? '<span class="svs-nav-value">' + esc(said[x.id]) + '</span>' : '') + '</span></button>';
        }).join('');
        if (hadFocus) { el('[aria-current]', nav).focus({ preventScroll: true }); }
        $('svs-sub').textContent = S.title || 'Untitled survey';
    }

    function go(id) {
        var cur;
        section = id;
        els('.svs-pane', $('svb-settings')).forEach(function (p) { p.hidden = p.getAttribute('data-svs-pane') !== id; });
        els('.svs-nav-item', $('svs-nav')).forEach(function (b) {
            if (b.getAttribute('data-svs-go') === id) { b.setAttribute('aria-current', 'true'); cur = b; } else { b.removeAttribute('aria-current'); }
        });
        $('svb-settings').scrollTop = 0;
        if (cur && cur.scrollIntoView) { cur.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
    }

    /** A strip under the header: html is trusted markup built here. */
    function note(html, kind) {
        var n = $('svs-note');
        n.hidden = !html;
        n.className = 'svs-note' + (kind ? ' svs-note-' + kind : '');
        n.innerHTML = html || '';
    }

    /** A message under a field; `neutral` for a plain note rather than an error. */
    function fieldError(node, msg, neutral) {
        var box = node && node.closest ? node.closest('.svb-field') : null;
        var hint = box ? el('.svb-field-err', box) : null;
        if (!box) { return; }
        if (!msg) {
            if (hint) { hint.parentNode.removeChild(hint); }
            node.removeAttribute('aria-invalid');
            node.removeAttribute('aria-describedby');
            return;
        }
        if (!hint) {
            hint = document.createElement('span');
            hint.id = 'svs-err-' + (++errSeq);
            box.appendChild(hint);
        }
        hint.className = 'svb-field-err' + (neutral ? ' svb-field-note' : '');
        hint.textContent = msg;
        if (!neutral) { node.setAttribute('aria-invalid', 'true'); }
        node.setAttribute('aria-describedby', hint.id);
    }

    /* ----------------------------------------------------------------- dates */

    /* Flatpickr shows a readable twin over the real input. What is saved is
       the picked instant, never a viewer-local string. */
    function destroyPickers() {
        fps.forEach(function (fp) { try { fp.destroy(); } catch (e) { /* gone already */ } });
        fps = [];
    }

    function initPickers() {
        if (typeof window.flatpickr !== 'function') { return; }
        ['svb-f-openat', 'svb-f-closeat'].forEach(function (id) {
            var node = $(id), ts, fp;
            if (!node) { return; }
            ts = parseInt(node.getAttribute('data-ts') || '', 10);
            fp = window.flatpickr(node, {
                /* The instant, not the server's zone-less string, which
                   Flatpickr would read as the viewer's local time. */
                defaultDate: isFinite(ts) ? new Date(ts * 1000) : null,
                enableTime: true, dateFormat: 'Y-m-d H:i:S', altInput: true, altFormat: 'F j, Y \\a\\t h:i K',
                altInputClass: 'sv-input svb-date svb-date-alt', time_24hr: false, allowInput: false,
                /* The calendar hangs off <body>; the class is how the
                   stylesheet gives it 44px targets on touch. */
                onReady: function (d, str, inst) { if (inst.calendarContainer) { inst.calendarContainer.classList.add('svb-fp'); } },
                onChange: function (d, str, inst) { clearSync(inst.input); }
            });
            if (fp.altInput) { fp.altInput.placeholder = node.placeholder; }
            fps.push(fp);
        });
    }

    function dateValue(node) {
        var fp = node._flatpickr, d;
        if (!fp) { return node.value; }
        d = fp.selectedDates && fp.selectedDates[0];
        return d ? String(Math.floor(d.getTime() / 1000)) : '';
    }

    function clearSync(node) {
        var row = node && node.closest ? node.closest('.svb-daterow') : null;
        if (row) { el('.svb-date-clear', row).disabled = dateValue(node) === ''; }
    }

    /* ---------------------------------------------------------------- events */

    function askFirst(text, yesLabel, yes, no) {
        var bar = $('svs-ask');
        ask = { yes: yes, no: no, from: document.activeElement };
        // One question at a time: nothing else can be changed until it is answered.
        el('.svs-body', $('svs-panel')).inert = true;
        $('svs-ask-text').textContent = text;
        $('svs-ask-yes').textContent = yesLabel;
        bar.hidden = false;
        $('svs-ask-yes').focus();
    }

    function answer(ok) {
        var a = ask;
        if (!a) { return; }
        endAsk();
        if (a.from && document.contains(a.from)) { a.from.focus(); }
        if (ok) { a.yes(); } else if (a.no) { a.no(); }
        repaintStale();
    }

    function endAsk() {
        ask = null;
        $('svs-ask').hidden = true;
        el('.svs-body', $('svs-panel')).inert = false;
    }

    function onEdit(e) {
        var t = e.target, key, area, typed;
        if (!t.hasAttribute || !host) { return; }
        key = t.hasAttribute('data-svs-kingdom') ? 'AudienceKingdomIds' : t.getAttribute('data-sv-field');
        if (!key) { return; }
        typed = t.tagName === 'TEXTAREA' || (t.tagName === 'INPUT' && /^(text|number)$/.test(t.type) && !t.classList.contains('svb-date'));
        // Typed fields save on input, so their change event is a repeat of it.
        area = ASK_FIRST[key];
        if (area && String(S.status) === 'open' && !cleared[area]) {
            if (e.type !== 'change') { return; }   // ask about the finished edit, not each keystroke
            if (ask) { return; }
            askFirst(ASK_TEXT[area], 'Change it', function () {
                cleared[area] = true;
                commit(key, t);
            }, function () { paintBack(area); });
            return;
        }
        if (typed && e.type === 'change' && !area) { return; }
        commit(key, t);
    }

    function paintBack(area) {
        var a = document.activeElement;
        if (a && a.blur) { a.blur(); }
        paint(area === 'audience' ? 'audience' : 'privacy');
        el('[aria-current]', $('svs-nav')).focus();
    }

    function commit(key, t) {
        var fields = {}, v;
        if (key === 'AudienceKingdomIds') {
            fields[key] = JSON.stringify(els('[data-svs-kingdom]:checked', $('svb-settings')).map(function (c) { return parseInt(c.value, 10); }));
        } else if (key === 'Scope') {
            v = t.value.split(':');
            fields.ScopeType = v[0];
            fields.ScopeId = parseInt(v[1], 10) || 0;
        } else if (t.type === 'checkbox') {
            fields[key] = t.checked ? 1 : 0;
        } else if (key === 'OpenAt' || key === 'CloseAt') {
            fields[key] = dateValue(t);
        } else {
            fields[key] = t.value;
        }
        if (key === 'Title') {
            if (String(t.value).trim() === '') {
                // Never sent: a blank title is refused, and the last real one stands.
                held.Title = 'A survey needs a title. Type one to save.';
                fieldError(t, held.Title);
                setState();
                return;
            }
            if (held.Title) { delete held.Title; fieldError(t, ''); }
        }
        if (key === 'ResultsShare') {
            els('input[name="svb-results-timing"]', $('svb-settings')).forEach(function (r) { r.disabled = t.value === 'none'; });
        }
        save(key, fields, t);
    }

    function onClick(e) {
        var b = e.target.closest ? e.target.closest('button, a, [data-svs-reload]') : null, field, node;
        if (e.target === $('svs-modal')) { tryClose(); return; }
        if (!b) { return; }
        if (b.id === 'svs-close') { tryClose(); }
        else if (b.id === 'svs-ask-yes') { answer(true); }
        else if (b.id === 'svs-ask-no') { answer(false); }
        else if (b.hasAttribute('data-svs-go')) { go(b.getAttribute('data-svs-go')); }
        else if (b.hasAttribute('data-svs-reload')) { e.preventDefault(); failed = {}; held = {}; window.location.reload(); }
        else if (b.hasAttribute('data-svs-clear')) {
            field = b.getAttribute('data-svs-clear');
            node = el('.svb-date[data-sv-field="' + field + '"]', $('svb-settings'));
            // clear(false) skips onChange, so exactly one save goes out.
            if (node._flatpickr) { node._flatpickr.clear(false); } else { node.value = ''; }
            clearSync(node);
            commit(field, node);
        }
        else if (b.hasAttribute('data-svs-copy')) {
            copyText(shareLink(), function (msg, ok) {
                $('svs-copied').textContent = ok ? msg : 'Press Ctrl+C to copy the link.';
                if (!ok) { $('svb-f-share').focus(); $('svb-f-share').select(); }
            });
        }
        else if (b.getAttribute('data-svs-preview') === 'copy') {
            copyShownPreviewLink();
        }
        else if (b.hasAttribute('data-svs-preview')) { setPreviewLink(b.getAttribute('data-svs-preview')); }
        else if (b.hasAttribute('data-svs-accent')) {
            $('svb-f-accent').value = '#2c5282';
            save('AccentColor', { AccentColor: '' }, $('svb-f-accent'));
        }
    }

    function focusables() {
        return els('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), summary', $('svs-panel'))
            .filter(function (n) { return n.offsetParent !== null; });
    }

    function onKey(e) {
        var list, at = document.activeElement, i;
        if (!host) { return; }
        if (e.key === 'Escape' || e.key === 'Esc') {
            if (fps.some(function (fp) { return fp.isOpen; })) { fps.forEach(function (fp) { fp.close(); }); e.preventDefault(); e.stopPropagation(); return; }
            e.preventDefault();
            e.stopPropagation();
            if (ask) { answer(false); } else { tryClose(); }
            return;
        }
        if (e.key !== 'Tab' || (at && at.closest && at.closest('.flatpickr-calendar'))) { return; }
        list = focusables();
        i = list.indexOf(at);
        if (i === -1 || (e.shiftKey && i === 0) || (!e.shiftKey && i === list.length - 1)) {
            e.preventDefault();
            (e.shiftKey ? list[list.length - 1] : list[0]).focus();
        }
    }

    /* ---------------------------------------------------------- open / close */

    function dirty() { return hasKeys(pending) || inflight > 0 || hasKeys(failed) || hasKeys(held); }

    /** Close once everything has landed; ask first if something was refused. */
    function tryClose() {
        var at = document.activeElement;
        if (!host || ask) { return; }
        // A number still being typed is an edit too: leaving its box asks about it.
        if (at && at.blur && $('svb-settings').contains(at)) { at.blur(); }
        if (ask) { return; }
        whenIdle(function () {
            var bad = Object.keys(held).concat(Object.keys(failed));
            if (!host) { return; }
            if (!bad.length) { close(); return; }
            askFirst('One change was not saved: ' + (held[bad[0]] || failed[bad[0]]), 'Close without it', close, null);
        });
    }

    function close() {
        var h = host, did = changed;
        if (!h) { return; }
        visit++;
        host = null;
        failed = {};
        held = {};
        destroyPickers();
        if (window.SvCredit) { window.SvCredit.unmount(); }
        $('svs-modal').hidden = true;
        $('svb-settings').innerHTML = '';
        document.documentElement.classList.remove('svs-open');
        if (typeof opener === 'function') { opener = opener(); }
        if (opener && opener.focus && document.contains(opener)) { opener.focus(); }
        if (h.onClose) { h.onClose(did); }
    }

    function begin(data) {
        S = data.survey || {};
        locked = !!data.locked;
        editAvailable = data.edit_available !== false;
        creator = String(S.CreatorPersona || host.creator || '');
        note(String(S.status) === 'open'
            ? '<i class="fas fa-circle-info" aria-hidden="true"></i> This survey is open. Changes here apply as soon as they save.' : '');
        paintAll();
        setState();
        loadLazies();
        if (!pre) { loadPreflight(); }
    }

    function open(opts) {
        var m = $('svs-modal'), mine;
        if (!m || host) { return; }
        CFG = window.SvSettingsConfig || CFG;
        opener = opts.opener || document.activeElement;
        host = opts;
        host.surveyId = parseInt(opts.surveyId, 10) || 0;
        mine = ++visit;
        section = SECTIONS.some(function (x) { return x.id === opts.section; }) ? opts.section : 'basics';
        pre = opts.pre || null;
        scopes = events = creditOn = null;
        eventsFailed = scopesFailed = changed = pressed = false;
        managerLabel = '';
        cleared = {};
        stale = {};
        endAsk();
        note('');
        $('svs-sub').textContent = opts.title || '';
        $('svs-nav').innerHTML = '';
        $('svb-settings').innerHTML = '<p class="svb-hint">Loading…</p>';
        m.hidden = false;
        document.documentElement.classList.add('svs-open');
        $('svs-close').focus();
        if (opts.data) { begin(opts.data); return; }
        post('get', { SurveyId: host.surveyId }).then(function (d) {
            if (mine !== visit) { return; }
            if (!d || parseInt(d.status, 10) !== 0) {
                $('svb-settings').innerHTML = '';
                note(esc((d && d.error) || 'These settings could not be loaded.'), 'error');
                return;
            }
            begin(d);
        })['catch'](function () {
            if (mine !== visit) { return; }
            $('svb-settings').innerHTML = '';
            note('The ORK could not be reached. Close this and try again.', 'error');
        });
    }

    function wire() {
        var m = $('svs-modal');
        if (!m) { return; }
        m.addEventListener('click', onClick, false);
        $('svb-settings').addEventListener('input', onEdit, false);
        $('svb-settings').addEventListener('change', onEdit, false);
        // A section waiting for a box to be left is redrawn once it has been.
        $('svb-settings').addEventListener('focusout', function () { window.setTimeout(repaintStale, 50); }, false);
        m.addEventListener('pointerdown', function (e) { pressed = e.button === 0; }, true);
        // A context menu or a dropdown's own popup can swallow the pointerup, so
        // anything that shows the press is over counts. A text box's change and
        // blur do not: they fire in the middle of the press that leaves it.
        ['pointerup', 'pointercancel', 'click', 'contextmenu', 'keydown', 'change', 'blur'].forEach(function (type) {
            window.addEventListener(type, function (e) {
                if (!pressed || (type === 'keydown' && /^(Shift|Control|Alt|Meta)$/.test(e.key)) || (type === 'change' && e.target.tagName !== 'SELECT') || (type === 'blur' && e.target !== window)) { return; }
                pressed = false;
                window.setTimeout(repaintStale, 50);   // after the click this press makes
            }, true);
        });
        document.addEventListener('keydown', onKey, true);
        window.addEventListener('beforeunload', function (e) {
            var bad = dirty();
            if (hasKeys(pending)) { flush(true); }
            if (!bad) { return undefined; }
            e.preventDefault();
            e.returnValue = '';
            return '';
        }, false);
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden' && hasKeys(pending)) { flush(true); }
        }, false);
    }
    wire();

    window.SvSettings = { open: open, facts: facts, dirty: dirty, copyPreviewLink: copyPreviewLink, isOpen: function () { return !!host; } };
}(window, document));
