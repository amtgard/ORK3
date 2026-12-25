/*
 * ImpPlanCore: the Marketing Planner's pure logic (planner-design §4.1, §4.2,
 * §8.2). No DOM and no clock: a function that needs "now" takes it as an
 * argument (`nowUtcMs`), so node tests and the browser share every rule.
 *
 * - Dates are 'YYYY-MM-DD' strings. Date math runs on {y, m, d} integers via
 *   a proleptic-Gregorian day number, never a zoned Date, so a day never
 *   drifts across a daylight-saving change or a year end.
 * - Intl is used only where a wall-clock time meets a time zone (isPastDue,
 *   zoneNote); there a Date is a UTC instant and nothing else.
 * - PLATFORMS is the one limits table. ImpPlanChannel::PLATFORMS must equal
 *   the JSON between the PLATFORMS markers (ImpPlanParityTest reads it), so
 *   keep that block strict JSON: double quotes, no comments, no trailing
 *   commas.
 * - readyProblems and occurrences mirror ImpPlanItem::readyProblems and
 *   ImpPlanSeries::occurrences; tests/js/fixtures/imp-plan-ready.json and
 *   imp-plan-occurrences.json are read by both the node and the PHP tests.
 *
 * UMD: module.exports in node, root.ImpPlanCore in the browser; loading the
 * script twice keeps the first instance.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else if (!root.ImpPlanCore) root.ImpPlanCore = factory();
})(this, function () {
    'use strict';

    var PLATFORMS = /* PLATFORMS:BEGIN */{
        "facebook_page": {"label": "Facebook page", "icon": "fab fa-facebook", "limit": 0, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "ig_portrait", "feed": true, "story": true, "link_hint": false},
        "facebook_group": {"label": "Facebook group", "icon": "fab fa-facebook", "limit": 0, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "ig_portrait", "feed": true, "story": false, "link_hint": false},
        "instagram": {"label": "Instagram", "icon": "fab fa-instagram", "limit": 2200, "fold": 125, "hashtag_max": 30, "needs_image": true, "default_size": "ig_portrait", "feed": true, "story": true, "link_hint": true},
        "x": {"label": "X", "icon": "fab fa-x-twitter", "limit": 280, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "landscape", "feed": true, "story": false, "link_hint": false},
        "bluesky": {"label": "Bluesky", "icon": "fab fa-bluesky", "limit": 300, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "landscape", "feed": true, "story": false, "link_hint": false},
        "threads": {"label": "Threads", "icon": "fab fa-threads", "limit": 500, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "landscape", "feed": true, "story": false, "link_hint": false},
        "tiktok": {"label": "TikTok", "icon": "fab fa-tiktok", "limit": 2200, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "story", "feed": false, "story": true, "link_hint": false},
        "discord": {"label": "Discord", "icon": "fab fa-discord", "limit": 2000, "fold": 0, "hashtag_max": 0, "needs_image": false, "default_size": "landscape", "feed": false, "story": false, "link_hint": false},
        "youtube": {"label": "YouTube", "icon": "fab fa-youtube", "limit": 5000, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "landscape", "feed": false, "story": false, "link_hint": false},
        "website": {"label": "Website", "icon": "fas fa-globe", "limit": 0, "fold": 0, "hashtag_max": 0, "needs_image": false, "default_size": "landscape", "feed": false, "story": false, "link_hint": false},
        "newsletter": {"label": "Newsletter / email list", "icon": "fas fa-envelope", "limit": 0, "fold": 0, "hashtag_max": 0, "needs_image": false, "default_size": "", "feed": false, "story": false, "link_hint": false},
        "meetup": {"label": "Meetup", "icon": "fab fa-meetup", "limit": 0, "fold": 0, "hashtag_max": 0, "needs_image": true, "default_size": "landscape", "feed": false, "story": false, "link_hint": false},
        "other": {"label": "Other", "icon": "fas fa-bullhorn", "limit": 0, "fold": 0, "hashtag_max": 0, "needs_image": false, "default_size": "", "feed": false, "story": false, "link_hint": false}
    }/* PLATFORMS:END */;

    // Item types (ImpPlanItem::TYPES, same order). family picks the status set.
    var TYPES = {
        social: { label: 'Social post', family: 'post', icon: 'fas fa-hashtag' },
        print: { label: 'Print run', family: 'task', icon: 'fas fa-print' },
        press: { label: 'Press outreach', family: 'task', icon: 'fas fa-newspaper' },
        listing: { label: 'Event listing', family: 'task', icon: 'fas fa-calendar-plus' },
        newsletter: { label: 'Newsletter / announcement', family: 'task', icon: 'fas fa-envelope-open-text' },
        in_person: { label: 'In person', family: 'task', icon: 'fas fa-people-group' },
        other: { label: 'Other', family: 'task', icon: 'fas fa-thumbtack' }
    };

    // Statuses: post family, then task family, then the shared `skipped`
    // (family 'both'). A status is always drawn as icon + word, never color alone.
    var STATUS = {
        draft: { label: 'Draft', icon: 'fas fa-pen', family: 'post', open: true },
        awaiting_ok: { label: 'Waiting for OK', icon: 'fas fa-hourglass-half', family: 'post', open: true },
        ready: { label: 'Ready', icon: 'fas fa-circle-check', family: 'post', open: true },
        scheduled: { label: 'Scheduled', icon: 'fas fa-clock', family: 'post', open: true },
        posted: { label: 'Posted', icon: 'fas fa-check-double', family: 'post', open: false },
        todo: { label: 'To do', icon: 'fas fa-circle', family: 'task', open: true },
        in_progress: { label: 'In progress', icon: 'fas fa-bars-progress', family: 'task', open: true },
        done: { label: 'Done', icon: 'fas fa-check-double', family: 'task', open: false },
        skipped: { label: 'Skipped', icon: 'fas fa-forward', family: 'both', open: false }
    };

    // What a person may choose next (§4.1). Posted and Done are locked: leaving
    // them is the card's "Edit anyway", never a menu choice. Waiting for OK is
    // never chosen; the server sets it when a member marks a post Ready under
    // sign-off. Mark posted is offered from every open post status (Ruling C1).
    var NEXT = {
        post: {
            draft: ['ready', 'posted', 'skipped'],
            awaiting_ok: ['draft', 'posted', 'skipped'],
            ready: ['scheduled', 'posted', 'draft', 'skipped'],
            scheduled: ['posted', 'ready', 'draft', 'skipped'],
            posted: [],
            skipped: ['draft']
        },
        task: {
            todo: ['in_progress', 'done', 'skipped'],
            in_progress: ['done', 'todo', 'skipped'],
            done: [],
            skipped: ['todo']
        }
    };
    var LOCKED = { posted: true, done: true };

    var WEEK_START = 0;          // Sunday
    var DAY_CHIPS = 3;           // chips shown in a month cell before "+N more"
    var GAP_DAYS = 7;            // ImpPlanCampaign::GAP_DAYS
    var X_LINK = 23;             // X counts every link as 23 characters

    var MSG_CAPTION = 'Add a caption first.';
    var MSG_IMAGE = 'Add the image, or tick "Image ready elsewhere".';
    var MSG_LINK = "Links aren't clickable in Instagram captions — say 'link in bio'.";

    var DAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    var MONTH_NAMES = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    var hasOwn = Object.prototype.hasOwnProperty;
    function own(map, key) { return key != null && hasOwn.call(map, key) ? map[key] : null; }
    function truthy(v) { return v === true || v === 1 || v === '1'; }
    function str(v) { return v == null ? '' : String(v); }
    function thousands(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function pad2(n) { return (n < 10 ? '0' : '') + n; }

    // ---- dates ----

    function isLeap(y) { return (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0; }
    function daysInMonth(y, m) { return m === 2 ? (isLeap(y) ? 29 : 28) : [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][m - 1]; }

    // Day number (1970-01-01 = 0) <-> civil date; Howard Hinnant's algorithms.
    function dayNumber(y, m, d) {
        y -= m <= 2 ? 1 : 0;
        var era = Math.floor(y / 400);
        var yoe = y - era * 400;
        var doy = Math.floor((153 * ((m + 9) % 12) + 2) / 5) + d - 1;
        var doe = yoe * 365 + Math.floor(yoe / 4) - Math.floor(yoe / 100) + doy;
        return era * 146097 + doe - 719468;
    }
    function civil(z) {
        z += 719468;
        var era = Math.floor(z / 146097);
        var doe = z - era * 146097;
        var yoe = Math.floor((doe - Math.floor(doe / 1460) + Math.floor(doe / 36524) - Math.floor(doe / 146096)) / 365);
        var doy = doe - (365 * yoe + Math.floor(yoe / 4) - Math.floor(yoe / 100));
        var mp = Math.floor((5 * doy + 2) / 153);
        var d = doy - Math.floor((153 * mp + 2) / 5) + 1;
        var m = mp < 10 ? mp + 3 : mp - 9;
        return { y: yoe + era * 400 + (m <= 2 ? 1 : 0), m: m, d: d };
    }

    /** 'YYYY-MM-DD' -> {y, m, d}, or null unless it is a real calendar date. */
    function parseDate(s) {
        var r = /^(\d{4})-(\d{2})-(\d{2})$/.exec(str(s));
        if (!r) return null;
        var y = +r[1], m = +r[2], d = +r[3];
        if (m < 1 || m > 12 || d < 1 || d > daysInMonth(y, m)) return null;
        return { y: y, m: m, d: d };
    }
    /** {y, m, d} -> 'YYYY-MM-DD'. */
    function fmtDate(o) {
        if (!o) return '';
        var y = String(o.y);
        while (y.length < 4) y = '0' + y;
        return y + '-' + pad2(o.m) + '-' + pad2(o.d);
    }
    function toNum(s) { var p = parseDate(s); return p ? dayNumber(p.y, p.m, p.d) : null; }
    function fromNum(n) { return fmtDate(civil(n)); }
    function dow(n) { return ((n % 7) + 7 + 4) % 7; }      // 1970-01-01 was a Thursday

    /** s + n days ('' for a bad date). */
    function addDays(s, n) {
        var z = toNum(s), k = Math.trunc(Number(n));
        return z === null || !isFinite(k) ? '' : fromNum(z + k);
    }
    /** Whole days from a to b (b - a); NaN for a bad date. */
    function diffDays(a, b) {
        var x = toNum(a), y = toNum(b);
        return x === null || y === null ? NaN : y - x;
    }
    /** 0 = Sunday … 6 = Saturday; -1 for a bad date. */
    function weekdayOf(s) { var z = toNum(s); return z === null ? -1 : dow(z); }
    function weekStartNum(z) { return z - ((dow(z) - WEEK_START + 7) % 7); }
    /** The first day of s's week (WEEK_START = Sunday). */
    function weekStart(s) { var z = toNum(s); return z === null ? '' : fromNum(weekStartNum(z)); }
    /** The first day of s's month. */
    function monthStart(s) { var p = parseDate(s); return p ? fmtDate({ y: p.y, m: p.m, d: 1 }) : ''; }

    /** The month view: always 6 weeks of 7 days, from the week that holds the 1st. */
    function monthGrid(dateStr) {
        var p = parseDate(dateStr);
        if (!p) return null;
        var from = weekStartNum(dayNumber(p.y, p.m, 1));
        var weeks = [];
        for (var w = 0; w < 6; w++) {
            var row = [];
            for (var i = 0; i < 7; i++) {
                var z = from + w * 7 + i, c = civil(z);
                row.push({ date: fmtDate(c), inMonth: c.m === p.m && c.y === p.y });
            }
            weeks.push(row);
        }
        return { from: fromNum(from), to: fromNum(from + 41), weeks: weeks };
    }
    /** The seven dates of dateStr's week. */
    function weekDays(dateStr) {
        var z = toNum(dateStr);
        if (z === null) return [];
        var s = weekStartNum(z), out = [];
        for (var i = 0; i < 7; i++) out.push(fromNum(s + i));
        return out;
    }

    // ---- times and zones ----

    function parseTime(t) {
        var r = /^(\d{1,2}):(\d{2})/.exec(str(t));
        if (!r) return null;
        var h = +r[1], mi = +r[2];
        return h < 24 && mi < 60 ? { h: h, mi: mi } : null;
    }
    function isTimed(chip) { return !!chip && truthy(chip.HasTime) && parseTime(chip.Time) !== null; }
    function time12(t) {
        var p = parseTime(t);
        if (!p) return '';
        return ((p.h % 12) || 12) + ':' + pad2(p.mi) + (p.h < 12 ? ' AM' : ' PM');
    }
    function hhmm(t) { var p = parseTime(t); return p ? pad2(p.h) + ':' + pad2(p.mi) : ''; }

    var zoneFormatters = {};
    function zoneFormatter(tz) {
        tz = str(tz);
        if (!tz || typeof Intl !== 'object' || !Intl.DateTimeFormat) return null;
        if (hasOwn.call(zoneFormatters, tz)) return zoneFormatters[tz];
        var f = null;
        try {
            f = new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: 'numeric',
                day: 'numeric', hour: 'numeric', minute: 'numeric', second: 'numeric' });
        } catch (e) { f = null; }
        zoneFormatters[tz] = f;
        return f;
    }
    // The zone's UTC offset in ms at the UTC instant t.
    function offsetAt(f, t) {
        var v = {}, parts = f.formatToParts(new Date(t));
        for (var i = 0; i < parts.length; i++) v[parts[i].type] = +parts[i].value;
        var whole = Math.floor(t / 1000) * 1000;
        return Date.UTC(v.year, v.month - 1, v.day, v.hour === 24 ? 0 : v.hour, v.minute, v.second) - whole;
    }
    // A wall-clock time in tz -> UTC ms. A bad or empty zone is UTC (as
    // ImpPlanItem::dueUtc stores it). An ambiguous fall-back time takes the
    // earlier instant and a spring-forward gap time moves forward, as PHP does.
    function wallToUtc(z, h, mi, tz) {
        var c = civil(z), base = Date.UTC(c.y, c.m - 1, c.d, h, mi, 0);
        var f = zoneFormatter(tz);
        if (!f) return base;
        var o1 = offsetAt(f, base), t1 = base - o1, o2 = offsetAt(f, t1);
        if (o2 === o1) return t1;
        var t2 = base - o2;
        return offsetAt(f, t2) === o2 ? t2 : t1;
    }

    /** 'Thu, Mar 5 · 7:00 PM' (or 'Thu, Mar 5' without a time). */
    function fmtWhen(date, time) {
        var z = toNum(date);
        if (z === null) return '';
        var c = civil(z), out = DAY_NAMES[dow(z)] + ', ' + MONTH_NAMES[c.m - 1] + ' ' + c.d, t = time12(time);
        return t ? out + ' · ' + t : out;
    }

    /** The item zone's abbreviation when the viewer's clock would read the time differently, else ''. */
    function zoneNote(itemTz, viewerTz, date, time) {
        var z = toNum(date), p = parseTime(time);
        if (z === null || !p || !itemTz || !viewerTz || itemTz === viewerTz) return '';
        var fi = zoneFormatter(itemTz), fv = zoneFormatter(viewerTz);
        if (!fi || !fv) return '';
        var t = wallToUtc(z, p.h, p.mi, itemTz);
        if (offsetAt(fi, t) === offsetAt(fv, t)) return '';
        try {
            var parts = new Intl.DateTimeFormat('en-US', { timeZone: itemTz, timeZoneName: 'short' }).formatToParts(new Date(t));
            for (var i = 0; i < parts.length; i++) if (parts[i].type === 'timeZoneName') return parts[i].value;
        } catch (e) { return ''; }
        return '';
    }

    /** The browser's own calendar date for a Date, 'Y-m-d'. */
    function localDate(now) { return fmtDate({ y: now.getFullYear(), m: now.getMonth() + 1, d: now.getDate() }); }

    /** A wall-clock date and time ('' = the whole day) in the browser's zone has gone by at the Date `now`. */
    function isPast(date, time, now) {
        var today = localDate(now);
        if (parseDate(date) === null || str(date) > today) return false;
        if (str(date) < today) return true;
        var t = hhmm(time);
        return t !== '' && t <= pad2(now.getHours()) + ':' + pad2(now.getMinutes());
    }

    /**
     * Open and past its overdue moment: a timed item at its time, an untimed
     * one at the end of its day, both in the item's zone. A stored
     * OverdueUtc ('Y-m-d H:i:s', UTC) wins when the chip carries one.
     */
    function isPastDue(chip, nowUtcMs) {
        if (!chip) return false;
        var st = own(STATUS, chip.Status);
        if (!st || !st.open) return false;
        var now = Number(nowUtcMs);
        if (!isFinite(now)) return false;
        var r = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2}):(\d{2})/.exec(str(chip.OverdueUtc));
        var oz = r ? toNum(r[1]) : null;
        if (oz !== null) return now >= oz * 86400000 + (+r[2]) * 3600000 + (+r[3]) * 60000 + (+r[4]) * 1000;
        var z = toNum(chip.Date);
        if (z === null) return false;
        if (isTimed(chip)) { var p = parseTime(chip.Time); return now >= wallToUtc(z, p.h, p.mi, chip.Tz); }
        return now >= wallToUtc(z + 1, 0, 0, chip.Tz);
    }

    // ---- calendar placement ----

    function titleKey(c) { return str(c && c.Title).toLowerCase(); }
    function cmp(a, b) { return a < b ? -1 : a > b ? 1 : 0; }

    /** Untimed chips first (by title), then timed chips by time (then title). Returns a new array. */
    function sortChips(chips) {
        return (chips || []).slice().sort(function (a, b) {
            var ta = isTimed(a), tb = isTimed(b);
            if (ta !== tb) return ta ? 1 : -1;
            if (ta) { var t = cmp(hhmm(a.Time), hhmm(b.Time)); if (t) return t; }
            return cmp(titleKey(a), titleKey(b)) || cmp(Number(a.ItemId) || 0, Number(b.ItemId) || 0);
        });
    }

    // Split [start, end] spans into per-week segments and stack each week's
    // segments into the lowest free row.
    function bars(list, grid, startKey, endKey, idKey, outKey) {
        var weeks = grid.weeks, segs = [];
        (list || []).forEach(function (it, idx) {
            if (!it) return;
            var s = toNum(str(it[startKey]).slice(0, 10));
            if (s === null) return;
            var e = toNum(str(it[endKey]).slice(0, 10));
            if (e === null || e < s) e = s;
            for (var w = 0; w < weeks.length; w++) {
                var ws = toNum(weeks[w][0].date), we = ws + weeks[w].length - 1;
                if (e < ws || s > we) continue;
                var a = Math.max(s, ws), b = Math.min(e, we);
                segs.push({ id: it[idKey], idx: idx, week: w, startCol: a - ws, span: b - a + 1, clipStart: s < a, clipEnd: e > b });
            }
        });
        var out = [];
        for (var w = 0; w < weeks.length; w++) {
            var mine = segs.filter(function (g) { return g.week === w; }).sort(function (x, y) {
                return x.startCol - y.startCol || y.span - x.span || x.idx - y.idx;
            });
            var rows = [];
            mine.forEach(function (g) {
                var r = 0;
                for (; r < rows.length; r++) {
                    var free = true;
                    for (var c = g.startCol; c < g.startCol + g.span; c++) if (rows[r][c]) { free = false; break; }
                    if (free) break;
                }
                if (!rows[r]) rows[r] = [];
                for (var c2 = g.startCol; c2 < g.startCol + g.span; c2++) rows[r][c2] = true;
                var o = {};
                o[outKey] = g.id;
                o.row = r; o.startCol = g.startCol; o.span = g.span; o.week = g.week;
                o.clipStart = g.clipStart; o.clipEnd = g.clipEnd;
                out.push(o);
            });
        }
        return out;
    }

    /**
     * Lay a month (or week) grid out: each day's first three chips (sorted)
     * and the "+N more" count; event anchors and campaign bands as bars split
     * at week edges, clipped to the grid, stacked per week into rows.
     * events: [{DetailId, Start, End}] (dates or datetimes);
     * bands: [{CampaignId, StartDate, EndDate}].
     */
    function placeChips(chips, events, bands, grid) {
        var byDay = {}, bucket = {};
        if (!grid || !grid.weeks) return { byDay: byDay, eventBars: [], bandBars: [] };
        grid.weeks.forEach(function (w) { w.forEach(function (c) { byDay[c.date] = { chips: [], more: 0 }; bucket[c.date] = []; }); });
        (chips || []).forEach(function (c) {
            var d = str(c && c.Date).slice(0, 10);
            if (hasOwn.call(bucket, d)) bucket[d].push(c);
        });
        Object.keys(bucket).forEach(function (d) {
            var sorted = sortChips(bucket[d]);
            byDay[d] = { chips: sorted.slice(0, DAY_CHIPS), more: Math.max(0, sorted.length - DAY_CHIPS) };
        });
        return {
            byDay: byDay,
            eventBars: bars(events, grid, 'Start', 'End', 'DetailId', 'detailId'),
            bandBars: bars(bands, grid, 'StartDate', 'EndDate', 'CampaignId', 'campaignId')
        };
    }

    /** {time: '7:00 PM' | 'any time', title, tip}. A private chip seen from outside the team shows nothing of the item. */
    function chipLabel(chip) {
        if (!chip || (truthy(chip.Private) && chip.Title == null)) {
            return { time: '', title: 'Private item', tip: 'Private item' };
        }
        var time = isTimed(chip) ? time12(chip.Time) : 'any time';
        var title = str(chip.Title), st = own(STATUS, chip.Status);
        var tip = [title, time, st ? st.label : '', truthy(chip.PastDue) ? 'Past due' : ''].filter(Boolean).join(' · ');
        return { time: time, title: title, tip: tip };
    }

    /** Where a chip dragged from fromDate lands on toDate: same time, shifted by the drop distance. null for a locked chip or a bad date. */
    function moveTarget(fromDate, toDate, chip) {
        if (!chip || own(LOCKED, chip.Status)) return null;
        var f = toNum(fromDate), t = toNum(toDate);
        if (f === null || t === null) return null;
        var base = toNum(chip.Date);
        if (base === null) base = f;
        return { date: fromNum(base + (t - f)), time: isTimed(chip) ? hhmm(chip.Time) : '' };
    }

    // ---- captions ----

    var segmenter = null;
    try {
        if (typeof Intl === 'object' && Intl.Segmenter) segmenter = new Intl.Segmenter('und', { granularity: 'grapheme' });
    } catch (e) { segmenter = null; }
    // User-perceived characters, the way ImpCore.graphemes splits them.
    function graphemeCount(s) {
        if (!s) return 0;
        if (segmenter) {
            var n = 0, it = segmenter.segment(s)[Symbol.iterator]();
            for (var r = it.next(); !r.done; r = it.next()) n++;
            return n;
        }
        return Array.from(s).length;
    }
    var URL_RE = /https?:\/\/\S+/gi;
    var HASH_RE;
    try { HASH_RE = new RegExp('#[\\p{L}\\p{N}_]+', 'gu'); } catch (e) { HASH_RE = /#[A-Za-z0-9_]+/g; }
    function matches(re, s) { var m = s.match(re); return m ? m.length : 0; }

    /** Characters (grapheme clusters; on X each link is 23), the platform's limit and fold, and hashtags. */
    function captionCount(text, platformKey) {
        var s = str(text), p = own(PLATFORMS, platformKey);
        var urls = matches(URL_RE, s);
        var count = platformKey === 'x' ? graphemeCount(s.replace(URL_RE, '')) + urls * X_LINK : graphemeCount(s);
        var limit = p ? p.limit : 0, hashtags = matches(HASH_RE, s), hmax = p ? p.hashtag_max : 0;
        return {
            count: count,
            limit: limit,
            over: limit > 0 && count > limit,
            foldAt: p ? p.fold : 0,
            hashtags: hashtags,
            hashtagsOver: hmax > 0 && hashtags > hmax,
            hasUrl: urls > 0
        };
    }

    /** Non-blocking warnings for each selected platform, in the given order (each platform once). */
    function captionWarnings(text, platformKeys) {
        var out = [], seen = {};
        (platformKeys || []).forEach(function (k) {
            var p = own(PLATFORMS, k);
            if (!p || hasOwn.call(seen, k)) return;
            seen[k] = true;
            var c = captionCount(text, k);
            if (c.over) {
                out.push({ platform: k, kind: 'over', text: p.label + ': ' + thousands(c.count) + ' / ' + thousands(c.limit) +
                    ' characters — ' + thousands(c.count - c.limit) + ' over.' });
            }
            if (c.hashtagsOver) {
                out.push({ platform: k, kind: 'hashtags', text: p.label + ': ' + c.hashtags + ' hashtags — the limit is ' + p.hashtag_max + '.' });
            }
            if (c.hasUrl && p.link_hint) out.push({ platform: k, kind: 'link', text: MSG_LINK });
        });
        return out;
    }

    /** Replace text[selStart, selEnd) with insert; the caret lands after the insert. */
    function insertAt(text, selStart, selEnd, insert) {
        var s = str(text), ins = str(insert), len = s.length;
        var a = Number(selStart), b = Number(selEnd);
        a = isFinite(a) ? Math.min(Math.max(Math.trunc(a), 0), len) : len;
        b = isFinite(b) ? Math.min(Math.max(Math.trunc(b), 0), len) : a;
        if (b < a) { var t = a; a = b; b = t; }
        return { text: s.slice(0, a) + ins + s.slice(b), caret: a + ins.length };
    }

    function cleanTag(t) {
        var v = t && typeof t === 'object' ? t.tag : t;
        return str(v).trim().replace(/^#+/, '').trim();
    }

    /** ['Amtgard', '#Spring'] -> '#Amtgard #Spring' (no blanks, no case-insensitive repeats). */
    function hashtagLine(tags) {
        var out = [], seen = {};
        (tags || []).forEach(function (t) {
            var v = cleanTag(t), k = v.toLowerCase();
            if (!v || hasOwn.call(seen, k)) return;
            seen[k] = true;
            out.push('#' + v);
        });
        return out.join(' ');
    }

    /**
     * The caption Insert menu, in order: the linked event's facts
     * (ImpPlanAnchor::eventFacts), the group's names (facts, then the brand's
     * spellings), the brand's required hashtags, its other hashtags, then the
     * campaign's. Offered, never forced (brand guarantee 6).
     */
    function insertChoices(facts, brand, campaign) {
        var out = [], f = facts || {}, groupSeen = {}, tagSeen = {};
        [['Name', 'Event name'], ['DateLabel', 'Event date'], ['Place', 'Place'], ['Price', 'Price'], ['Url', 'Event page link']].forEach(function (r) {
            var v = str(f[r[0]]).trim();
            if (v) out.push({ label: r[1], value: v });
        });
        var scope = (brand && brand.scope) || {};
        // A name already offered is not offered twice (facts' GroupName is usually the brand's fullName).
        [[f.GroupName, 'Group name'], [scope.fullName || scope.name, 'Group name'], [scope.shortName, 'Short name']].forEach(function (r) {
            var v = str(r[0]).trim();
            if (!v || hasOwn.call(groupSeen, v)) return;
            groupSeen[v] = true;
            out.push({ label: r[1], value: v });
        });
        function addTag(t, suffix) {
            var v = cleanTag(t), k = v.toLowerCase();
            if (!v || hasOwn.call(tagSeen, k)) return;
            tagSeen[k] = true;
            out.push({ label: '#' + v + suffix, value: '#' + v });
        }
        var brandTags = (brand && brand.words && brand.words.hashtags) || [];
        brandTags.forEach(function (t) { if (t && t.required) addTag(t, ' (required)'); });
        brandTags.forEach(function (t) { if (t && !t.required) addTag(t, ''); });
        ((campaign && campaign.Hashtags) || []).forEach(function (t) { addTag(t, ' (campaign)'); });
        return out;
    }

    // ---- status ----

    // PHP trim()'s default set, so a blank caption is blank on both sides.
    var PHP_TRIM = /^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g;

    /**
     * The one thing to do next with an Item (ImpPlanItem::nextStep): '' when
     * closed, 'do' for work that is not a post, 'ok' while an officer decides,
     * 'post' once Ready, else what a Draft needs: 'caption', 'image', 'ready'.
     */
    function nextStep(item) {
        var it = item || {}, status = str(it.Status);
        if (status === 'posted' || status === 'done' || status === 'skipped') return '';
        if (str(it.Type) !== 'social') return 'do';
        if (status === 'awaiting_ok') return 'ok';
        if (status !== 'draft') return 'post';
        if (str(it.Caption).replace(PHP_TRIM, '') === '') return 'caption';
        return readyProblems(it).length ? 'image' : 'ready';
    }

    /**
     * Why a post can't be Ready yet (ImpPlanItem::readyProblems): a blank
     * caption, and no usable image (nor "Image ready elsewhere") while some
     * selected channel's platform needs one. Accepts the shared fixture shape
     * {caption, platforms, usableImages, imageElsewhere} or an Item from
     * ImpPlanItem::get ({Caption, Channels[{Platform}], Assets[{Kind, Blocked, Gone}], ImageElsewhere}).
     */
    function readyProblems(item) {
        var it = item || {}, caption, platforms, usable, elsewhere;
        if ('caption' in it || 'platforms' in it) {
            caption = it.caption;
            platforms = it.platforms || [];
            usable = Number(it.usableImages) || 0;
            elsewhere = truthy(it.imageElsewhere);
        } else {
            caption = it.Caption;
            platforms = (it.Channels || []).map(function (c) { return c && c.Platform; });
            usable = (it.Assets || []).filter(function (a) { return a && a.Kind === 'image' && !truthy(a.Blocked) && !truthy(a.Gone); }).length;
            elsewhere = truthy(it.ImageElsewhere);
        }
        var out = [];
        if (str(caption).replace(PHP_TRIM, '') === '') out.push(MSG_CAPTION);
        var needsImage = platforms.some(function (k) { var p = own(PLATFORMS, k); return !!(p && p.needs_image); });
        if (needsImage && usable < 1 && !elsewhere) out.push(MSG_IMAGE);
        return out;
    }

    /** The statuses a person may choose next for an item of this type: [{key, label, icon}]. */
    function nextStatuses(type, status) {
        var t = own(TYPES, type);
        var keys = t ? own(NEXT[t.family], status) : null;
        return (keys || []).map(function (k) { return { key: k, label: STATUS[k].label, icon: STATUS[k].icon }; });
    }

    // ---- planning ----

    /** -56 -> '8 weeks before', -10 -> '10 days before', 0 -> 'Day of', 7 -> '1 week after'. */
    function offsetLabel(days) {
        var n = Math.trunc(Number(days)) || 0;
        if (n === 0) return 'Day of';
        var a = Math.abs(n), q = a % 7 === 0 ? a / 7 : a;
        var unit = a % 7 === 0 ? (q === 1 ? 'week' : 'weeks') : (q === 1 ? 'day' : 'days');
        return q + ' ' + unit + (n < 0 ? ' before' : ' after');
    }

    /** Runs of at least min consecutive days inside [start, end] with no date from dates: [{from, to, days}]. */
    function gaps(start, end, dates, min) {
        var s = toNum(start), e = toNum(end), m = min === undefined ? GAP_DAYS : Math.max(1, Math.trunc(Number(min)) || 1);
        if (s === null || e === null || e < s) return [];
        var used = {};
        (dates || []).forEach(function (d) { var z = toNum(str(d).slice(0, 10)); if (z !== null) used[z] = true; });
        var out = [], runFrom = null;
        for (var z = s; z <= e + 1; z++) {
            var empty = z <= e && !used[z];
            if (empty && runFrom === null) runFrom = z;
            if (!empty && runFrom !== null) {
                if (z - runFrom >= m) out.push({ from: fromNum(runFrom), to: fromNum(z - 1), days: z - runFrom });
                runFrom = null;
            }
        }
        return out;
    }

    function intIn(v, lo, hi) {
        var n = Number(v);
        return Number.isInteger(n) && n >= lo && n <= hi ? n : null;
    }

    /**
     * The dates a repeat rule makes inside [from, to] (ImpPlanSeries::occurrences).
     * rule: {Rule: 'weekly'|'every_n_weeks'|'monthly_weekday'|'monthly_day',
     *        Weekday (ISO 1 = Mon … 7 = Sun), IntervalWeeks (1–12, every_n_weeks),
     *        WeekOfMonth (1–4, 5 = last), MonthDay (1–31; past a short month's
     *        end, its last day), Start, Until (optional 'YYYY-MM-DD' bounds)}.
     * every_n_weeks counts its weeks from the first Weekday on or after Start
     * (from, when there is no Start). A bad rule or range is [].
     */
    function occurrences(rule, from, to) {
        if (!rule || typeof rule !== 'object') return [];
        var f = toNum(from), t = toNum(to);
        if (f === null || t === null) return [];
        var start = null, until = null;
        if (str(rule.Start) !== '') { start = toNum(rule.Start); if (start === null) return []; }
        if (str(rule.Until) !== '') { until = toNum(rule.Until); if (until === null) return []; }
        var lo = start === null ? f : Math.max(f, start), hi = until === null ? t : Math.min(t, until);
        if (lo > hi) return [];
        var out = [], kind = rule.Rule, wd, z;

        if (kind === 'weekly' || kind === 'every_n_weeks') {
            wd = intIn(rule.Weekday, 1, 7);
            var n = kind === 'weekly' ? 1 : intIn(rule.IntervalWeeks, 1, 12);
            if (wd === null || n === null) return [];
            var target = wd % 7, step = 7 * n;
            var origin = start === null ? f : start;
            var anchor = origin + ((target - dow(origin) + 7) % 7);
            z = anchor >= lo ? anchor : anchor + Math.ceil((lo - anchor) / step) * step;
            for (; z <= hi; z += step) out.push(fromNum(z));
            return out;
        }
        if (kind !== 'monthly_weekday' && kind !== 'monthly_day') return [];
        var wom = null, md = null;
        if (kind === 'monthly_weekday') {
            wd = intIn(rule.Weekday, 1, 7);
            wom = intIn(rule.WeekOfMonth, 1, 5);
            if (wd === null || wom === null) return [];
        } else {
            md = intIn(rule.MonthDay, 1, 31);
            if (md === null) return [];
        }
        var c = civil(lo), last = civil(hi), y = c.y, m = c.m;
        while (y < last.y || (y === last.y && m <= last.m)) {
            var dim = daysInMonth(y, m);
            if (md !== null) {
                z = dayNumber(y, m, Math.min(md, dim));
            } else if (wom < 5) {
                var first = dayNumber(y, m, 1);
                z = first + ((wd % 7 - dow(first) + 7) % 7) + 7 * (wom - 1);
            } else {
                var end = dayNumber(y, m, dim);
                z = end - ((dow(end) - wd % 7 + 7) % 7);
            }
            if (z >= lo && z <= hi) out.push(fromNum(z));
            if (++m > 12) { m = 1; y++; }
        }
        return out;
    }

    function hintMatch(part, platformKey) {
        var p = own(PLATFORMS, platformKey);
        if (!p) return false;
        if (part === 'feed') return p.feed;
        if (part === 'story') return p.story;
        if (part === 'discord') return platformKey === 'discord';
        if (part === 'group') return platformKey === 'facebook_group';
        return false;
    }
    /** A template's channel hint ('feed', 'story', 'discord', 'group', 'feed+discord', 'none', …) -> channel ids, in channel order. */
    function resolveChannels(hint, channels) {
        var parts = str(hint).split('+').map(function (x) { return x.trim(); }).filter(Boolean);
        if (!parts.length) return [];
        return (channels || []).filter(function (ch) {
            return ch && parts.some(function (part) { return hintMatch(part, ch.Platform); });
        }).map(function (ch) { return Number(ch.ChannelId); });
    }

    /** The image sizes a post needs: its own suggested size first, then each channel's default size (the platform's when the row has none), distinct. */
    function sizesNeeded(channels, detailsSize) {
        var out = [];
        function add(k) { k = str(k); if (k && out.indexOf(k) < 0) out.push(k); }
        add(detailsSize);
        (channels || []).forEach(function (ch) {
            if (!ch) return;
            if (ch.DefaultSize != null) { add(ch.DefaultSize); return; }
            var p = own(PLATFORMS, ch.Platform);
            if (p) add(p.default_size);
        });
        return out;
    }

    /** A CSV cell that a spreadsheet would read as a formula gets a leading apostrophe. */
    function csvSafe(s) {
        var v = str(s);
        return /^[=+\-@\t\r]/.test(v) ? "'" + v : v;
    }

    return {
        PLATFORMS: PLATFORMS,
        TYPES: TYPES,
        STATUS: STATUS,
        WEEK_START: WEEK_START,
        parseDate: parseDate,
        fmtDate: fmtDate,
        addDays: addDays,
        diffDays: diffDays,
        weekdayOf: weekdayOf,
        weekStart: weekStart,
        monthStart: monthStart,
        monthGrid: monthGrid,
        weekDays: weekDays,
        placeChips: placeChips,
        sortChips: sortChips,
        chipLabel: chipLabel,
        fmtWhen: fmtWhen,
        zoneNote: zoneNote,
        localDate: localDate,
        isPast: isPast,
        isPastDue: isPastDue,
        captionCount: captionCount,
        captionWarnings: captionWarnings,
        insertAt: insertAt,
        insertChoices: insertChoices,
        hashtagLine: hashtagLine,
        readyProblems: readyProblems,
        nextStep: nextStep,
        nextStatuses: nextStatuses,
        offsetLabel: offsetLabel,
        gaps: gaps,
        occurrences: occurrences,
        resolveChannels: resolveChannels,
        sizesNeeded: sizesNeeded,
        moveTarget: moveTarget,
        csvSafe: csvSafe
    };
});
