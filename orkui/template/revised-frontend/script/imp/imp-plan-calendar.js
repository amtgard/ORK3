/*
 * imp-plan-calendar.js: the Planner calendar page (ImpPlan_index.tpl;
 * planner-design §8.2, spec §5.7 PL-M1, PL-M4, PL-M5, PL-M12, PL-M15).
 *
 * Reads window.ImpConfig = {uir, csrf, scope, planner: {view, date, from, to,
 * rollup, canRollup, anchor, anchorPanel, promote, newItem, openItem, token,
 * isManager, uid, channels, itemUrl, tz, calendar, upNext, settings, people,
 * campaigns, filters, modules, channelsUrl, campaignsUrl, csvUrl, quiet,
 * feed}}. Guarded: does
 * nothing unless ImpConfig.planner carries `view` (the '' value means "pick":
 * List under 768px, Month otherwise).
 *
 * - Month: a 6×7 roving-tabindex role="grid" (arrows, Enter = day sheet,
 *   N = quick add, T = today, PageUp/PageDown = month). Up to three chips a
 *   day then "+N more"; event anchors as neutral bars split per cell; campaign
 *   bands as thin colored strips with a neutral outline; other modules'
 *   entries as dashed read-only chips; roll-up chips with a group pill and no
 *   menu; private chips as a grey "Private item". Under 600px the cells show
 *   status icons and the selected day's agenda sits below the grid.
 * - Week: seven columns (one, with Previous/Next day and a swipe, under
 *   768px), untimed chips first then by time, and a cadence hint per channel.
 * - List: a DataTable (bare class-name targets) with filters, row
 *   checkboxes and "Add to campaign"; rows become cards under 600px (CSS).
 * - Quick add (a day's "+", a click on its empty part, or N): an inline form
 *   inside the day; Enter saves a Draft (itemquick), Esc closes, "More…"
 *   opens the full item page.
 * - Chip menu (its button or Shift+F10): the allowed next statuses, Mark
 *   posted (no channels: the status; channels: the post-now kit), Move to…,
 *   Open, Duplicate to next week, and Delete for managers (behind the in-page
 *   confirm bar).
 * - Drag to move: month and week, fine pointer and ≥ 900px only; locked,
 *   roll-up and private chips never drag. The keyboard and phone path is
 *   Move to….
 * - The anchor sheet #imp-plan-anchor: the event's facts, Plan promotion (the
 *   suggest checklist, then suggestadd), "Shift N items", "Skip remaining
 *   items", "Add a cancellation notice".
 *   "Copy the plan from {date}" (PL-S4) fills the same checklist from the
 *   event's previous occurrence (suggest with previous).
 * - Up next: yours (with Past due and Mark posted · Move · Skip) and
 *   nobody's; for managers the sign-off queue #imp-plan-ok (PL-S7): OK, or
 *   Send back with a required note (itemok).
 * - Asks from the scopes above (#imp-plan-asks, PL-S1): Add to our plan
 *   (askadopt) or Dismiss (askdismiss, behind the confirm bar).
 * - Getting started (#imp-plan-onboarding, PL-S15): Put this away
 *   (onboardingdismiss).
 * - Cadence (#imp-plan-cadence, PL-S8, in the Up next rail) from the server's
 *   Cadence weeks; the
 *   Quiet groups panel (#imp-plan-quiet) shows with the roll-up.
 * - Print (window.print with the @media print rules; the printed heading
 *   names the group and the period) and CSV: a link to the server's
 *   ImpPlan/csv/{s} route for the period shown (formula-safe, with a BOM),
 *   carrying the list view's filters.
 * - The "this group's plan" calendar feed (#imp-plan-feed, PL-S6): turn on,
 *   copy, reset, turn off.
 * - View, date and roll-up live in the URL (history.pushState); popstate
 *   re-renders, so Back and shared links work. No native dialogs anywhere.
 *
 * All date math goes through ImpPlanCore; every request through ImpApi.
 */
(function (root) {
    'use strict';

    var doc = root.document;
    if (!doc) return;
    var C = root.ImpConfig || {};
    var P = C.planner;
    if (!P || typeof P !== 'object' || P.view === undefined) return;
    var Core = root.ImpPlanCore;
    var Api = root.ImpApi;
    if (!Core || !Api) return;
    var Shell = root.ImpShell;
    var calEl = doc.getElementById('imp-plan-cal');
    if (!calEl) return;

    Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });

    var A = 'ImpPlanAjax/';
    var TOKEN = String(P.token || C.scope || '');
    var ITEM_URL = String(P.itemUrl || '');
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    var DAYS_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var VIEWS = ['month', 'week', 'list'];
    var SWIPE_PX = 40;

    function mq(q) { return root.matchMedia ? root.matchMedia(q) : { matches: false, addEventListener: null }; }
    var mqPhone = mq('(max-width: 599px)');
    var mqNarrow = mq('(max-width: 767px)');
    var mqDrag = mq('(min-width: 900px) and (pointer: fine)');
    var mqRail = mq('(min-width: 1100px)');

    function $(id) { return doc.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || doc).querySelectorAll(sel)); }
    function closest(el, sel) { return el && el.closest ? el.closest(sel) : null; }
    function str(v) { return v == null ? '' : String(v); }
    function esc(s) {
        return str(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function own(o, k) { return o && Object.prototype.hasOwnProperty.call(o, k) ? o[k] : null; }
    function errText(e) { return (e && e.message) || 'Something went wrong. Please try again.'; }

    function viewerTz() {
        try {
            var z = Intl.DateTimeFormat().resolvedOptions().timeZone;
            if (z) return z;
        } catch (e) { /* fall through */ }
        return str(P.tz);
    }
    var TZ = viewerTz();

    function todayStr() { return Core.localDate(new Date()); }
    function monthEnd(s) { return Core.addDays(Core.monthStart(Core.addDays(Core.monthStart(s), 32)), -1); }
    function dayLabel(s) { return Core.fmtWhen(s, ''); }
    function longDay(s) {
        var p = Core.parseDate(s);
        return p ? DAYS_LONG[Core.weekdayOf(s)] + ', ' + MONTHS[p.m - 1] + ' ' + p.d : '';
    }
    function dateOf(dt) { return str(dt).slice(0, 10); }
    function timeOf(dt) { var m = /[ T](\d{2}:\d{2})/.exec(str(dt)); return m && m[1] !== '00:00' ? m[1] : ''; }
    function signed(n) { return (n > 0 ? '+' : '') + n; }
    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : (many || one + 's')); }
    function itemHref(id, token) {
        var base = ITEM_URL;
        if (token && token !== TOKEN && base.slice(-TOKEN.length) === TOKEN) base = base.slice(0, -TOKEN.length) + token;
        return base + '&id=' + encodeURIComponent(id);
    }
    function newHref(date) { return ITEM_URL + '&new=1' + (date ? '&date=' + encodeURIComponent(date) : ''); }
    function safeColor(c) { return /^#[0-9a-f]{6}$/i.test(str(c)) ? str(c) : ''; }

    // -------------------------------------------------------------------
    // State
    // -------------------------------------------------------------------

    var S = {
        view: VIEWS.indexOf(P.view) >= 0 ? P.view : (mqNarrow.matches ? 'list' : 'month'),
        date: Core.parseDate(P.date) ? P.date : todayStr(),
        rollup: !!P.rollup,
        group: '',
        cache: null,          // {from, to, rollup, data}
        list: null,           // {from, to, items}
        upNext: P.upNext || null,
        asks: (P.calendar && P.calendar.Asks) || [],
        filters: { status: '', type: '', channel: '', assignee: '', campaign: '' },
        checked: {},
        busy: false
    };
    if (P.filters && +P.filters.Campaign > 0) S.filters.campaign = String(P.filters.Campaign);
    if (P.filters && P.filters.Mine) S.filters.assignee = 'me';
    if (P.filters && P.filters.Type) S.filters.type = String(P.filters.Type);
    if (P.calendar && P.from && P.to) S.cache = { from: P.from, to: P.to, rollup: S.rollup, data: P.calendar };

    var channels = (P.channels || []).filter(function (c) { return c && c.Active !== false; });
    var campaigns = P.campaigns || [];
    var people = P.people || [];
    function campaignById(id) {
        for (var i = 0; i < campaigns.length; i++) if (+campaigns[i].CampaignId === +id) return campaigns[i];
        return null;
    }

    // -------------------------------------------------------------------
    // Messages and the confirm bar
    // -------------------------------------------------------------------

    var statusEl = $('imp-plan-status'), errorEl = $('imp-plan-error');
    var sayTimer = 0;
    function say(text) {
        if (errorEl) errorEl.hidden = true;
        if (!statusEl) return;
        statusEl.textContent = text;
        statusEl.hidden = !text;
        root.clearTimeout(sayTimer);
        if (text) sayTimer = root.setTimeout(function () { statusEl.hidden = true; }, 6000);
    }
    function fail(e) {
        if (statusEl) statusEl.hidden = true;
        if (!errorEl) return;
        errorEl.textContent = typeof e === 'string' ? e : errText(e);
        errorEl.hidden = false;
    }

    var confirmEl = $('imp-plan-confirm');
    var confirmResolve = null, confirmReturn = null;
    /** The in-page confirm bar: resolves true (yes) or false (no / Esc). */
    function confirmBar(text, yes, no, danger) {
        if (!confirmEl) return Promise.resolve(false);
        if (confirmResolve) confirmResolve(false);
        confirmReturn = doc.activeElement;
        $('imp-plan-confirm-text').textContent = text;
        var y = $('imp-plan-confirm-yes'), n = $('imp-plan-confirm-no');
        y.textContent = yes || 'Yes';
        n.textContent = no || 'Cancel';
        y.className = 'imp-btn impl-btn ' + (danger === false ? 'imp-btn-primary' : 'imp-btn-danger');
        confirmEl.hidden = false;
        if (confirmEl.scrollIntoView) confirmEl.scrollIntoView({ block: 'nearest' });
        y.focus();
        return new Promise(function (resolve) { confirmResolve = resolve; });
    }
    function settleConfirm(v) {
        if (!confirmResolve) return;
        var r = confirmResolve;
        confirmResolve = null;
        confirmEl.hidden = true;
        if (confirmReturn && confirmReturn.focus && doc.body.contains(confirmReturn)) confirmReturn.focus();
        r(v);
    }
    if (confirmEl) {
        $('imp-plan-confirm-yes').addEventListener('click', function () { settleConfirm(true); });
        $('imp-plan-confirm-no').addEventListener('click', function () { settleConfirm(false); });
        confirmEl.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); settleConfirm(false); } });
    }

    // -------------------------------------------------------------------
    // URL state (history.pushState; popstate re-renders)
    // -------------------------------------------------------------------

    var ONE_SHOT = ['new', 'item', 'event', 'detail', 'promote'];
    function withParams(href, set, drop) {
        var hashAt = href.indexOf('#');
        if (hashAt >= 0) href = href.slice(0, hashAt);
        var q = href.indexOf('?');
        var base = q >= 0 ? href.slice(0, q) : href;
        var parts = q >= 0 ? href.slice(q + 1).split('&') : [];
        var keys = Object.keys(set).concat(drop || []);
        parts = parts.filter(function (p) {
            var k = decodeURIComponent(p.split('=')[0] || '');
            return p !== '' && keys.indexOf(k) < 0;
        });
        Object.keys(set).forEach(function (k) {
            if (set[k] !== '' && set[k] != null) parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(set[k]));
        });
        return base + (parts.length ? '?' + parts.join('&') : '');
    }
    function stateUrl() {
        return withParams(root.location.href, { view: S.view, date: S.date, rollup: S.rollup ? '1' : '' }, ONE_SHOT);
    }
    function pushState() {
        if (!root.history || !root.history.pushState) return;
        try { root.history.pushState({ impPlan: 1 }, '', stateUrl()); } catch (e) { /* ignore */ }
    }
    function replaceState() {
        if (!root.history || !root.history.replaceState) return;
        try { root.history.replaceState({ impPlan: 1 }, '', stateUrl()); } catch (e) { /* ignore */ }
    }
    function readUrl() {
        var q = root.location.search || '', out = {};
        q.replace(/^\?/, '').split('&').forEach(function (p) {
            if (!p) return;
            var i = p.indexOf('=');
            var k = decodeURIComponent(i < 0 ? p : p.slice(0, i));
            out[k] = decodeURIComponent((i < 0 ? '' : p.slice(i + 1)).replace(/\+/g, ' '));
        });
        return out;
    }
    root.addEventListener('popstate', function () {
        var q = readUrl();
        S.view = VIEWS.indexOf(q.view) >= 0 ? q.view : (mqNarrow.matches ? 'list' : 'month');
        if (Core.parseDate(q.date)) S.date = q.date;
        var r = P.canRollup && q.rollup === '1';
        if (r && needsRollupPage()) { root.location.reload(); return; }
        if (r !== S.rollup) { S.rollup = r; S.cache = null; S.list = null; syncRollup(); }
        closeAll();
        load();
    });

    // -------------------------------------------------------------------
    // Ranges and data
    // -------------------------------------------------------------------

    function range() {
        if (S.view === 'week') {
            var d = Core.weekDays(S.date);
            return { from: d[0], to: d[6] };
        }
        if (S.view === 'list') return { from: Core.monthStart(S.date), to: monthEnd(S.date) };
        var g = Core.monthGrid(S.date);
        return { from: g.from, to: g.to };
    }
    function covers(c, r) { return c && c.rollup === S.rollup && c.from <= r.from && c.to >= r.to; }

    function fetchCalendar(r) {
        if (covers(S.cache, r)) return Promise.resolve(S.cache.data);
        return Api.post(A + 'calendar', { scope: TOKEN, from: r.from, to: r.to, rollup: S.rollup }).then(function (res) {
            S.cache = { from: r.from, to: r.to, rollup: S.rollup, data: res.calendar || {} };
            if (Array.isArray(S.cache.data.Asks)) S.asks = S.cache.data.Asks;
            return S.cache.data;
        });
    }
    function fetchList(r) {
        if (S.list && S.list.from === r.from && S.list.to === r.to) return Promise.resolve(S.list.items);
        return Api.post(A + 'list', { scope: TOKEN, from: r.from, to: r.to }).then(function (res) {
            S.list = { from: r.from, to: r.to, items: res.items || [], truncated: !!res.truncated };
            return S.list.items;
        });
    }

    var loadSeq = 0;
    function load() {
        var seq = ++loadSeq;
        var r = range();
        calEl.setAttribute('aria-busy', 'true');
        var jobs = [S.view === 'list' && !S.rollup ? Promise.resolve(null) : fetchCalendar(r)];
        if (S.view === 'list') jobs.push(fetchList(r));
        return Promise.all(jobs).then(function () {
            if (seq !== loadSeq) return;
            render();
        }, function (e) {
            if (seq !== loadSeq) return;
            calEl.setAttribute('aria-busy', 'false');
            syncToolbar();
            calEl.innerHTML = '<p class="impl-note">The plan couldn’t be loaded. <button type="button" class="imp-btn imp-btn-secondary impl-btn" data-act="retry">Try again</button></p>';
            fail(e);
        });
    }
    function refresh() {
        S.cache = null;
        S.list = null;
        refreshUpNext();
        return load();
    }

    function calData() { return (S.cache && S.cache.data) || {}; }
    /** This scope's chips (the group filter can hide them) plus the roll-up chips of the chosen group. */
    function visibleChips() {
        var d = calData(), out = [];
        if (!S.group) out = (d.Items || []).slice();
        if (S.rollup) {
            (d.Rollup || []).forEach(function (c) {
                if (!S.group || c.Token === S.group) out.push(markRollup(c));
            });
        }
        return out;
    }
    function markRollup(c) {
        var o = {};
        Object.keys(c).forEach(function (k) { o[k] = c[k]; });
        o._rollup = true;
        return o;
    }

    // -------------------------------------------------------------------
    // Chips
    // -------------------------------------------------------------------

    function typeIcon(c) {
        var plats = c.Platforms || [];
        if (c.Type === 'social' && plats.length) {
            var pl = own(Core.PLATFORMS, plats[0]);
            if (pl) return pl.icon;
        }
        var t = own(Core.TYPES, c.Type);
        return t ? t.icon : 'fas fa-thumbtack';
    }
    function statusBits(key) {
        var st = own(Core.STATUS, key);
        return st ? { label: st.label, icon: st.icon } : { label: key, icon: 'fas fa-circle' };
    }
    function statusHtml(key, small) {
        var b = statusBits(key);
        return '<span class="impl-status impl-status-' + esc(key) + (small ? ' impl-status-sm' : '') + '">'
            + '<i class="' + esc(b.icon) + '" aria-hidden="true"></i><span>' + esc(b.label) + '</span></span>';
    }
    function pastDueHtml() {
        return '<span class="impl-pastdue"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i><span>Past due</span></span>';
    }
    function isLocked(c) { return c.Status === 'posted' || c.Status === 'done'; }
    function isPrivateStub(c) { return c.Private && c.Title == null; }
    function canDrag(c) { return mqDrag.matches && !c._rollup && !isPrivateStub(c) && !isLocked(c) && (S.view === 'month' || S.view === 'week'); }
    function chipById(id) {
        var all = visibleChips().concat((S.list && S.list.items) || [], (anchor && anchor.panel && anchor.panel.Items) || []);
        for (var i = 0; i < all.length; i++) if (+all[i].ItemId === +id) return all[i];
        var up = S.upNext || {};
        ['Yours', 'Nobody', 'AwaitingOk'].forEach(function (k) {
            (up[k] || []).forEach(function (c) { if (+c.ItemId === +id) all.push(c); });
        });
        for (var j = 0; j < all.length; j++) if (+all[j].ItemId === +id) return all[j];
        return null;
    }

    /** The key under the calendar: what each icon and color stands for. */
    (function () {
        var box = $('imp-plan-key-body');
        if (!box) return;
        var row = function (mark, words) { return '<li><span class="impl-key-mark">' + mark + '</span><span>' + words + '</span></li>'; };
        var glyph = function (cls) { return '<i class="' + esc(cls) + '" aria-hidden="true"></i>'; };
        box.innerHTML = '<h3 class="impl-up-h">On the calendar</h3><ul class="impl-key-list">'
            + row(glyph('fas fa-tree'), '<strong>Park day.</strong> Tap it to write a post about it.')
            + row(glyph('fas fa-calendar'), '<strong>Event.</strong> Tap it to see what’s planned for it, or to plan its promotion.')
            + row('<span class="impl-band is-first is-last"></span>', '<strong>Campaign.</strong> The colored bar runs from its first day to its last.')
            + Object.keys(Core.TYPES).map(function (k) { return row(glyph(Core.TYPES[k].icon), esc(Core.TYPES[k].label)); }).join('')
            + '</ul><h3 class="impl-up-h">Status</h3><ul class="impl-key-list">'
            + Object.keys(Core.STATUS).map(function (k) { return row(statusHtml(k, true), esc(Core.STATUS_HINT[k])); }).join('')
            + row(pastDueHtml(), 'Its day or time has gone by. Mark it posted or done, change its date, or mark it Skipped.')
            + '</ul>';
    }());

    /** One chip; `full` draws it roomy (day sheet, agenda, week column). */
    function chipHtml(c, full) {
        if (isPrivateStub(c)) {
            return '<li class="impl-chip impl-chip-private"><span class="impl-chip-main"><i class="fas fa-lock" aria-hidden="true"></i>'
                + '<span class="impl-chip-title">Private item</span>'
                + (c._rollup && c.ScopeName ? '<span class="impl-pill">' + esc(c.ScopeName) + '</span>' : '') + '</span></li>';
        }
        var lab = Core.chipLabel(c);
        var cls = 'impl-chip impl-status-' + esc(c.Status) + (c.PastDue ? ' is-pastdue' : '') + (c._rollup ? ' is-rollup' : '')
            + (full ? ' is-full' : '');
        var drag = canDrag(c);
        var tip = lab.tip + (c._rollup && c.ScopeName ? ' · ' + c.ScopeName : '');
        var h = '<li class="' + cls + '" data-item="' + (+c.ItemId) + '" data-date="' + esc(c.Date) + '"' + (drag ? ' draggable="true"' : '') + '>'
            + '<a class="impl-chip-main" href="' + esc(itemHref(c.ItemId, c.Token)) + '" tabindex="' + (full ? '0' : '-1') + '" data-tip="' + esc(tip) + '">'
            + '<span class="impl-chip-line"><i class="' + esc(typeIcon(c)) + ' impl-chip-type" aria-hidden="true"></i>'
            + '<span class="impl-chip-title">' + esc(lab.title) + '</span></span>'
            + '<span class="impl-chip-line impl-chip-meta"><span class="impl-chip-time">' + esc(lab.time) + '</span>' + statusHtml(c.Status, true) + (c.PastDue ? pastDueHtml() : '')
            + (c._rollup && c.ScopeName ? '<span class="impl-pill">' + esc(c.ScopeName) + '</span>' : '')
            + (full && c.AssigneePersona ? '<span class="impl-chip-who"><i class="fas fa-user" aria-hidden="true"></i>' + esc(c.AssigneePersona) + '</span>' : '')
            + '</span></a>';
        if (!c._rollup) {
            h += '<button type="button" class="impl-chip-menu-btn" data-act="menu" data-item="' + (+c.ItemId) + '" aria-haspopup="menu"'
                + ' aria-label="Actions for ' + esc(lab.title) + '" tabindex="' + (full ? '0' : '-1') + '"><i class="fas fa-ellipsis-vertical" aria-hidden="true"></i></button>';
        }
        return h + '</li>';
    }
    function externalHtml(x, full) {
        var icon = /^fa[srb]? /.test(str(x.Icon)) ? x.Icon : 'fas ' + (x.Icon || 'fa-link');
        var tip = [x.Title, x.Time ? Core.fmtWhen(x.Date, x.Time).split(' · ')[1] : ''].filter(Boolean).join(' · ');
        var inner = '<i class="' + esc(icon) + '" aria-hidden="true"></i><span class="impl-chip-title">' + esc(x.Title) + '</span>';
        return '<li class="impl-chip impl-chip-ext' + (full ? ' is-full' : '') + '">'
            + (x.Url ? '<a class="impl-chip-main" href="' + esc(x.Url) + '" data-imp-guard tabindex="' + (full ? '0' : '-1') + '" data-tip="' + esc(tip) + '">' + inner + '</a>'
                : '<span class="impl-chip-main" data-tip="' + esc(tip) + '">' + inner + '</span>')
            + '</li>';
    }

    // -------------------------------------------------------------------
    // Per-day indexes (anchors, bands, park days, externals)
    // -------------------------------------------------------------------

    function eventById(id) {
        var ev = calData().Events || [];
        for (var i = 0; i < ev.length; i++) if (+ev[i].DetailId === +id) return ev[i];
        return null;
    }
    /** {date: [seg]} with each segment's stacking row, start/end flags. */
    function segIndex(barList, weeks, idKey, lookup) {
        var byDay = {}, rows = {};
        (barList || []).forEach(function (b) {
            var wk = weeks[b.week];
            if (!wk) return;
            for (var c = b.startCol; c < b.startCol + b.span; c++) {
                var d = wk[c] && wk[c].date;
                if (!d) continue;
                (byDay[d] = byDay[d] || []).push({
                    row: b.row, id: b[idKey], obj: lookup(b[idKey]),
                    first: c === b.startCol, last: c === b.startCol + b.span - 1,
                    clipStart: c === b.startCol && b.clipStart, clipEnd: c === b.startCol + b.span - 1 && b.clipEnd
                });
                rows[b.week] = Math.max(rows[b.week] == null ? -1 : rows[b.week], b.row);
            }
        });
        return { byDay: byDay, rows: rows };
    }
    function byDate(list, key) {
        var out = {};
        (list || []).forEach(function (x) { var d = dateOf(x[key]); (out[d] = out[d] || []).push(x); });
        return out;
    }

    function anchorSegHtml(seg, showLabel) {
        if (!seg) return '<span class="impl-anchor-gap" aria-hidden="true"></span>';
        var ev = seg.obj || {};
        var label = ev.Name || 'Event';
        var draft = ev.Draft ? ' · Draft — not public yet' : '';
        var cls = 'impl-anchor' + (seg.first ? ' is-first' : '') + (seg.last ? ' is-last' : '') + (ev.Draft ? ' is-draft' : '')
            + (ev.Source === 'kingdom' || ev.Source === 'child' ? ' is-' + ev.Source : '') + (ev.Moved ? ' is-moved' : '');
        var tip = label + draft + (ev.SourceName ? ' · ' + ev.SourceName : '') + (ev.Linked ? ' · ' + plural(+ev.Linked, 'item') + ' planned' : '');
        return '<button type="button" class="' + cls + '" data-act="anchor" data-detail="' + (+seg.id) + '" tabindex="-1" data-tip="' + esc(tip) + '"'
            + ' aria-label="' + esc(label + draft) + '">'
            + (showLabel ? '<i class="fas fa-calendar" aria-hidden="true"></i><span>' + esc(label) + '</span>' : '<span class="rp-sr-only">' + esc(label) + '</span>')
            + '</button>';
    }
    function bandSegHtml(seg, label) {
        if (!seg) return '<span class="impl-band-gap" aria-hidden="true"></span>';
        var b = seg.obj || {};
        var col = safeColor(b.Color);
        return '<span class="impl-band' + (seg.first ? ' is-first' : '') + (seg.last ? ' is-last' : '') + '" role="img"'
            + (col ? ' style="--impl-band:' + col + '"' : '') + ' aria-label="Campaign: ' + esc(b.Name) + '" data-tip="Campaign: ' + esc(b.Name) + '">'
            + (label ? '<span class="impl-band-name" aria-hidden="true">' + esc(b.Name) + '</span>' : '') + '</span>';
    }
    function rowsHtml(segs, maxRow, fn, labelAlways) {
        if (maxRow == null || maxRow < 0) return '';
        var byRow = {};
        (segs || []).forEach(function (s) { byRow[s.row] = s; });
        var h = '';
        for (var r = 0; r <= maxRow; r++) h += fn(byRow[r] || null, byRow[r] ? (labelAlways || byRow[r].first) : false);
        return h;
    }
    function parkDayHtml(pd) {
        var label = 'Park day' + (pd.Purpose && pd.Purpose !== 'Park day' ? ' · ' + pd.Purpose : '');
        return '<button type="button" class="impl-parkday" data-act="parkday" data-parkday="' + (+pd.ParkdayId) + '" data-date="' + esc(dateOf(pd.Date)) + '" aria-label="' + esc(label + ', ' + dayLabel(dateOf(pd.Date)) + ': post about it') + '" data-tip="' + esc(label + (pd.Time ? ' · ' + Core.fmtWhen(pd.Date, pd.Time).split(' · ')[1] : '')) + '">'
            + '<i class="fas fa-tree" aria-hidden="true"></i><span>' + esc(label) + '</span></button>';
    }

    // -------------------------------------------------------------------
    // Month view
    // -------------------------------------------------------------------

    function dayAria(date, n) {
        return longDay(date) + (date === todayStr() ? ', today' : '') + ', ' + (n ? plural(n, 'item') : 'nothing planned');
    }

    function renderMonth() {
        var grid = Core.monthGrid(S.date);
        var d = calData();
        var chips = visibleChips();
        var placed = Core.placeChips(chips, S.group ? [] : (d.Events || []), S.group ? [] : (d.Bands || []), grid);
        var bandsById = {};
        (d.Bands || []).forEach(function (b) { bandsById[b.CampaignId] = b; });
        var ev = segIndex(placed.eventBars, grid.weeks, 'detailId', eventById);
        var bd = segIndex(placed.bandBars, grid.weeks, 'campaignId', function (id) { return bandsById[id]; });
        var parks = byDate(S.group ? [] : d.ParkDays, 'Date');
        var ext = byDate(S.group ? [] : d.External, 'Date');
        var counts = {};
        chips.forEach(function (c) { var k = dateOf(c.Date); counts[k] = (counts[k] || 0) + 1; });
        var today = todayStr();

        var h = '<div class="impl-month" role="grid" aria-label="' + esc(MONTHS[Core.parseDate(S.date).m - 1] + ' ' + Core.parseDate(S.date).y) + '" aria-readonly="false">'
            + '<div class="impl-dow" role="row">';
        for (var i = 0; i < 7; i++) {
            var dn = DAYS[(Core.WEEK_START + i) % 7];
            h += '<span role="columnheader" class="impl-dow-cell"><abbr data-tip="' + esc(DAYS_LONG[(Core.WEEK_START + i) % 7]) + '">' + esc(dn) + '</abbr></span>';
        }
        h += '</div>';
        grid.weeks.forEach(function (week, w) {
            h += '<div class="impl-week" role="row">';
            week.forEach(function (cell, col) {
                var date = cell.date, slot = placed.byDay[date] || { chips: [], more: 0 };
                var n = counts[date] || 0;
                var sel = date === S.date;
                h += '<div role="gridcell" class="impl-day' + (cell.inMonth ? '' : ' is-out') + (date === today ? ' is-today' : '')
                    + (sel ? ' is-sel' : '') + (col >= 5 ? ' is-end' : '') + '" data-date="' + date + '" tabindex="' + (sel ? '0' : '-1') + '"'
                    + ' aria-selected="' + (sel ? 'true' : 'false') + '" aria-label="' + esc(dayAria(date, n)) + '">'
                    + '<div class="impl-day-head"><span class="impl-day-num" aria-hidden="true">' + Core.parseDate(date).d + '</span>'
                    + (n ? '<span class="impl-dots" aria-hidden="true">' + slot.chips.map(function (c) {
                        return '<i class="' + esc(statusBits(c.Status).icon) + ' impl-dot impl-status-' + esc(c.Status) + '"></i>';
                    }).join('') + (slot.more ? '<span class="impl-dot-more">+' + slot.more + '</span>' : '') + '</span>' : '')
                    + '<button type="button" class="impl-add" data-act="quick" data-date="' + date + '" tabindex="-1" aria-label="Add an item on ' + esc(dayLabel(date)) + '" data-tip="Add an item">'
                    + '<i class="fas fa-plus" aria-hidden="true"></i></button></div>';
                h += '<div class="impl-bands">' + rowsHtml(bd.byDay[date], bd.rows[w], bandSegHtml) + '</div>';
                h += '<div class="impl-anchors">' + rowsHtml(ev.byDay[date], ev.rows[w], function (seg, label) {
                    return anchorSegHtml(seg, label || (seg && col === 0));
                }) + '</div>';
                (parks[date] || []).forEach(function (pd) { h += parkDayHtml(pd); });
                h += '<ul class="impl-chips">' + slot.chips.map(function (c) { return chipHtml(c, false); }).join('')
                    + (ext[date] || []).slice(0, 2).map(function (x) { return externalHtml(x, false); }).join('') + '</ul>';
                var hiddenExt = Math.max(0, (ext[date] || []).length - 2);
                if (slot.more || hiddenExt) {
                    h += '<button type="button" class="impl-more" data-act="day" data-date="' + date + '" tabindex="-1">+' + (slot.more + hiddenExt) + ' more</button>';
                }
                h += '</div>';
            });
            h += '</div>';
        });
        h += '</div>';
        calEl.innerHTML = h;
        renderAgenda();
    }

    // -------------------------------------------------------------------
    // Week view
    // -------------------------------------------------------------------

    function renderWeek() {
        var days = Core.weekDays(S.date);
        if (days.indexOf(S.date) < 0) S.date = days[0];
        var d = calData();
        var chips = visibleChips();
        var byDay = byDate(chips, 'Date');
        var parks = byDate(S.group ? [] : d.ParkDays, 'Date');
        var ext = byDate(S.group ? [] : d.External, 'Date');
        var evs = S.group ? [] : (d.Events || []);
        var bands = S.group ? [] : (d.Bands || []);
        var today = todayStr();
        var h = '<div class="impl-weekview" role="grid" aria-label="Week of ' + esc(dayLabel(days[0])) + '">'
            + '<div class="impl-dayswitch"><button type="button" class="imp-btn imp-btn-secondary impl-btn" data-act="prevday"><i class="fas fa-chevron-left" aria-hidden="true"></i><span>Previous day</span></button>'
            + '<strong class="impl-dayswitch-label">' + esc(longDay(S.date)) + '</strong>'
            + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-act="nextday"><span>Next day</span><i class="fas fa-chevron-right" aria-hidden="true"></i></button></div>'
            + '<div class="impl-wcols" role="row">';
        days.forEach(function (date) {
            var list = Core.sortChips(byDay[date] || []);
            var sel = date === S.date;
            var dayEvents = evs.filter(function (e) { return dateOf(e.Start) <= date && dateOf(e.End || e.Start) >= date; });
            var dayBands = bands.filter(function (b) { return b.StartDate <= date && b.EndDate >= date; });
            h += '<div role="gridcell" class="impl-wday' + (sel ? ' is-sel' : '') + (date === today ? ' is-today' : '') + '" data-date="' + date + '"'
                + ' tabindex="' + (sel ? '0' : '-1') + '" aria-selected="' + (sel ? 'true' : 'false') + '" aria-label="' + esc(dayAria(date, list.length)) + '">'
                + '<div class="impl-day-head"><span class="impl-wday-name">' + esc(DAYS[Core.weekdayOf(date)]) + ' <span class="impl-day-num">' + Core.parseDate(date).d + '</span></span>'
                + '<button type="button" class="impl-add" data-act="quick" data-date="' + date + '" tabindex="-1" aria-label="Add an item on ' + esc(dayLabel(date)) + '" data-tip="Add an item">'
                + '<i class="fas fa-plus" aria-hidden="true"></i></button></div>'
                + '<div class="impl-bands">' + dayBands.map(function (b) { return bandSegHtml({ obj: b, first: b.StartDate === date, last: b.EndDate === date }, true); }).join('') + '</div>'
                + '<div class="impl-anchors">' + dayEvents.map(function (e) {
                    return anchorSegHtml({ obj: e, id: e.DetailId, first: true, last: true }, true);
                }).join('') + '</div>';
            (parks[date] || []).forEach(function (pd) { h += parkDayHtml(pd); });
            h += '<ul class="impl-chips">' + list.map(function (c) { return chipHtml(c, true); }).join('')
                + (ext[date] || []).map(function (x) { return externalHtml(x, true); }).join('') + '</ul>';
            if (!list.length && !(ext[date] || []).length) h += '<p class="impl-wday-empty">Nothing planned.</p>';
            h += '</div>';
        });
        h += '</div></div>';
        calEl.innerHTML = h;
    }

    /**
     * The posting rhythm (PL-S8), in the Up next rail, from the server's
     * Cadence weeks (a channel planned under its weekly target). Week view:
     * the shown week, one row per channel ("Instagram  1 of 3"). Month view:
     * this week's rows, then the weeks still to come in a "Later weeks"
     * disclosure. This scope's own channels only, so it hides while a group is
     * chosen.
     */
    function cadenceRows(list) {
        return '<ul class="impl-cad-list">' + list.map(function (w) {
            return '<li><span class="impl-cad-name">' + esc(w.Name) + '</span><span class="impl-cad-n">' + (+w.Planned) + ' of ' + (+w.Target) + ' wanted</span></li>';
        }).join('') + '</ul>';
    }
    function renderCadence() {
        var el = $('imp-plan-cadence');
        if (!el) return;
        var weeks = calData().Cadence || [];
        var h = '';
        if (!S.group && weeks.length) {
            var thisWeek = Core.weekStart(todayStr());
            if (S.view === 'week') {
                var first = Core.weekDays(S.date)[0];
                var shown = weeks.filter(function (w) { return w.WeekStart === first; });
                if (shown.length) {
                    h = '<h3 class="impl-up-h">Posts planned'
                        + (first === thisWeek ? ' this week' : ', week of ' + esc(Core.fmtWhen(first, '').replace(/^\w+, /, ''))) + '</h3>'
                        + cadenceRows(shown);
                }
            } else if (S.view === 'month') {
                var ms = Core.monthStart(S.date), me = monthEnd(S.date), byWeek = {}, order = [];
                weeks.forEach(function (w) {
                    var end = Core.addDays(w.WeekStart, 6);
                    if (end < ms || w.WeekStart > me || w.WeekStart < thisWeek) return;
                    if (!byWeek[w.WeekStart]) { byWeek[w.WeekStart] = []; order.push(w.WeekStart); }
                    byWeek[w.WeekStart].push(w);
                });
                order.sort();
                var later = order.filter(function (ws) { return ws !== thisWeek; });
                if (byWeek[thisWeek]) h += '<h3 class="impl-up-h">Posts planned this week</h3>' + cadenceRows(byWeek[thisWeek]);
                else if (later.length) h += '<h3 class="impl-up-h">Posts planned</h3>';
                if (later.length) {
                    h += '<details class="impl-cad-more"><summary>Later weeks (' + later.length + ')</summary>'
                        + later.map(function (ws) {
                            return '<p class="impl-cad-week">Week of ' + esc(Core.fmtWhen(ws, '').replace(/^\w+, /, '')) + '</p>' + cadenceRows(byWeek[ws]);
                        }).join('') + '</details>';
                }
            }
        }
        // Keep a later-weeks disclosure open across a re-render the reader chose to open.
        var wasOpen = !!el.querySelector('.impl-cad-more[open]');
        el.innerHTML = h;
        if (wasOpen && el.querySelector('.impl-cad-more')) el.querySelector('.impl-cad-more').open = true;
        el.hidden = !h;
    }

    // -------------------------------------------------------------------
    // List view (DataTables)
    // -------------------------------------------------------------------

    var dt = null;
    function listRows() {
        var rows = [];
        if (!S.group) rows = ((S.list && S.list.items) || []).slice();
        if (S.rollup) {
            var r = range();
            ((calData().Rollup) || []).forEach(function (c) {
                if ((!S.group || c.Token === S.group) && dateOf(c.Date) >= r.from && dateOf(c.Date) <= r.to) rows.push(markRollup(c));
            });
        }
        var f = S.filters, uid = +P.uid;
        return rows.filter(function (c) {
            if (isPrivateStub(c)) return !f.status && !f.type && !f.channel && !f.assignee && !f.campaign;
            if (f.status && c.Status !== f.status) return false;
            if (f.type && c.Type !== f.type) return false;
            if (f.channel && (c.ChannelNames || []).indexOf(f.channel) < 0) return false;
            if (f.assignee === 'me' && +c.AssigneeId !== uid) return false;
            if (f.assignee === 'none' && +c.AssigneeId > 0) return false;
            if (f.assignee && f.assignee !== 'me' && f.assignee !== 'none' && +c.AssigneeId !== +f.assignee) return false;
            if (f.campaign && +c.CampaignId !== +f.campaign) return false;
            return true;
        });
    }
    function campaignName(c) {
        if (c.CampaignName) return c.CampaignName;
        var k = campaignById(c.CampaignId);
        return k && !c._rollup ? k.Name : '';
    }
    function eventName(c) {
        if (c.EventName) return c.EventName;
        var e = c.EventDetailId ? eventById(c.EventDetailId) : null;
        return e ? e.Name : '';
    }
    /** A cell that truncates on screen: the clipped text sits in a span so the cell's own data-tip tooltip is not cut off. */
    function clipCell(cls, label, text) {
        text = String(text || '');
        return '<td class="' + cls + '" data-label="' + label + '"' + (text ? ' data-tip="' + esc(text) + '"' : '') + '>'
            + (text ? '<span class="impl-clip">' + esc(text) + '</span>' : '') + '</td>';
    }
    var listEventCol = -1;
    /** Hide the Event column while no row in view has an event. */
    function syncEventCol() {
        if (!dt || listEventCol < 0) return;
        var has = dt.rows({ search: 'applied' }).data().toArray().some(function (r) {
            return String(r[listEventCol] || '').replace(/<[^>]*>/g, '').trim() !== '';
        });
        var col = dt.column(listEventCol);
        if (col.visible() !== has) col.visible(has, false);
    }
    function renderList() {
        if (dt) { try { dt.destroy(); } catch (e) { /* ignore */ } dt = null; }
        var rows = listRows();
        var showGroup = S.rollup;
        var h = '<div class="impl-listwrap"><table class="impl-table display' + (showGroup ? ' impl-table-grp' : '') + '" id="imp-plan-table"><thead><tr>'
            + '<th class="impl-col-sel"><span class="rp-sr-only">Select</span></th><th class="impl-col-when">When</th><th class="impl-col-title">Title</th>'
            + '<th class="impl-col-type">Type</th><th class="impl-col-ch">Channels</th><th class="impl-col-status">Status</th>'
            + '<th class="impl-col-who">Assigned to</th><th class="impl-col-camp">Campaign</th><th class="impl-col-event">Event</th>'
            + (showGroup ? '<th class="impl-col-group">Group</th>' : '')
            + '<th class="impl-col-act"><span class="rp-sr-only">Actions</span></th></tr></thead><tbody>';
        rows.forEach(function (c) {
            if (isPrivateStub(c)) {
                h += '<tr class="is-private"><td class="impl-col-sel"></td><td class="impl-col-when" data-label="When" data-order="' + esc(c.Date) + '">' + esc(dayLabel(c.Date)) + '</td>'
                    + '<td class="impl-col-title" data-label="Title"><i class="fas fa-lock" aria-hidden="true"></i> Private item</td>'
                    + '<td class="impl-col-type"></td><td class="impl-col-ch"></td><td class="impl-col-status"></td><td class="impl-col-who"></td><td class="impl-col-camp"></td><td class="impl-col-event"></td>'
                    + (showGroup ? clipCell('impl-col-group', 'Group', c.ScopeName) : '')
                    + '<td class="impl-col-act"></td></tr>';
                return;
            }
            var t = own(Core.TYPES, c.Type);
            var when = Core.fmtWhen(c.Date, c.HasTime ? c.Time : '');
            h += '<tr data-item="' + (+c.ItemId) + '"' + (c._rollup ? ' class="is-rollup"' : '') + '>'
                + '<td class="impl-col-sel">' + (c._rollup ? '' : '<input type="checkbox" class="impl-sel" data-item="' + (+c.ItemId) + '"'
                    + (S.checked[c.ItemId] ? ' checked' : '') + ' aria-label="Select ' + esc(c.Title) + '">') + '</td>'
                + '<td class="impl-col-when" data-label="When" data-order="' + esc(c.Date + ' ' + (c.HasTime ? c.Time : '')) + '">' + esc(when)
                + (c.PastDue ? ' ' + pastDueHtml() : '') + '</td>'
                + '<td class="impl-col-title" data-label="Title"><i class="' + esc(typeIcon(c)) + ' impl-col-ticon" data-tip="' + esc(t ? t.label : c.Type) + '" aria-hidden="true"></i>'
                + '<span class="rp-sr-only">' + esc(t ? t.label : c.Type) + '</span> <a href="' + esc(itemHref(c.ItemId, c.Token)) + '">' + esc(c.Title) + '</a></td>'
                + '<td class="impl-col-type" data-label="Type"><i class="' + esc(typeIcon(c)) + '" aria-hidden="true"></i> ' + esc(t ? t.label : c.Type) + '</td>'
                + clipCell('impl-col-ch', 'Channels', (c.ChannelNames || []).join(', '))
                + '<td class="impl-col-status" data-label="Status" data-order="' + esc(c.Status) + '">' + statusHtml(c.Status) + '</td>'
                + clipCell('impl-col-who', 'Assigned to', c.AssigneePersona || '')
                + clipCell('impl-col-camp', 'Campaign', campaignName(c))
                + clipCell('impl-col-event', 'Event', eventName(c))
                + (showGroup ? clipCell('impl-col-group', 'Group', c.ScopeName) : '')
                + '<td class="impl-col-act">' + (c._rollup ? '' : '<button type="button" class="impl-chip-menu-btn" data-act="menu" data-item="' + (+c.ItemId) + '" aria-haspopup="menu" data-tip="Actions" aria-label="Actions for ' + esc(c.Title) + '"><i class="fas fa-ellipsis-vertical" aria-hidden="true"></i></button>') + '</td>'
                + '</tr>';
        });
        h += '</tbody></table></div>';
        calEl.innerHTML = h;
        var jq = root.jQuery;
        if (jq && jq.fn && jq.fn.DataTable && rows.length) {
            dt = jq('#imp-plan-table').DataTable({
                paging: rows.length > 50,
                pageLength: 50,
                info: rows.length > 50,
                searching: true,
                responsive: false,
                autoWidth: false,
                order: [[1, 'asc']],
                dom: 'tip',
                language: { emptyTable: 'Nothing planned for this month.', zeroRecords: 'Nothing matches.' },
                columnDefs: [
                    { targets: ['impl-col-sel', 'impl-col-act'], orderable: false, searchable: false },
                    { targets: 'impl-col-status', searchable: true }
                ]
            });
            var fs = $('imp-plan-f-search');
            if (fs && fs.value) dt.search(fs.value).draw();
            listEventCol = dt.column('.impl-col-event').index('column');
            syncEventCol();
        } else if (!rows.length) {
            calEl.querySelector('tbody').innerHTML = '<tr><td colspan="' + (showGroup ? 11 : 10) + '" class="impl-table-empty">Nothing matches this month.</td></tr>';
        }
        syncBulk();
    }

    function fillSelect(el, opts, value) {
        if (!el) return;
        el.innerHTML = opts.map(function (o) {
            return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(value) ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
        }).join('');
    }
    function renderFilters() {
        var box = $('imp-plan-filters');
        if (!box) return;
        box.hidden = S.view !== 'list';
        if (S.view !== 'list') return;
        var st = [['', 'Any status']];
        Object.keys(Core.STATUS).forEach(function (k) { st.push([k, Core.STATUS[k].label]); });
        fillSelect($('imp-plan-f-status'), st, S.filters.status);
        var ty = [['', 'Any type']];
        Object.keys(Core.TYPES).forEach(function (k) { ty.push([k, Core.TYPES[k].label]); });
        fillSelect($('imp-plan-f-type'), ty, S.filters.type);
        fillSelect($('imp-plan-f-channel'), [['', 'Any channel']].concat(channels.map(function (c) { return [c.Name, c.Name]; })), S.filters.channel);
        var who = [['', 'Anyone'], ['me', 'Me'], ['none', 'No one yet']];
        people.forEach(function (p) { if (+p.MundaneId !== +P.uid) who.push([String(p.MundaneId), p.Persona]); });
        fillSelect($('imp-plan-f-assignee'), who, S.filters.assignee);
        fillSelect($('imp-plan-f-campaign'), [['', 'Any campaign']].concat(campaigns.map(function (c) { return [String(c.CampaignId), c.Name]; })), S.filters.campaign);
        fillSelect($('imp-plan-bulk-campaign'), campaigns.map(function (c) { return [String(c.CampaignId), c.Name]; }), '');
    }
    [['imp-plan-f-status', 'status'], ['imp-plan-f-type', 'type'], ['imp-plan-f-channel', 'channel'],
        ['imp-plan-f-assignee', 'assignee'], ['imp-plan-f-campaign', 'campaign']].forEach(function (pair) {
        var el = $(pair[0]);
        if (!el) return;
        el.addEventListener('change', function () { S.filters[pair[1]] = el.value; renderList(); syncCsv(); });
    });
    // Phones: the filters wait behind one button.
    var filterBtn = $('imp-plan-f-toggle');
    if (filterBtn) {
        filterBtn.addEventListener('click', function () {
            var on = filterBtn.getAttribute('aria-expanded') !== 'true';
            filterBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
            $('imp-plan-filters').classList.toggle('is-open', on);
        });
    }
    var listSearch = $('imp-plan-f-search');
    if (listSearch) {
        var onListSearch = function () { if (dt) { dt.search(listSearch.value).draw(); syncEventCol(); } };
        listSearch.addEventListener('input', onListSearch);
        listSearch.addEventListener('search', onListSearch);
    }
    function checkedIds() { return Object.keys(S.checked).filter(function (k) { return S.checked[k]; }).map(Number); }
    function syncBulk() {
        var box = $('imp-plan-bulk');
        if (!box) return;
        var n = checkedIds().length;
        box.hidden = !(n > 0 && campaigns.length);
        $('imp-plan-bulk-n').textContent = n ? plural(n, 'item') + ' selected' : '';
    }
    calEl.addEventListener('change', function (e) {
        var cb = closest(e.target, '.impl-sel');
        if (!cb) return;
        S.checked[cb.getAttribute('data-item')] = cb.checked;
        syncBulk();
    });
    var bulkGo = $('imp-plan-bulk-go');
    if (bulkGo) {
        bulkGo.addEventListener('click', function () {
            var ids = checkedIds(), cid = $('imp-plan-bulk-campaign').value, camp = campaignById(cid);
            if (!ids.length || !camp) return;
            bulkGo.disabled = true;
            Api.post(A + 'itembulkcampaign', { scope: TOKEN, item_ids: ids, campaign_id: cid }).then(function (r) {
                S.checked = {};
                say('Added ' + plural(+r.changed || 0, 'item') + ' to ' + camp.Name + '.');
                return refresh();
            }, fail).then(function () { bulkGo.disabled = false; });
        });
    }

    // -------------------------------------------------------------------
    // Agenda (phone month) and the day sheet
    // -------------------------------------------------------------------

    function dayContentHtml(date) {
        var d = calData();
        var chips = Core.sortChips(visibleChips().filter(function (c) { return dateOf(c.Date) === date; }));
        var evs = S.group ? [] : (d.Events || []).filter(function (e) { return dateOf(e.Start) <= date && dateOf(e.End || e.Start) >= date; });
        var ext = S.group ? [] : (d.External || []).filter(function (x) { return dateOf(x.Date) === date; });
        var parks = S.group ? [] : (d.ParkDays || []).filter(function (x) { return dateOf(x.Date) === date; });
        var h = '';
        if (evs.length) {
            h += '<div class="impl-anchors impl-anchors-list">' + evs.map(function (e) {
                return anchorSegHtml({ obj: e, id: e.DetailId, first: true, last: true }, true).replace('tabindex="-1"', 'tabindex="0"');
            }).join('') + '</div>';
        }
        parks.forEach(function (pd) { h += parkDayHtml(pd); });
        h += chips.length || ext.length
            ? '<ul class="impl-chips">' + chips.map(function (c) { return chipHtml(c, true); }).join('') + ext.map(function (x) { return externalHtml(x, true); }).join('') + '</ul>'
            : '<p class="impl-wday-empty">Nothing planned.</p>';
        h += '<div class="impl-actions"><button type="button" class="imp-btn imp-btn-secondary impl-btn" data-act="quick" data-date="' + date + '">'
            + '<i class="fas fa-plus" aria-hidden="true"></i><span>Add an item</span></button></div>';
        return h;
    }
    function renderAgenda() {
        var el = $('imp-plan-agenda');
        if (!el) return;
        if (S.view !== 'month') { el.innerHTML = ''; el.hidden = true; return; }
        el.hidden = false;
        el.innerHTML = '<h3 class="impl-agenda-title">' + esc(longDay(S.date)) + '</h3><div class="impl-agenda-body" data-date="' + S.date + '">' + dayContentHtml(S.date) + '</div>';
    }

    var sheetReturn = null;
    /** Close every popup (menu, quick add, sheets) without moving focus. */
    function closeAll() {
        closeMenu(false);
        closeQuick(false);
        qa('.impl-sheet').forEach(function (s) { s.hidden = true; });
        sheetReturn = null;
    }
    function openSheet(el, from) {
        qa('.impl-sheet').forEach(function (s) { if (s !== el) s.hidden = true; });
        sheetReturn = from || doc.activeElement;
        el.hidden = false;
        var h = el.querySelector('.impl-sheet-close');
        if (h) h.focus();
    }
    function closeSheet(el) {
        if (!el || el.hidden) return;
        el.hidden = true;
        if (sheetReturn && sheetReturn.focus && doc.body.contains(sheetReturn)) sheetReturn.focus();
        sheetReturn = null;
    }
    function openDay(date, from) {
        var el = $('imp-plan-day');
        if (!el) return;
        $('imp-plan-day-title').textContent = longDay(date);
        $('imp-plan-day-body').innerHTML = '<div data-date="' + date + '">' + dayContentHtml(date) + '</div>';
        openSheet(el, from);
    }

    // -------------------------------------------------------------------
    // Render
    // -------------------------------------------------------------------

    function periodLabel() {
        var p = Core.parseDate(S.date);
        if (S.view === 'week') {
            var d = Core.weekDays(S.date), a = Core.parseDate(d[0]), b = Core.parseDate(d[6]);
            return MONTHS_SHORT[a.m - 1] + ' ' + a.d + ' – ' + (a.m === b.m ? '' : MONTHS_SHORT[b.m - 1] + ' ') + b.d + ', ' + b.y;
        }
        return MONTHS[p.m - 1] + ' ' + p.y;
    }

    function renderEmpty() {
        var el = $('imp-plan-empty');
        if (!el) return;
        var r = range(), ms = Core.monthStart(S.date), me = monthEnd(S.date);
        var mine = S.view === 'list' ? ((S.list && S.list.items) || []) : ((calData().Items) || []).filter(function (c) {
            var d = dateOf(c.Date);
            return d >= (S.view === 'week' ? r.from : ms) && d <= (S.view === 'week' ? r.to : me);
        });
        if (mine.length || S.group) { el.hidden = true; el.innerHTML = ''; return; }
        var today = todayStr();
        var next = ((calData().Events) || []).filter(function (e) { return !(+e.Linked) && dateOf(e.Start) >= today && !e.Draft; })[0];
        var name = S.view === 'week' ? 'this week' : MONTHS[Core.parseDate(S.date).m - 1];
        el.innerHTML = '<p><i class="fas fa-calendar-xmark" aria-hidden="true"></i> Nothing planned for ' + esc(name) + '.</p><div class="impl-actions">'
            + '<a class="imp-btn imp-btn-primary impl-btn" href="' + esc(newHref(S.date >= today ? S.date : today)) + '"><i class="fas fa-plus" aria-hidden="true"></i><span>Add an item</span></a>'
            + (next ? '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-act="promote" data-detail="' + (+next.DetailId) + '">'
                + '<i class="fas fa-bullhorn" aria-hidden="true"></i><span>Plan promotion for an upcoming event</span></button>' : '')
            + '</div>';
        el.hidden = false;
    }

    function syncToolbar() {
        qa('.impl-view').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-view') === S.view ? 'true' : 'false'); });
        var lab = $('imp-plan-label');
        if (lab) lab.textContent = periodLabel();
        var unit = S.view === 'week' ? 'week' : 'month';
        $('imp-plan-prev').setAttribute('aria-label', 'Previous ' + unit);
        $('imp-plan-prev').setAttribute('data-tip', 'Previous ' + unit);
        $('imp-plan-next').setAttribute('aria-label', 'Next ' + unit);
        $('imp-plan-next').setAttribute('data-tip', 'Next ' + unit);
        var add = $('imp-plan-add');
        if (add) add.setAttribute('href', newHref(S.date));
        var root2 = $('impl-root');
        if (root2) root2.setAttribute('data-view', S.view);
        syncGroups();
        syncCsv();
        syncPrintHead();
    }
    /** The period a download or print covers: the week shown, else the month (not the grid's spill-over days). */
    function shownPeriod() {
        if (S.view === 'week') { var d = Core.weekDays(S.date); return { from: d[0], to: d[6] }; }
        return { from: Core.monthStart(S.date), to: monthEnd(S.date) };
    }
    /** CSV is the server's route (formula-safe cells, BOM): the shown period, plus the list view's filters. */
    function syncCsv() {
        var a = $('imp-plan-csv');
        if (!a || !P.csvUrl) return;
        var r = shownPeriod(), f = S.filters;
        var href = String(P.csvUrl) + '&from=' + encodeURIComponent(r.from) + '&to=' + encodeURIComponent(r.to);
        if (S.view === 'list') {
            if (f.status) href += '&status=' + encodeURIComponent(f.status);
            if (f.type) href += '&type=' + encodeURIComponent(f.type);
            if (f.channel) {
                var ch = channels.filter(function (c) { return c.Name === f.channel; })[0];
                if (ch) href += '&channel_id=' + (+ch.ChannelId);
            }
            // The server's assignee_id: -1 = me, 0 = nobody yet.
            if (f.assignee) href += '&assignee_id=' + (f.assignee === 'me' ? -1 : f.assignee === 'none' ? 0 : (+f.assignee || 0));
            if (f.campaign) href += '&campaign_id=' + (+f.campaign || 0);
        }
        a.setAttribute('href', href);
    }
    /** The printed page's heading: the group, the period and the chosen roll-up group. */
    function syncPrintHead() {
        var el = $('imp-plan-print-head');
        if (!el) return;
        var bits = [];
        if (C.scopeName) bits.push(String(C.scopeName));
        bits.push('Marketing plan');
        bits.push(periodLabel());
        if (S.group) {
            var sel = $('imp-plan-group'), opt = sel && sel.options[sel.selectedIndex];
            bits.push(opt ? opt.text : S.group);
        }
        el.textContent = bits.join(' · ');
    }
    /**
     * A page served without the roll-up carries no quiet groups (P.quiet null,
     * no #imp-plan-quiet). One served with it but still without them was
     * refused, so it never reloads in a loop.
     */
    function needsRollupPage() { return P.quiet == null && !P.rollup && !$('imp-plan-quiet'); }
    function syncRollup() {
        var cb = $('imp-plan-rollup');
        if (cb) cb.checked = S.rollup;
        var w = $('imp-plan-group-wrap');
        if (w) w.hidden = !S.rollup;
        if (!S.rollup) S.group = '';
        // Quiet groups (PL-S8) belong to the roll-up; the server sends them with a roll-up page.
        var q = $('imp-plan-quiet');
        if (q) q.hidden = !S.rollup;
    }
    function syncGroups() {
        var sel = $('imp-plan-group');
        if (!sel || !S.rollup) return;
        var seen = {}, opts = [['', 'Every group']];
        ((calData().Rollup) || []).forEach(function (c) {
            if (c.Token && !seen[c.Token]) { seen[c.Token] = 1; opts.push([c.Token, c.ScopeName || c.Token]); }
        });
        if (S.group && !seen[S.group]) opts.push([S.group, S.group]);
        fillSelect(sel, opts, S.group);
    }

    function render() {
        calEl.setAttribute('aria-busy', 'false');
        closeMenu();
        closeQuick(false);
        if (S.view !== 'list' && dt) { try { dt.destroy(); } catch (e) { /* ignore */ } dt = null; }
        syncToolbar();
        renderFilters();
        if (S.view === 'month') renderMonth();
        else if (S.view === 'week') renderWeek();
        else renderList();
        renderCadence();
        renderAsks();
        if (S.view !== 'month') renderAgenda();
        renderEmpty();
        var tr = $('imp-plan-truncated');
        if (tr) tr.hidden = !((S.view === 'list' && S.list && S.list.truncated) || (S.view !== 'list' && calData().Truncated));
    }

    // -------------------------------------------------------------------
    // Navigation
    // -------------------------------------------------------------------

    function setDate(date, push) {
        if (!Core.parseDate(date)) return;
        S.date = date;
        if (push !== false) pushState();
        load();
    }
    function step(dir) {
        if (S.view === 'week') { setDate(Core.addDays(S.date, 7 * dir)); return; }
        var ms = Core.monthStart(S.date);
        var target = dir < 0 ? Core.monthStart(Core.addDays(ms, -1)) : Core.monthStart(Core.addDays(ms, 32));
        var today = todayStr();
        setDate(Core.monthStart(today) === target ? today : target);
    }
    $('imp-plan-prev').addEventListener('click', function () { step(-1); });
    $('imp-plan-next').addEventListener('click', function () { step(1); });
    $('imp-plan-today').addEventListener('click', function () { setDate(todayStr()); });
    qa('.impl-view').forEach(function (b) {
        b.addEventListener('click', function () {
            var v = b.getAttribute('data-view');
            if (v === S.view) return;
            S.view = v;
            pushState();
            load();
        });
    });
    var rollupCb = $('imp-plan-rollup');
    if (rollupCb) {
        rollupCb.addEventListener('change', function () {
            S.rollup = rollupCb.checked;
            // Quiet groups (PL-S8) come only with a roll-up page: a page loaded
            // without the roll-up has none, so load the roll-up page itself.
            if (S.rollup && needsRollupPage()) { root.location.assign(stateUrl()); return; }
            S.cache = null;
            syncRollup();
            pushState();
            load();
        });
    }
    var groupSel = $('imp-plan-group');
    if (groupSel) groupSel.addEventListener('change', function () { S.group = groupSel.value; render(); });
    // Print (PL-S13): the browser's own print, shaped by imp-plan.css's @media print rules.
    $('imp-plan-print').addEventListener('click', function () { syncPrintHead(); root.print(); });

    // -------------------------------------------------------------------
    // Keyboard: the roving-tabindex grid
    // -------------------------------------------------------------------

    function focusDay(date) {
        var cell = calEl.querySelector('[role="gridcell"][data-date="' + date + '"]');
        if (!cell) return false;
        qa('[role="gridcell"]', calEl).forEach(function (c) {
            var on = c === cell;
            c.tabIndex = on ? 0 : -1;
            c.setAttribute('aria-selected', on ? 'true' : 'false');
            c.classList.toggle('is-sel', on);
        });
        cell.focus();
        return true;
    }
    function moveFocus(date) {
        var prevDate = S.date;
        S.date = date;
        if (focusDay(date) && Core.monthStart(prevDate) === Core.monthStart(date) && S.view === 'month') {
            replaceState();
            syncToolbar();
            renderAgenda();
            return;
        }
        if (S.view === 'week' && Core.weekStart(prevDate) === Core.weekStart(date)) {
            replaceState();
            render();
            focusDay(date);
            return;
        }
        pushState();
        load().then(function () { focusDay(date); });
    }
    calEl.addEventListener('keydown', function (e) {
        var t = e.target;
        if (S.view === 'list') {
            // Shift+F10 on a row's link, checkbox or kebab opens the same item menu as the kebab.
            if (e.key === 'F10' && e.shiftKey) {
                var row = closest(t, 'tr[data-item]');
                if (row && !row.classList.contains('is-rollup')) {
                    e.preventDefault();
                    openMenu(row.getAttribute('data-item'), row.querySelector('.impl-chip-menu-btn') || t);
                }
            }
            return;
        }
        if (e.key === 'F10' && e.shiftKey) {
            var chip = closest(t, '.impl-chip[data-item]');
            // Roll-up chips belong to another group's plan: no menu, as with the mouse.
            if (chip && !chip.classList.contains('is-rollup')) { e.preventDefault(); openMenu(chip.getAttribute('data-item'), chip.querySelector('.impl-chip-menu-btn') || t); }
            return;
        }
        if (!t || t.getAttribute('role') !== 'gridcell') return;
        var date = t.getAttribute('data-date');
        var k = e.key, to = null;
        if (k === 'ArrowLeft') to = Core.addDays(date, -1);
        else if (k === 'ArrowRight') to = Core.addDays(date, 1);
        else if (k === 'ArrowUp') to = Core.addDays(date, -7);
        else if (k === 'ArrowDown') to = Core.addDays(date, 7);
        else if (k === 'Home') to = Core.weekStart(date);
        else if (k === 'End') to = Core.addDays(Core.weekStart(date), 6);
        else if (k === 'PageUp' || k === 'PageDown') {
            var p = Core.parseDate(date), dir = k === 'PageUp' ? -1 : 1;
            if (S.view === 'week') to = Core.addDays(date, 7 * dir);
            else {
                var m = p.m + dir, y = p.y;
                if (m < 1) { m = 12; y--; } else if (m > 12) { m = 1; y++; }
                var last = Core.parseDate(monthEnd(Core.fmtDate({ y: y, m: m, d: 1 }))).d;
                to = Core.fmtDate({ y: y, m: m, d: Math.min(p.d, last) });
            }
        } else if (k === 'Enter' || k === ' ') {
            e.preventDefault();
            openDay(date, t);
            return;
        } else if (k === 'n' || k === 'N') {
            e.preventDefault();
            openQuick(date);
            return;
        } else if (k === 't' || k === 'T') {
            to = todayStr();
        }
        if (to) {
            e.preventDefault();
            moveFocus(to);
        }
    });

    // -------------------------------------------------------------------
    // Clicks (delegated on the page)
    // -------------------------------------------------------------------

    var pageEl = $('impl-root') || doc;
    pageEl.addEventListener('click', function (e) {
        var b = closest(e.target, '[data-act]');
        if (!b) {
            // A click on the empty part of a day cell selects it; a second one opens quick add.
            var cell = closest(e.target, '.impl-day, .impl-wday');
            if (cell && calEl.contains(cell) && !closest(e.target, 'a, button, input, form, .impl-quick')) {
                var date = cell.getAttribute('data-date');
                if (date === S.date && !mqPhone.matches) openQuick(date);
                else moveFocus(date);
            }
            return;
        }
        var act = b.getAttribute('data-act');
        if (act === 'quick') { e.preventDefault(); closeSheet($('imp-plan-day')); openQuick(b.getAttribute('data-date')); }
        else if (act === 'day') { e.preventDefault(); openDay(b.getAttribute('data-date'), b); }
        else if (act === 'menu') { e.preventDefault(); e.stopPropagation(); openMenu(b.getAttribute('data-item'), b); }
        else if (act === 'anchor') { e.preventDefault(); openAnchor(+b.getAttribute('data-detail'), false, null, b); }
        else if (act === 'parkday') { e.preventDefault(); openParkDay(+b.getAttribute('data-parkday'), b.getAttribute('data-date'), b); }
        else if (act === 'promote') { e.preventDefault(); openAnchor(+b.getAttribute('data-detail'), true, null, b); }
        else if (act === 'retry') { e.preventDefault(); load(); }
        else if (act === 'close-sheet') { e.preventDefault(); closeSheet(closest(b, '.impl-sheet')); }
        else if (act === 'prevday' || act === 'nextday') { e.preventDefault(); moveFocus(Core.addDays(S.date, act === 'prevday' ? -1 : 1)); }
    });
    doc.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (menuEl && !menuEl.hidden) { e.preventDefault(); closeMenu(true); return; }
        var q = calEl.querySelector('.impl-quick') || doc.querySelector('.impl-quick');
        if (q && q.contains(doc.activeElement)) return;   // the form handles its own Esc
        var open = qa('.impl-sheet').filter(function (s) { return !s.hidden; })[0];
        if (open) { e.preventDefault(); closeSheet(open); }
    });

    // Week view swipe (phones): a horizontal pointer move past SWIPE_PX changes the day.
    var swipe = null;
    calEl.addEventListener('pointerdown', function (e) {
        if (S.view !== 'week' || !mqNarrow.matches || e.pointerType === 'mouse') return;
        swipe = { x: e.clientX, y: e.clientY };
    });
    calEl.addEventListener('pointerup', function (e) {
        if (!swipe) return;
        var dx = e.clientX - swipe.x, dy = e.clientY - swipe.y;
        swipe = null;
        if (Math.abs(dx) >= SWIPE_PX && Math.abs(dx) > Math.abs(dy) * 1.5) moveFocus(Core.addDays(S.date, dx < 0 ? 1 : -1));
    });
    calEl.addEventListener('pointercancel', function () { swipe = null; });

    // -------------------------------------------------------------------
    // Quick add
    // -------------------------------------------------------------------

    var quick = null;   // {form, date}
    function quickDirty() { return quick && quick.form.elements.namedItem('title').value.trim() !== '' ? 'quick add' : ''; }
    if (Shell && Shell.registerDirty) Shell.registerDirty('plan item', function () { return !!quickDirty(); });

    function closeQuick(focusBack) {
        if (!quick) return;
        var date = quick.date, f = quick.form;
        quick = null;
        if (f.parentNode) f.parentNode.removeChild(f);
        if (focusBack) {
            var cell = calEl.querySelector('[role="gridcell"][data-date="' + date + '"]');
            if (cell) cell.focus();
        }
    }
    function openQuick(date) {
        if (!Core.parseDate(date)) return;
        closeQuick(false);
        closeMenu();
        var host = (S.view === 'month' && mqPhone.matches) || S.view === 'list'
            ? null : calEl.querySelector('[role="gridcell"][data-date="' + date + '"]');
        if (!host && S.view === 'month') host = $('imp-plan-agenda');
        if (!host && S.view === 'list') { root.location.assign(newHref(date)); return; }
        if (!host) return;
        var f = doc.createElement('form');
        f.className = 'impl-quick';
        f.setAttribute('aria-label', 'Add an item on ' + dayLabel(date));
        f.noValidate = true;
        var chHtml = channels.map(function (c) {
            return '<button type="button" class="impl-chpick" data-ch="' + (+c.ChannelId) + '" aria-pressed="false">'
                + '<i class="' + esc(c.Icon || 'fas fa-bullhorn') + '" aria-hidden="true"></i><span>' + esc(c.Name) + '</span></button>';
        }).join('');
        var defTime = P.settings && P.settings.DefaultPostTime ? str(P.settings.DefaultPostTime).slice(0, 5) : '';
        f.innerHTML = '<p class="impl-quick-day">' + esc(dayLabel(date)) + '</p>'
            + '<label class="impl-field"><span>What’s going out?</span><input type="text" class="imp-input" name="title" maxlength="200" autocomplete="off" required></label>'
            + (chHtml ? '<div class="impl-chpicks" role="group" aria-label="Where to post it"><span class="impl-chpicks-label">Where to post it</span>' + chHtml + '</div>' : '')
            + '<label class="impl-field impl-field-inline"><span>Time (optional)</span><input type="time" class="imp-input" name="time" value="' + esc(defTime) + '"></label>'
            + '<p class="imp-msg imp-msg-error impl-quick-err" role="alert" hidden></p>'
            + '<div class="impl-actions"><button type="submit" class="imp-btn imp-btn-primary impl-btn">Add the idea as a draft</button>'
            + '<a class="imp-btn imp-btn-link impl-btn" href="' + esc(newHref(date)) + '">Write it now</a>'
            + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-quick="close">Cancel</button></div>';
        host.appendChild(f);
        quick = { form: f, date: date };
        f.addEventListener('click', function (e) {
            var ch = closest(e.target, '.impl-chpick');
            if (ch) { ch.setAttribute('aria-pressed', ch.getAttribute('aria-pressed') === 'true' ? 'false' : 'true'); return; }
            if (closest(e.target, '[data-quick="close"]')) closeQuick(true);
        });
        f.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeQuick(true); }
            e.stopPropagation();   // the grid's arrow keys stay out of the form
        });
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            var title = f.elements.namedItem('title').value.trim();
            var err = f.querySelector('.impl-quick-err');
            if (!title) { err.textContent = 'Give it a title.'; err.hidden = false; f.elements.namedItem('title').focus(); return; }
            var ids = qa('.impl-chpick[aria-pressed="true"]', f).map(function (b) { return +b.getAttribute('data-ch'); });
            var btn = f.querySelector('[type="submit"]');
            btn.disabled = true;
            Api.post(A + 'itemquick', { scope: TOKEN, title: title, date: date, time: f.elements.namedItem('time').value, tz: TZ, channel_ids: ids })
                .then(function () {
                    closeQuick(false);
                    say('Added “' + title + '” to ' + dayLabel(date) + ' as a draft.');
                    return refresh().then(function () { focusDay(date); });
                }, function (er) {
                    btn.disabled = false;
                    err.textContent = errText(er);
                    err.hidden = false;
                });
        });
        f.elements.namedItem('title').focus();
    }

    // -------------------------------------------------------------------
    // Chip menu
    // -------------------------------------------------------------------

    var menuEl = $('imp-plan-menu');
    var menuFrom = null, menuItem = null;
    function closeMenu(focusBack) {
        if (!menuEl || menuEl.hidden) return;
        menuEl.hidden = true;
        menuEl.innerHTML = '';
        if (menuFrom) menuFrom.setAttribute('aria-expanded', 'false');
        if (focusBack && menuFrom && doc.body.contains(menuFrom)) menuFrom.focus();
        menuFrom = null;
        menuItem = null;
    }
    function placeMenu(from) {
        var r = from.getBoundingClientRect();
        menuEl.style.visibility = 'hidden';
        menuEl.hidden = false;
        var w = menuEl.offsetWidth, h = menuEl.offsetHeight;
        var vw = doc.documentElement.clientWidth, vh = root.innerHeight;
        var left = Math.min(Math.max(8, r.right - w), vw - w - 8);
        var top = r.bottom + 4;
        if (top + h > vh - 8 && r.top - h - 4 > 8) top = r.top - h - 4;
        menuEl.style.left = Math.max(8, left) + 'px';
        menuEl.style.top = Math.max(8, top) + 'px';
        menuEl.style.visibility = '';
    }
    function menuButton(act, icon, label, extra) {
        return '<button type="button" role="menuitem" class="impl-menu-item" data-menu="' + act + '"' + (extra || '') + ' tabindex="-1">'
            + '<i class="' + icon + '" aria-hidden="true"></i><span>' + esc(label) + '</span></button>';
    }
    function openMenu(id, from) {
        var c = chipById(id);
        if (!c || c._rollup || !menuEl) return;
        if (menuItem === +id && !menuEl.hidden) { closeMenu(true); return; }
        closeMenu();
        closeQuick(false);
        menuFrom = from;
        menuItem = +id;
        if (from) from.setAttribute('aria-expanded', 'true');
        var h = '<p class="impl-menu-title">' + esc(c.Title) + '</p>';
        var isPost = c.Type === 'social';
        var hasChannels = (c.Platforms || []).length > 0 || (c.ChannelNames || []).length > 0;
        Core.nextStatuses(c.Type, c.Status).forEach(function (s) {
            if (s.key === 'posted') return;
            h += menuButton('status', s.icon, s.key === 'skipped' ? 'Not doing it' : 'Mark as ' + s.label, ' data-to="' + esc(s.key) + '"');
        });
        var st = own(Core.STATUS, c.Status);
        if (isPost && st && st.open) h += menuButton('posted', 'fas fa-check-double', hasChannels ? 'Mark posted…' : 'Mark posted');
        if (!isLocked(c)) h += menuButton('move', 'fas fa-calendar-day', 'Change the date…');
        h += '<a role="menuitem" class="impl-menu-item" tabindex="-1" href="' + esc(itemHref(c.ItemId, c.Token)) + '"><i class="fas fa-up-right-from-square" aria-hidden="true"></i><span>Open and edit</span></a>';
        h += menuButton('dup', 'fas fa-clone', 'Copy to next week');
        if (P.isManager) h += menuButton('delete', 'fas fa-trash', 'Delete', ' data-danger="1"');
        menuEl.innerHTML = h;
        placeMenu(from || calEl);
        var first = menuEl.querySelector('[role="menuitem"]');
        if (first) first.focus();
    }
    function menuItems() { return qa('[role="menuitem"]', menuEl); }
    if (menuEl) {
        menuEl.addEventListener('keydown', function (e) {
            if (closest(e.target, '.impl-move')) return;
            var items = menuItems(), i = items.indexOf(doc.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
            else if (e.key === 'Home') { e.preventDefault(); items[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); items[items.length - 1].focus(); }
            else if (e.key === 'Tab') { closeMenu(false); }
        });
        menuEl.addEventListener('click', function (e) {
            var b = closest(e.target, '[data-menu]');
            if (!b || menuItem === null) return;
            var id = menuItem, c = chipById(id), act = b.getAttribute('data-menu');
            if (act === 'status') { closeMenu(true); setStatus(id, b.getAttribute('data-to'), c); }
            else if (act === 'posted') { closeMenu(true); markPosted(c); }
            else if (act === 'move') { showMove(c); }
            else if (act === 'dup') { closeMenu(true); duplicate(id); }
            else if (act === 'delete') { closeMenu(true); remove(c); }
            else if (act === 'move-go') { doMove(c); }
            else if (act === 'move-cancel') { closeMenu(true); }
        });
        doc.addEventListener('click', function (e) {
            if (menuEl.hidden || menuEl.contains(e.target) || !doc.body.contains(e.target)) return;   // a menu item that re-drew the menu
            if (closest(e.target, '[data-act="menu"], [data-up="move"]')) return;
            if (closest(e.target, '.flatpickr-calendar')) return;
            closeMenu(false);
        });
    }

    function setStatus(id, to, c) {
        Api.post(A + 'itemstatus', { item_id: id, to: to, via: 'chip' }).then(function (r) {
            say(r.awaiting_ok ? 'Sent for an officer’s OK.' : '“' + (c ? c.Title : 'Item') + '” is now ' + statusBits(r.item_status || to).label + '.');
            return refresh();
        }, fail);
    }
    /** Mark posted: no channels sets the status; with channels the post-now kit records each place. */
    function markPosted(c) {
        if (!c) return;
        if ((c.Platforms || []).length || (c.ChannelNames || []).length) {
            root.location.assign(itemHref(c.ItemId, c.Token) + '&kit=1');
            return;
        }
        setStatus(c.ItemId, 'posted', c);
    }
    function duplicate(id) {
        Api.post(A + 'itemduplicate', { item_id: id, shift_days: 7 }).then(function () {
            say('Copied to next week as a draft.');
            return refresh();
        }, fail);
    }
    function remove(c) {
        if (!c) return;
        confirmBar('Delete this item? It’s removed from the plan; this can’t be undone.', 'Delete', 'Keep').then(function (ok) {
            if (!ok) return;
            Api.post(A + 'itemdelete', { item_id: c.ItemId }).then(function () {
                say('Deleted “' + c.Title + '”.');
                return refresh();
            }, fail);
        });
    }
    function showMove(c) {
        if (!c) return;
        menuEl.innerHTML = '<div class="impl-move"><p class="impl-menu-title">Move “' + esc(c.Title) + '”</p>'
            + '<label class="impl-field"><span>New date</span><input type="text" class="imp-input impl-move-date" value="' + esc(c.Date) + '"></label>'
            + '<div class="impl-actions"><button type="button" class="imp-btn imp-btn-primary impl-btn" data-menu="move-go">Move</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-menu="move-cancel">Cancel</button></div></div>';
        var input = menuEl.querySelector('.impl-move-date');
        datePicker(input);
        placeMenu(menuFrom || calEl);
        (input._flatpickr && input._flatpickr.altInput ? input._flatpickr.altInput : input).focus();
        menuEl.querySelector('.impl-move').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); doMove(c); }
        });
    }
    function doMove(c) {
        var input = menuEl.querySelector('.impl-move-date');
        var date = input ? input.value : '';
        if (!Core.parseDate(date)) return;
        closeMenu(true);
        moveItem(c, date);
    }
    function moveItem(c, date) {
        if (!c || date === dateOf(c.Date)) return;
        Api.post(A + 'itemmove', { item_id: c.ItemId, date: date, tz: TZ }).then(function () {
            say('Moved “' + c.Title + '” to ' + dayLabel(date) + '.');
            return refresh();
        }, fail);
    }
    function datePicker(input) {
        if (!input || !root.flatpickr) return;
        root.flatpickr(input, { altInput: true, altFormat: 'D, M j, Y', dateFormat: 'Y-m-d', allowInput: false, disableMobile: true });
        root.ImpShell.labelPicker(input);
    }

    // -------------------------------------------------------------------
    // Drag to move (fine pointer, ≥ 900px)
    // -------------------------------------------------------------------

    var dragging = null;
    calEl.addEventListener('dragstart', function (e) {
        var li = closest(e.target, '.impl-chip[draggable="true"]');
        if (!li || !mqDrag.matches) return;
        var c = chipById(li.getAttribute('data-item'));
        if (!c || !canDrag(c)) { e.preventDefault(); return; }
        dragging = { chip: c, from: li.getAttribute('data-date') };
        li.classList.add('is-dragging');
        try { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', String(c.ItemId)); } catch (er) { /* ignore */ }
    });
    calEl.addEventListener('dragend', function () {
        dragging = null;
        qa('.is-dragging, .is-drop', calEl).forEach(function (el) { el.classList.remove('is-dragging', 'is-drop'); });
    });
    calEl.addEventListener('dragover', function (e) {
        if (!dragging) return;
        var cell = closest(e.target, '[role="gridcell"][data-date]');
        if (!cell) return;
        e.preventDefault();
        qa('.is-drop', calEl).forEach(function (el) { if (el !== cell) el.classList.remove('is-drop'); });
        cell.classList.add('is-drop');
    });
    calEl.addEventListener('drop', function (e) {
        if (!dragging) return;
        var cell = closest(e.target, '[role="gridcell"][data-date]');
        if (!cell) return;
        e.preventDefault();
        var t = Core.moveTarget(dragging.from, cell.getAttribute('data-date'), dragging.chip);
        var c = dragging.chip;
        dragging = null;
        if (t) moveItem(c, t.date);
    });

    // -------------------------------------------------------------------
    // Anchor sheet: event facts, promotion, shift, skip, cancellation
    // -------------------------------------------------------------------

    var anchorEl = $('imp-plan-anchor');
    var anchorBody = $('imp-plan-anchor-body');
    var anchor = null;   // {detailId, panel, suggest}
    function whenRange(ev) {
        var s = dateOf(ev.Start), e = dateOf(ev.End || ev.Start);
        var a = Core.fmtWhen(s, timeOf(ev.Start));
        return e && e !== s ? a + ' – ' + Core.fmtWhen(e, '') : a;
    }
    function openAnchor(detailId, promote, panel, from) {
        if (!(detailId > 0) || !anchorEl) return;
        anchor = { detailId: detailId, panel: null, suggest: null };
        $('imp-plan-anchor-title').textContent = 'Event';
        anchorBody.innerHTML = '<p class="impl-loading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Loading…</p>';
        openSheet(anchorEl, from);
        var get = panel ? Promise.resolve({ panel: panel }) : Api.post(A + 'anchor', { scope: TOKEN, detail_id: detailId });
        get.then(function (r) {
            if (!anchor || anchor.detailId !== detailId) return;
            anchor.panel = r.panel || {};
            renderAnchor();
            if (promote && anchor.panel.Event && !anchor.panel.Cancelled) loadSuggest('');
        }, function (e) {
            anchorBody.innerHTML = '<p class="imp-msg imp-msg-error" role="alert">' + esc(errText(e)) + '</p>';
        });
    }
    /** A park day's sheet: write a post about it, or have one made every week. */
    function openParkDay(id, date, from) {
        var pd = (calData().ParkDays || []).filter(function (x) { return +x.ParkdayId === id && dateOf(x.Date) === date; })[0];
        if (!pd || !anchorEl) return;
        anchor = { parkday: id };
        $('imp-plan-anchor-title').textContent = 'Park day';
        anchorBody.innerHTML = '<div class="impl-facts"><p><i class="fas fa-calendar" aria-hidden="true"></i> ' + esc(Core.fmtWhen(date, timeOf(pd.Time) || str(pd.Time).slice(0, 5))) + '</p></div>'
            + '<p class="impl-note">Start a post with the day, time and place already written.</p>'
            + '<div class="impl-actions"><a class="imp-btn imp-btn-primary impl-btn" href="' + esc(newHref('') + '&type=social&parkday=' + id + '&day=' + date) + '">'
            + '<i class="fas fa-pen" aria-hidden="true"></i><span>Post about this park day</span></a></div>'
            + (pd.HasSeries ? '<p class="impl-note"><i class="fas fa-rotate" aria-hidden="true"></i> A draft is already made for every one of these park days.</p>'
                : '<h3 class="impl-sheet-h">Every time</h3><p class="impl-note">Get a draft two days before each of these park days, with a different caption each time. You still check it and post it.</p>'
                    + '<div class="impl-actions"><button type="button" class="imp-btn imp-btn-secondary impl-btn" data-anchor="repeat"><i class="fas fa-rotate" aria-hidden="true"></i><span>Make a draft every time</span></button></div>');
        openSheet(anchorEl, from);
    }
    function renderAnchor() {
        var pn = anchor.panel, ev = pn.Event;
        var name = (ev && ev.Name) || pn.AnchorName || 'Event';
        $('imp-plan-anchor-title').textContent = name;
        var h = '<div class="impl-facts">';
        if (ev) {
            h += '<p><i class="fas fa-calendar" aria-hidden="true"></i> ' + esc(whenRange(ev)) + '</p>';
            if (ev.Place) h += '<p><i class="fas fa-location-dot" aria-hidden="true"></i> ' + esc(ev.Place) + '</p>';
            if (ev.Draft) h += '<p class="impl-note"><i class="fas fa-eye-slash" aria-hidden="true"></i> Draft — not public yet</p>';
            if (ev.SourceName) h += '<p class="impl-note">From ' + esc(ev.SourceName) + '</p>';
            if (ev.Url) h += '<p><a href="' + esc(ev.Url) + '" target="_blank" rel="noopener">Open the event in the ORK <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a></p>';
        }
        h += '</div>';
        if (pn.Attendance != null) {
            var last = pn.LastTime;
            h += '<h3 class="impl-sheet-h">How it went</h3><ul class="impl-results">'
                + '<li><strong>' + (+pn.Attendance) + '</strong> signed in</li>'
                + (pn.FirstTimers != null ? '<li><strong>' + (+pn.FirstTimers) + '</strong> first-time ' + (+pn.FirstTimers === 1 ? 'player' : 'players') + '</li>' : '')
                + (last ? '<li><strong>' + (+last.Attendance) + '</strong> last time (' + esc(dayLabel(dateOf(last.Date))) + ')</li>' : '')
                + '</ul><p class="impl-note">From the ORK’s attendance records.</p>';
        }
        if (pn.Moved && +pn.Moved.Count > 0) {
            var m = pn.Moved;
            h += '<div class="imp-msg imp-msg-warning impl-anchor-msg"><p>Event moved from ' + esc(dayLabel(m.Old)) + ' to ' + esc(dayLabel(m.New)) + '. Move '
                + esc(plural(+m.Count, 'item')) + ' by ' + esc(signed(+m.Days)) + ' ' + (Math.abs(+m.Days) === 1 ? 'day' : 'days') + '?</p>'
                + '<button type="button" class="imp-btn imp-btn-primary impl-btn" data-anchor="shift">Move ' + esc(plural(+m.Count, 'item')) + '</button></div>';
        }
        if (pn.Cancelled) {
            h += '<div class="imp-msg imp-msg-warning impl-anchor-msg"><p>Event cancelled or unpublished.</p><div class="impl-actions">'
                + (+pn.OpenCount > 0 ? '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-anchor="skip">Not doing what’s left</button>' : '')
                + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-anchor="notice">Add a cancellation notice</button></div></div>';
        }
        var items = pn.Items || [];
        h += '<h3 class="impl-sheet-h">Planned for this event</h3>';
        h += items.length ? '<ul class="impl-chips">' + items.map(function (c) { return chipHtml(c, true); }).join('') + '</ul>'
            : '<p class="impl-note">Nothing planned yet.</p>';
        var prev = pn.Previous && pn.Previous.Date ? pn.Previous : null;
        if (prev) {
            h += '<p class="impl-note"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> Last time (' + esc(dayLabel(dateOf(prev.Date))) + '): '
                + esc(plural(+prev.Items || 0, 'item')) + ' planned.' + (prev.RetroNote ? ' How it went: ' + esc(prev.RetroNote) : '') + '</p>';
        }
        // Once it's over every suggestion is past its day, so offer one post about how it went.
        var over = !!ev && dateOf(ev.End || ev.Start) < todayStr();
        if (over && !pn.Cancelled) {
            h += '<div class="impl-actions"><button type="button" class="imp-btn imp-btn-primary impl-btn" data-anchor="recap">'
                + '<i class="fas fa-plus" aria-hidden="true"></i><span>Post about how it went</span></button></div>';
        } else if (ev && !pn.Cancelled) {
            h += '<div class="impl-actions"><button type="button" class="imp-btn imp-btn-primary impl-btn" data-anchor="promote" aria-expanded="false" aria-controls="imp-plan-promo">'
                + '<i class="fas fa-bullhorn" aria-hidden="true"></i><span>Plan promotion</span></button>'
                // PL-S4: reuse last time's plan, re-dated to this occurrence (suggestions only).
                + (prev && +prev.Items > 0 ? '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-anchor="previous" aria-expanded="false" aria-controls="imp-plan-promo">'
                    + '<i class="fas fa-copy" aria-hidden="true"></i><span>' + esc('Copy the plan from ' + dayLabel(dateOf(prev.Date))) + '</span></button>' : '')
                + '</div>';
        }
        h += '<section class="impl-promo" id="imp-plan-promo" aria-label="Posts to promote it" hidden></section>';
        anchorBody.innerHTML = h;
    }
    /** The promotion checklist: a timeline template, or (previous) last time's plan re-dated to this occurrence. */
    function loadSuggest(template, previous) {
        var box = $('imp-plan-promo');
        if (!box || !anchor) return;
        box.hidden = false;
        qa('[data-anchor="promote"], [data-anchor="previous"]', anchorBody).forEach(function (b) {
            b.setAttribute('aria-expanded', (b.getAttribute('data-anchor') === 'previous') === !!previous ? 'true' : 'false');
        });
        box.innerHTML = '<p class="impl-loading"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> '
            + (previous ? 'Copying last time’s plan…' : 'Building a timeline…') + '</p>';
        var id = anchor.detailId;
        var req = previous ? Api.post(A + 'suggest', { scope: TOKEN, detail_id: id, previous: true, tz: TZ })
            : Api.post(A + 'suggest', { scope: TOKEN, detail_id: id, template: template || '', tz: TZ });
        req.then(function (r) {
            if (!anchor || anchor.detailId !== id) return;
            anchor.suggest = r;
            renderSuggest();
        }, function (e) {
            box.innerHTML = '<p class="imp-msg imp-msg-error" role="alert">' + esc(errText(e)) + '</p>';
        });
    }
    function renderSuggest() {
        var box = $('imp-plan-promo'), r = anchor.suggest;
        var rows = r.rows || [];
        var h;
        if (r.template === 'previous') {
            h = '<h3 class="impl-sheet-h">Last time’s plan</h3><p class="impl-note">'
                + esc(r.from_date ? 'From ' + dayLabel(dateOf(r.from_date)) + ', moved to this event’s dates. ' : '')
                + 'Suggestions only: tick what you want, change any date, then add them as drafts.</p>'
                + (r.retro_note ? '<p class="impl-note impl-retro"><i class="fas fa-comment" aria-hidden="true"></i> How it went last time: ' + esc(r.retro_note) + '</p>' : '');
            if (!rows.length) h += '<p class="impl-note">Nothing from last time to copy.</p>';
        } else {
            h = '<h3 class="impl-sheet-h">Posts to promote it</h3><p class="impl-note">Suggestions only: keep the ones you want and add them as drafts. Each post starts with a caption you can edit, and they’re all assigned to you.</p>';
        }
        if ((r.templates || []).length > 1) {
            h += '<label class="impl-field"><span>What kind of event is it?</span><select class="imp-input" data-promo="template">'
                + r.templates.map(function (t) { return '<option value="' + esc(t.Key) + '"' + (t.Key === r.template ? ' selected' : '') + '>' + esc(t.Label) + '</option>'; }).join('')
                + '</select></label>';
        }
        h += '<ol class="impl-promo-list">';
        rows.forEach(function (row, i) {
            var off = row.TooLate || row.Exists || row.Crowded;
            var t = own(Core.TYPES, row.Type);
            h += '<li class="impl-promo-row' + (row.TooLate ? ' is-late' : '') + (row.Exists ? ' is-exists' : '') + '" data-i="' + i + '">'
                + '<label class="impl-check"><input type="checkbox" class="impl-promo-tick"' + (off ? '' : ' checked') + (row.Exists ? ' disabled' : '') + '>'
                + '<span><strong>' + esc(row.OffsetLabel) + '</strong> · ' + esc(row.Title) + '</span></label>'
                + '<div class="impl-promo-meta"><span><i class="' + esc(t ? t.icon : 'fas fa-thumbtack') + '" aria-hidden="true"></i> ' + esc(t ? t.label : row.Type) + '</span></div>'
                + '<label class="impl-field impl-field-inline"><span>Date</span><input type="text" class="imp-input impl-promo-date" value="' + esc(row.Date) + '"></label>';
            if (row.Type === 'social' && channels.length) {
                h += '<div class="impl-chpicks" role="group" aria-label="Where to post it"><span class="impl-chpicks-label">Where to post it</span>' + channels.map(function (c) {
                    var on = (row.ChannelIds || []).map(Number).indexOf(+c.ChannelId) >= 0;
                    return '<button type="button" class="impl-chpick" data-ch="' + (+c.ChannelId) + '" aria-pressed="' + (on ? 'true' : 'false') + '">'
                        + '<i class="' + esc(c.Icon || 'fas fa-bullhorn') + '" aria-hidden="true"></i><span>' + esc(c.Name) + '</span></button>';
                }).join('') + '</div>';
            }
            if (row.Caption) h += '<details class="impl-promo-cap"><summary>Read the caption</summary><p>' + esc(row.Caption) + '</p></details>';
            if (row.TooLate) h += '<p class="impl-note impl-late-note"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> Its day has passed. Pick a new date to use it.</p>';
            else if (row.Crowded) h += '<p class="impl-note">Another post already goes out that day.</p>';
            if (row.Exists) h += '<p class="impl-note">Already in the plan.</p>';
            h += '</li>';
        });
        h += '</ol><p class="imp-msg imp-msg-error impl-promo-err" role="alert" hidden></p>'
            + '<div class="impl-actions"><button type="button" class="imp-btn imp-btn-primary impl-btn" data-anchor="add"></button></div>';
        box.innerHTML = h;
        qa('.impl-promo-date', box).forEach(datePicker);
        syncPromoCount();
    }
    function tickedRows() {
        var r = anchor && anchor.suggest, out = [];
        if (!r) return out;
        qa('.impl-promo-row', anchorBody).forEach(function (li) {
            var tick = li.querySelector('.impl-promo-tick');
            if (!tick || !tick.checked || tick.disabled) return;
            var row = (r.rows || [])[+li.getAttribute('data-i')];
            if (!row) return;
            var picks = qa('.impl-chpick', li);
            out.push({
                Key: row.Key,
                Date: li.querySelector('.impl-promo-date').value || row.Date,
                Time: row.Time || '',
                ChannelIds: picks.length ? picks.filter(function (b) { return b.getAttribute('aria-pressed') === 'true'; }).map(function (b) { return +b.getAttribute('data-ch'); }) : (row.ChannelIds || []),
                Title: row.Title
            });
        });
        return out;
    }
    function syncPromoCount() {
        var b = anchorBody.querySelector('[data-anchor="add"]');
        if (!b) return;
        var n = tickedRows().length;
        b.textContent = n ? 'Add ' + plural(n, 'item') : 'Tick what you want to add';
        b.disabled = !n;
    }
    if (anchorBody) {
        anchorBody.addEventListener('change', function (e) {
            if (closest(e.target, '[data-promo="template"]')) { loadSuggest(e.target.value); return; }
            if (closest(e.target, '.impl-promo-tick, .impl-promo-date')) {
                var li = closest(e.target, '.impl-promo-row');
                if (li && closest(e.target, '.impl-promo-date') && li.classList.contains('is-late')) {
                    var t = li.querySelector('.impl-promo-tick');
                    if (e.target.value >= todayStr()) { li.classList.remove('is-late'); if (t) t.checked = true; }
                }
                syncPromoCount();
            }
        });
        anchorBody.addEventListener('click', function (e) {
            var ch = closest(e.target, '.impl-promo-row .impl-chpick');
            if (ch) { ch.setAttribute('aria-pressed', ch.getAttribute('aria-pressed') === 'true' ? 'false' : 'true'); return; }
            var b = closest(e.target, '[data-anchor]');
            if (!b || !anchor) return;
            var act = b.getAttribute('data-anchor'), id = anchor.detailId, pn = anchor.panel || {};
            if (act === 'repeat') {
                b.disabled = true;
                Api.post(A + 'parkdayseries', { scope: TOKEN, parkday_id: anchor.parkday, channel_ids: [], tz: TZ }).then(function (r) {
                    say('Added ' + plural(+r.created || 0, 'draft') + '. New ones appear by themselves. Stop any time on the Channels & settings page.');
                    closeSheet(anchorEl);
                    return refresh();
                }, function (er) { b.disabled = false; fail(er); });
            } else if (act === 'promote' || act === 'previous') {
                if (b.getAttribute('aria-expanded') === 'true') { $('imp-plan-promo').hidden = true; b.setAttribute('aria-expanded', 'false'); return; }
                loadSuggest('', act === 'previous');
            } else if (act === 'add') {
                var rows = tickedRows();
                if (!rows.length) return;
                b.disabled = true;
                Api.post(A + 'suggestadd', { scope: TOKEN, detail_id: id, rows: rows, tz: TZ }).then(function (r) {
                    say('Added ' + plural(+r.created || 0, 'draft') + ' to the plan.');
                    return refresh().then(function () { openAnchor(id, false, null, sheetReturn); });
                }, function (er) {
                    b.disabled = false;
                    var err = anchorBody.querySelector('.impl-promo-err');
                    if (err) { err.textContent = errText(er); err.hidden = false; }
                });
            } else if (act === 'shift') {
                var m = pn.Moved || {};
                confirmBar('Shift ' + plural(+m.Count, 'item') + ' by ' + signed(+m.Days) + ' days to follow the event? Posted and skipped items stay where they are.',
                    'Shift ' + plural(+m.Count, 'item'), 'Not now', false).then(function (ok) {
                    if (!ok) return;
                    Api.post(A + 'shift', { scope: TOKEN, detail_id: id }).then(function (r) {
                        say('Shifted ' + plural(+r.shifted || 0, 'item') + ' by ' + signed(+r.days || 0) + ' days.');
                        return refresh().then(function () { openAnchor(id, false, null, sheetReturn); });
                    }, fail);
                });
            } else if (act === 'skip') {
                confirmBar('Skip the ' + plural(+pn.OpenCount, 'open item') + ' for this event? They stay on the calendar, marked Skipped.',
                    'Mark them Skipped', 'Keep them').then(function (ok) {
                    if (!ok) return;
                    Api.post(A + 'skipremaining', { scope: TOKEN, detail_id: id }).then(function (r) {
                        say('Skipped ' + plural(+r.skipped || 0, 'item') + '.');
                        return refresh().then(function () { openAnchor(id, false, null, sheetReturn); });
                    }, fail);
                });
            } else if (act === 'recap') {
                root.location.href = newHref(todayStr()) + '&detail=' + id;
            } else if (act === 'notice') {
                b.disabled = true;
                Api.post(A + 'cancelnotice', { scope: TOKEN, detail_id: id, tz: TZ }).then(function (r) {
                    say('Added a cancellation notice for today. Read it over before you post it.');
                    return refresh().then(function () {
                        var link = doc.createElement('p');
                        link.innerHTML = '<a class="imp-btn imp-btn-primary impl-btn" href="' + esc(itemHref(r.item_id)) + '">Open the cancellation notice</a>';
                        b.parentNode.appendChild(link);
                    });
                }, function (er) { b.disabled = false; fail(er); });
            }
        });
    }

    // -------------------------------------------------------------------
    // Up next
    // -------------------------------------------------------------------

    var upEl = $('imp-plan-upnext-body');
    function upRow(c, withActions) {
        var when = Core.fmtWhen(c.Date, c.Time);
        var h = '<li class="impl-up-row" data-item="' + (+c.ItemId) + '">'
            + '<div class="impl-up-main">' + statusHtml(c.Status, true)
            + '<a href="' + esc(itemHref(c.ItemId, c.Token)) + '" class="impl-up-title">' + esc(c.Title) + '</a></div>'
            + '<div class="impl-up-meta"><span>' + esc(when) + '</span>' + (c.PastDue ? pastDueHtml() : '')
            + (c.AssigneePersona && !withActions ? '<span><i class="fas fa-user" aria-hidden="true"></i> ' + esc(c.AssigneePersona) + '</span>' : '') + '</div>';
        if (withActions && c.PastDue && c.Title !== 'Private item') {
            var isPost = c.Type === 'social';
            h += '<div class="impl-actions impl-up-actions">'
                + (isPost ? '<a class="imp-btn imp-btn-secondary impl-btn" href="' + esc(itemHref(c.ItemId, c.Token) + '&kit=1') + '">Mark posted</a>'
                    : '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-up="done">Mark done</button>')
                + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-up="move" aria-haspopup="menu">Change date</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-up="skip">Not doing it</button></div>';
        }
        return h + '</li>';
    }
    function renderUpNext() {
        if (!upEl) return;
        var u = S.upNext || {};
        var yours = u.Yours || [], nobody = u.Nobody || [], waiting = u.AwaitingOk || [];
        var h = '<h3 class="impl-up-h">Assigned to you</h3>';
        h += yours.length ? '<ul class="impl-up-list">' + yours.map(function (c) { return upRow(c, true); }).join('') + '</ul>'
            : '<p class="impl-note">Nothing assigned to you this week.</p>';
        if (P.isManager && nobody.length) {
            h += '<h3 class="impl-up-h">Not assigned to anyone</h3><ul class="impl-up-list">' + nobody.map(function (c) { return upRow(c, false); }).join('') + '</ul>';
        }
        upEl.innerHTML = h;
        renderOk(waiting);
        var pill = $('imp-plan-upnext-n');
        if (pill) pill.textContent = String(yours.length + (P.isManager ? nobody.length + waiting.length : 0));
    }

    /**
     * Below the rail breakpoint "Up next" is a collapsed disclosure above the
     * grid; from it up the heading is plain text and the panel always shows.
     */
    var upToggle = $('imp-plan-upnext-toggle'), upPanel = $('imp-plan-upnext-panel');
    function setUpOpen(open) {
        if (!upToggle || !upPanel) return;
        upToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        upPanel.hidden = !open;
    }
    function syncUpNext() {
        if (!upToggle || !upPanel) return;
        if (mqRail.matches) {
            setUpOpen(true);
            upToggle.setAttribute('aria-disabled', 'true');
            upToggle.tabIndex = -1;
        } else {
            setUpOpen(false);
            upToggle.removeAttribute('aria-disabled');
            upToggle.tabIndex = 0;
        }
    }
    if (upToggle) {
        upToggle.addEventListener('click', function () {
            if (mqRail.matches) return;
            setUpOpen(upToggle.getAttribute('aria-expanded') !== 'true');
        });
    }

    // -------------------------------------------------------------------
    // Sign-off (PL-S7): managers OK an item, or send it back with a note
    // -------------------------------------------------------------------

    var okEl = $('imp-plan-ok-list');
    function okLine(n) {
        return n === 0 ? 'Nothing is waiting for your OK.' : (n === 1 ? '1 item is waiting for your OK.' : n + ' items are waiting for your OK.');
    }
    function renderOk(waiting) {
        if (!okEl || !P.isManager) return;
        var count = $('imp-plan-ok-count');
        if (count) count.textContent = okLine(waiting.length);
        okEl.innerHTML = waiting.map(function (c) {
            var hidden = c.Title === 'Private item';
            return '<li class="impl-up-row impl-ok-row" data-item="' + (+c.ItemId) + '">'
                + '<div class="impl-up-main">' + statusHtml(c.Status, true)
                + '<a href="' + esc(itemHref(c.ItemId, c.Token)) + '" class="impl-up-title">' + esc(c.Title) + '</a></div>'
                + '<div class="impl-up-meta"><span>' + esc(Core.fmtWhen(c.Date, c.Time)) + '</span>'
                + (c.AssigneePersona ? '<span><i class="fas fa-user" aria-hidden="true"></i> ' + esc(c.AssigneePersona) + '</span>' : '') + '</div>'
                + (hidden ? '' : '<div class="impl-actions impl-up-actions">'
                    + '<button type="button" class="imp-btn imp-btn-primary impl-btn" data-ok="yes"><i class="fas fa-check" aria-hidden="true"></i><span>OK</span></button>'
                    + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-ok="back" aria-expanded="false"><i class="fas fa-reply" aria-hidden="true"></i><span>Send back</span></button></div>')
                + '</li>';
        }).join('');
    }
    function sendBackForm(li) {
        var f = li.querySelector('.impl-sendback');
        if (f) { f.querySelector('textarea').focus(); return; }
        var n = +li.getAttribute('data-item');
        f = doc.createElement('form');
        f.className = 'impl-sendback';
        f.noValidate = true;
        f.innerHTML = '<label class="impl-field"><span>What needs changing?</span>'
            + '<textarea class="imp-input" name="note" rows="3" maxlength="300" aria-required="true" id="imp-plan-sendback-' + n + '"></textarea></label>'
            + '<p class="imp-msg imp-msg-error impl-sendback-err" role="alert" hidden></p>'
            + '<div class="impl-actions"><button type="submit" class="imp-btn imp-btn-primary impl-btn">Send back</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-ok="cancel">Cancel</button></div>';
        li.appendChild(f);
        var toggle = li.querySelector('[data-ok="back"]');
        if (toggle) toggle.setAttribute('aria-expanded', 'true');
        f.querySelector('textarea').focus();
    }
    function closeSendBack(li) {
        var f = li.querySelector('.impl-sendback');
        if (f) f.parentNode.removeChild(f);
        var toggle = li.querySelector('[data-ok="back"]');
        if (toggle) { toggle.setAttribute('aria-expanded', 'false'); toggle.focus(); }
    }
    function decide(li, ok, note) {
        var id = +li.getAttribute('data-item'), c = chipById(id) || {};
        var buttons = qa('button', li);
        buttons.forEach(function (b) { b.disabled = true; });
        var req = ok ? Api.post(A + 'itemok', { item_id: id, ok: true })
            : Api.post(A + 'itemok', { item_id: id, ok: false, note: note });
        return req.then(function (r) {
            var now = statusBits(str(r && r.item_status) || (ok ? 'ready' : 'draft')).label;
            say((ok ? 'OK given: “' : 'Sent back with your note: “') + str(c.Title) + '” is ' + now + ' now.');
            refresh();
        }, function (e) {
            buttons.forEach(function (b) { b.disabled = false; });
            var err = li.querySelector('.impl-sendback-err');
            if (err && !ok) { err.textContent = errText(e); err.hidden = false; } else fail(e);
        });
    }
    if (okEl) {
        okEl.addEventListener('click', function (e) {
            var b = closest(e.target, '[data-ok]');
            if (!b) return;
            var li = closest(b, '[data-item]');
            if (!li) return;
            var act = b.getAttribute('data-ok');
            if (act === 'yes') decide(li, true, '');
            else if (act === 'back') { if (li.querySelector('.impl-sendback')) closeSendBack(li); else sendBackForm(li); }
            else if (act === 'cancel') closeSendBack(li);
        });
        okEl.addEventListener('submit', function (e) {
            var f = closest(e.target, '.impl-sendback');
            if (!f) return;
            e.preventDefault();
            var li = closest(f, '[data-item]'), ta = f.querySelector('textarea'), err = f.querySelector('.impl-sendback-err');
            var note = ta.value.trim();
            if (!note) {
                err.textContent = 'Say what needs changing, so they know what to fix.';
                err.hidden = false;
                ta.setAttribute('aria-invalid', 'true');
                ta.focus();
                return;
            }
            ta.removeAttribute('aria-invalid');
            err.hidden = true;
            decide(li, false, note);
        });
        okEl.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            var f = closest(e.target, '.impl-sendback');
            if (f) { e.preventDefault(); e.stopPropagation(); closeSendBack(closest(f, '[data-item]')); }
        });
    }
    function refreshUpNext() {
        Api.post(A + 'upnext', { scope: TOKEN }).then(function (r) {
            S.upNext = r.up_next || null;
            renderUpNext();
        }, function () { /* the strip keeps its last state */ });
    }
    if (upEl) {
        upEl.addEventListener('click', function (e) {
            var b = closest(e.target, '[data-up]');
            if (!b) return;
            var li = closest(b, '[data-item]'), id = +li.getAttribute('data-item'), c = chipById(id);
            var act = b.getAttribute('data-up');
            if (act === 'done') setStatus(id, 'done', c);
            else if (act === 'skip') setStatus(id, 'skipped', c);
            else if (act === 'move' && c) {
                menuFrom = b;
                menuItem = id;
                showMove(c);
            }
        });
    }

    // -------------------------------------------------------------------
    // Asks from the scopes above (PL-S1): Add to our plan / Dismiss
    // -------------------------------------------------------------------

    var asksEl = $('imp-plan-asks');
    function renderAsks() {
        if (!asksEl) return;
        var asks = S.asks || [];
        var from = [];
        asks.forEach(function (a) { if (from.indexOf(str(a.FromName)) < 0) from.push(str(a.FromName)); });
        var mixed = from.length > 1;
        var head = $('imp-plan-asks-from');
        if (head) head.textContent = from.length === 1 && from[0] ? 'From ' + from[0] : 'From the groups above';
        var list = $('imp-plan-asks-list');
        if (list) {
            list.innerHTML = asks.map(function (a) {
                return '<li class="impl-ask" data-source="' + (+a.SourceItemId) + '"><div class="impl-ask-main">'
                    + '<strong class="impl-ask-title">' + esc(a.Title) + '</strong><span class="impl-ask-meta">'
                    + '<span><i class="fas fa-calendar" aria-hidden="true"></i> ' + esc(dayLabel(dateOf(a.Date))) + '</span>'
                    + (mixed ? '<span>' + esc('From ' + str(a.FromName)) + '</span>' : '')
                    + (a.HasImage ? '<span><i class="fas fa-image" aria-hidden="true"></i> Image included</span>' : '') + '</span>'
                    + (str(a.Note) ? '<p class="impl-ask-note">' + esc(a.Note) + '</p>' : '') + '</div>'
                    + '<div class="impl-actions">'
                    + '<button type="button" class="imp-btn imp-btn-primary impl-btn" data-ask="adopt"><i class="fas fa-plus" aria-hidden="true"></i><span>Add to our plan</span></button>'
                    + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-ask="dismiss">Dismiss</button></div></li>';
            }).join('');
        }
        asksEl.hidden = !asks.length;
    }
    function dropAsk(id) {
        S.asks = (S.asks || []).filter(function (a) { return +a.SourceItemId !== +id; });
        renderAsks();
    }
    function askById(id) {
        return (S.asks || []).filter(function (a) { return +a.SourceItemId === +id; })[0] || {};
    }
    if (asksEl) {
        asksEl.addEventListener('click', function (e) {
            var b = closest(e.target, '[data-ask]');
            if (!b) return;
            var li = closest(b, '[data-source]');
            if (!li) return;
            var id = +li.getAttribute('data-source'), a = askById(id), title = str(a.Title);
            var buttons = qa('button', li);
            if (b.getAttribute('data-ask') === 'adopt') {
                buttons.forEach(function (x) { x.disabled = true; });
                Api.post(A + 'askadopt', { scope: TOKEN, source_item_id: id }).then(function (r) {
                    var skipped = +(r && r.skipped_assets) || 0;
                    say('Added “' + title + '” to your plan as a draft. Open it to choose your channels and time.'
                        + (skipped ? ' ' + plural(skipped, 'image') + ' couldn’t come along: make your own from the item.' : ''));
                    dropAsk(id);
                    refresh();
                }, function (er) {
                    buttons.forEach(function (x) { x.disabled = false; });
                    fail(er);
                });
            } else {
                confirmBar('Dismiss “' + title + '”? It won’t be offered to this group again.', 'Dismiss', 'Keep it', false).then(function (ok) {
                    if (!ok) return;
                    buttons.forEach(function (x) { x.disabled = true; });
                    Api.post(A + 'askdismiss', { scope: TOKEN, source_item_id: id }).then(function () {
                        say('Dismissed. “' + title + '” won’t be offered again.');
                        dropAsk(id);
                    }, function (er) {
                        buttons.forEach(function (x) { x.disabled = false; });
                        fail(er);
                    });
                });
            }
        });
    }

    // -------------------------------------------------------------------
    // Getting started (PL-S15): put the card away
    // -------------------------------------------------------------------

    var onboardEl = $('imp-plan-onboarding');
    if (onboardEl) {
        onboardEl.addEventListener('click', function (e) {
            var b = closest(e.target, '[data-act="onboarding-dismiss"]');
            if (!b) return;
            e.stopPropagation();
            b.disabled = true;
            Api.post(A + 'onboardingdismiss', { scope: TOKEN }).then(function () {
                onboardEl.hidden = true;
                say('Hidden. To plan an event’s promotion later, tap the event on the calendar.');
                var add = $('imp-plan-add');
                if (add) add.focus();
            }, function (er) {
                b.disabled = false;
                fail(er);
            });
        });
    }

    // -------------------------------------------------------------------
    // Calendar feed for this group's plan (PL-S6)
    // -------------------------------------------------------------------

    var feedBody = $('imp-plan-feed-body');
    var feed = { On: !!(P.feed && P.feed.On && P.feed.Url), Url: str(P.feed && P.feed.Url) };
    function renderFeed() {
        if (!feedBody) return;
        feedBody.innerHTML = feed.On
            ? '<label class="impl-field"><span>Calendar link</span><input type="text" class="imp-input" id="imp-plan-feed-url" readonly value="' + esc(feed.Url) + '"></label>'
                + '<div class="impl-actions">'
                + '<button type="button" class="imp-btn imp-btn-primary impl-btn" data-feed="copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy link</span></button>'
                + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-feed="reset">Make a new link</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-feed="disable">Turn off</button></div>'
            : '<button type="button" class="imp-btn imp-btn-secondary impl-btn" data-feed="enable"><i class="fas fa-rss" aria-hidden="true"></i><span>Get the calendar link</span></button>';
    }
    function feedOp(op, done) {
        return Api.post(A + 'feed', { scope: TOKEN, op: op, kind: 'scope' }).then(function (r) {
            var sf = (r && r.scope_feed) || {};
            feed = { On: !!(sf.On && sf.Url), Url: str(sf.Url) };
            renderFeed();
            say(done);
            var focus = feedBody.querySelector(feed.On ? '[data-feed="copy"]' : '[data-feed="enable"]');
            if (focus) focus.focus();
        }, fail);
    }
    function copyFeed() {
        var input = $('imp-plan-feed-url');
        if (!input) return;
        var ok = function () { say('Link copied. In your calendar app, choose “add by URL” or “subscribe”, and paste it there.'); };
        if (root.navigator && root.navigator.clipboard && root.navigator.clipboard.writeText) {
            root.navigator.clipboard.writeText(input.value).then(ok, function () { input.focus(); input.select(); say('Select the link and copy it.'); });
        } else {
            input.focus();
            input.select();
            say('Select the link and copy it.');
        }
    }
    if (feedBody) {
        feedBody.addEventListener('click', function (e) {
            var b = closest(e.target, '[data-feed]');
            if (!b) return;
            var op = b.getAttribute('data-feed');
            if (op === 'copy') copyFeed();
            else if (op === 'enable') feedOp('enable', 'Your link is ready. Copy it into your calendar app.');
            else if (op === 'reset') {
                confirmBar('Make a new link? The old one stops working at once; calendars using it need the new one.', 'Make a new link', 'Keep it', false).then(function (ok) {
                    if (ok) feedOp('reset', 'New link made. The old one no longer works.');
                });
            } else if (op === 'disable') {
                confirmBar('Turn off the calendar link? It stops working, and calendars using it stop updating.', 'Turn off', 'Keep it', false).then(function (ok) {
                    if (ok) feedOp('disable', 'Calendar link turned off.');
                });
            }
        });
    }

    // -------------------------------------------------------------------
    // Boot
    // -------------------------------------------------------------------

    function onMedia(m, fn) {
        if (m.addEventListener) m.addEventListener('change', fn);
        else if (m.addListener) m.addListener(fn);
    }
    onMedia(mqDrag, function () { if (S.view !== 'list') render(); });
    onMedia(mqPhone, function () { if (S.view === 'month') render(); });
    onMedia(mqRail, syncUpNext);

    if (+P.openItem > 0) {
        replaceState();
        root.location.assign(itemHref(+P.openItem));
        return;
    }
    replaceState();
    syncUpNext();
    renderUpNext();
    load().then(function () {
        if (+P.anchor > 0) openAnchor(+P.anchor, !!P.promote, P.anchorPanel || null, null);
        if (P.newItem) openQuick(S.date);
    });
})(typeof window !== 'undefined' ? window : this);
