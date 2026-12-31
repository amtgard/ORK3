/*
 * EvmCore: pure logic for Event Mode (the attendee app). No DOM.
 * Depends on EvBoardCore (evb-core.js), loaded first in the browser.
 * Schedule times are naive 'Y-m-d H:i' strings; nowNaive (the device wall clock)
 * and icsStamp (UTC) are the only functions that read a Date.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(require('../event-board/evb-core.js'));
    } else {
        root.EvmCore = factory(root.EvBoardCore);
    }
})(this, function (EB) {
    'use strict';

    var DAY_MIN = 1440;
    var BOARD_START = 300;
    var FEAST = 'Feast and Food';
    var WD = ['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'];

    function pad2(n) { return (n < 10 ? '0' : '') + n; }

    function nowNaive(d) {
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()) +
            ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }

    // Absolute minutes since the epoch day for a naive string, or null.
    function absMin(naive) {
        var p = EB.parseNaive(naive);
        return p ? EB.diffDays('1970-01-01', p.day) * DAY_MIN + p.min : null;
    }

    // First and last day of an occurrence, as IsRunning reads them.
    function window_(start, end) {
        var s = EB.parseNaive(start);
        if (!s) return null;
        var e = EB.parseNaive(end);
        var last = e && absMin(end) >= absMin(start) ? e.day : s.day;
        return { first: s.day, last: last };
    }

    function isRunning(start, end, now) {
        var w = window_(start, end), n = absMin(now);
        if (!w || n === null) return false;
        var lo = EB.diffDays('1970-01-01', w.first) * DAY_MIN;
        var hi = (EB.diffDays('1970-01-01', w.last) + 1) * DAY_MIN + BOARD_START;
        return n >= lo && n < hi;
    }

    function eventState(start, end, now) {
        if (isRunning(start, end, now)) return 'live';
        var w = window_(start, end), n = absMin(now);
        if (w && n !== null && n < EB.diffDays('1970-01-01', w.first) * DAY_MIN) return 'upcoming';
        return 'ended';
    }

    function boardToday(now) {
        var p = EB.parseNaive(now);
        if (!p) return '';
        return p.min < BOARD_START ? EB.addDays(p.day, -1) : p.day;
    }

    function dayIndex(start, end, now) {
        if (!isRunning(start, end, now)) return null;
        var days = EB.eventDays(start, end);
        if (!days.length) days = [EB.parseNaive(start).day];
        var n = EB.diffDays(days[0], boardToday(now)) + 1;
        n = Math.max(1, Math.min(days.length, n));
        return { n: n, of: days.length };
    }

    function upcomingLabel(start, now) {
        var s = EB.parseNaive(start), n = EB.parseNaive(now);
        if (!s || !n) return '';
        var d = EB.diffDays(n.day, s.day);
        if (d <= 0) return 'TODAY';
        if (d === 1) return 'TOMORROW';
        if (d <= 6) return 'STARTS ' + WD[new Date(Date.UTC(+s.day.slice(0, 4), +s.day.slice(5, 7) - 1, +s.day.slice(8))).getUTCDay()];
        return 'IN ' + d + ' DAYS';
    }

    function days(payload) {
        var ev = (payload && payload.Event) || {};
        return EB.eventDays(ev.Start, ev.End);
    }

    // The first event day with anything on it (day 1 when nothing is scheduled at all).
    function firstDay(payload) {
        var list = days(payload), sched = (payload && payload.Schedule) || [];
        for (var i = 0; i < list.length; i++) {
            var d = agendaDay(sched, list[i], {});
            if (d.allDay.length || d.groups.length) return list[i];
        }
        return list[0] || '';
    }

    function fold(s) {
        return String(s == null ? '' : s).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    function cmpTitle(a, b) {
        var x = fold(a), y = fold(b);
        return x < y ? -1 : x > y ? 1 : 0;
    }

    function hasCat(item, cats) {
        return cats.indexOf(item.Category) >= 0 || cats.indexOf(item.SecondaryCategory) >= 0;
    }

    function leadsOf(item, id) {
        return (item.Leads || []).some(function (l) { return +l.MundaneId === +id; });
    }

    function groupLabel(min) {
        var w = ((min % DAY_MIN) + DAY_MIN) % DAY_MIN;
        if (w === 720) return 'NOON';
        return EB.fmtTime(min).toUpperCase();
    }

    function agendaDay(schedule, day, opts) {
        opts = opts || {};
        var cats = opts.cats || [], pins = (opts.pins || []).map(Number);
        var allDay = [], byMin = {};
        (schedule || []).forEach(function (item) {
            if (cats.length && !hasCat(item, cats)) return;
            if (opts.mine && !leadsOf(item, opts.meId)) return;
            if (opts.pinned && pins.indexOf(+item.EventScheduleId) < 0) return;
            EB.segments(item).forEach(function (sg) {
                if (sg.day !== day) return;
                var ongoing = EB.isOngoing(item);
                var row = {
                    item: item,
                    start: { day: sg.day, min: sg.startMin },
                    end: { day: sg.day, min: sg.endMin },
                    span: EB.fmtSpan(sg.day, sg.startMin, sg.endMin),
                    ongoing: ongoing
                };
                if (ongoing) allDay.push(row);
                else (byMin[sg.startMin] = byMin[sg.startMin] || []).push(row);
            });
        });
        function byStart(a, b) { return (a.start.min - b.start.min) || cmpTitle(a.item.Title, b.item.Title); }
        allDay.sort(byStart);
        var groups = Object.keys(byMin).map(Number).sort(function (a, b) { return a - b; }).map(function (m) {
            return { min: m, label: groupLabel(m), rows: byMin[m].sort(byStart) };
        });
        return { allDay: allDay, groups: groups };
    }

    function search(schedule, q) {
        var needle = fold(q).trim();
        if (!needle) return [];
        var rows = [];
        (schedule || []).forEach(function (item) {
            var hay = fold([item.Title, item.Location, item.Description, item.Category, item.SecondaryCategory]
                .concat((item.Leads || []).map(function (l) { return l.Persona; })).join('\n'));
            if (hay.indexOf(needle) < 0) return;
            var sg = EB.segments(item)[0];
            if (!sg) return;
            rows.push({
                item: item,
                start: { day: sg.day, min: sg.startMin },
                end: { day: sg.day, min: sg.endMin },
                span: EB.fmtSpan(sg.day, sg.startMin, sg.endMin),
                ongoing: EB.isOngoing(item)
            });
        });
        rows.sort(function (a, b) {
            return (a.start.day < b.start.day ? -1 : a.start.day > b.start.day ? 1 : 0) ||
                (a.start.min - b.start.min) || cmpTitle(a.item.Title, b.item.Title);
        });
        return rows;
    }

    function categoriesPresent(schedule, order) {
        var seen = {};
        (schedule || []).forEach(function (it) {
            if (it.Category) seen[it.Category] = true;
            if (it.SecondaryCategory) seen[it.SecondaryCategory] = true;
        });
        var names = Array.isArray(order) ? order : Object.keys(order || {});
        var out = names.filter(function (n) { return seen[n]; });
        Object.keys(seen).sort().forEach(function (n) { if (out.indexOf(n) < 0) out.push(n); });
        return out;
    }

    function byStartItems(list) {
        return list.slice().sort(function (a, b) {
            return ((absMin(a.StartTime) || 0) - (absMin(b.StartTime) || 0)) || cmpTitle(a.Title, b.Title);
        });
    }

    function meals(schedule) {
        return byStartItems((schedule || []).filter(function (it) {
            return it.Category === FEAST || it.SecondaryCategory === FEAST;
        }));
    }

    function myDuties(schedule, meId) {
        return byStartItems((schedule || []).filter(function (it) { return leadsOf(it, meId); }));
    }

    function pinned(schedule, pinIds) {
        var pins = (pinIds || []).map(Number);
        return byStartItems((schedule || []).filter(function (it) { return pins.indexOf(+it.EventScheduleId) >= 0; }));
    }

    function nextMeal(schedule, now) {
        var n = absMin(now);
        if (n === null) return null;
        var list = meals(schedule);
        for (var i = 0; i < list.length; i++) {
            var e = absMin(list[i].EndTime);
            var s = absMin(list[i].StartTime);
            if (s === null) continue;
            if ((e === null ? s : Math.max(e, s)) > n) return list[i];
        }
        return null;
    }

    function rosterFilter(roster, o) {
        o = o || {};
        var q = fold(o.q || '').trim(), mode = o.mode || 'all';
        var out = (roster || []).filter(function (r) {
            if (q && fold([r.Persona, r.ParkName, r.ParkAbbr, r.KingdomAbbr].filter(Boolean).join('\n')).indexOf(q) < 0) return false;
            if (mode === 'today') return isHereToday(r, o.today);
            if (mode === 'staff') return !!r.IsStaff;
            if (mode === 'park') {
                return !!o.park && r.ParkAbbr === o.park.ParkAbbr && r.KingdomAbbr === o.park.KingdomAbbr;
            }
            return true;
        });
        return out.sort(function (a, b) { return cmpTitle(a.Persona, b.Persona); });
    }

    // Why the People list is empty: the search text when there is one, else the filter chip.
    function peopleEmptyTitle(q, mode, st) {
        var over = st === 'ended';
        if (String(q || '').trim()) return 'No one matches \u201C' + q + '\u201D.';
        if (mode === 'park') return over ? 'No one from your park signed in.' : 'No one from your park is signed in yet.';
        if (mode === 'today') return over ? 'No one signed in today.' : 'No one has signed in today yet.';
        if (mode === 'staff') return over ? 'No staff signed in.' : 'No staff are signed in yet.';
        return 'No one to show.';
    }

    function letterOf(persona) {
        var c = fold(String(persona || '').trim()).charAt(0).toUpperCase();
        return c >= 'A' && c <= 'Z' ? c : '#';
    }

    // On site today: online-only attendance rows are not 'here'.
    function isHereToday(r, today) {
        return r.LastDate === today && !r.Online;
    }

    function hereToday(roster, today) {
        return (roster || []).filter(function (r) { return isHereToday(r, today); }).length;
    }

    // ---- item timing. A missing or non-positive EndTime makes a point item that stays
    // relevant until StartTime + POINT_GRACE minutes.
    var POINT_GRACE = 30;

    function itemEndAbs(item) {
        var s = absMin(item && item.StartTime);
        if (s === null) return null;
        var e = absMin(item.EndTime);
        return e !== null && e > s ? e : s + POINT_GRACE;
    }

    function itemOn(item, now) {
        var s = absMin(item && item.StartTime), e = itemEndAbs(item), n = absMin(now);
        return s !== null && n !== null && s <= n && n < e;
    }

    function itemPast(item, now) {
        var e = itemEndAbs(item), n = absMin(now);
        return e !== null && n !== null && e <= n;
    }

    function isUpcomingOrOngoing(item, now) {
        var e = itemEndAbs(item), n = absMin(now);
        return e !== null && n !== null && e > n;
    }

    // Rows (agendaDay shape) for the first timed items after now on the board days after
    // boardToday(now), up to max, skipping ids in `skip`. Each row carries showDay.
    function laterRows(schedule, now, evStart, evEnd, max, skip) {
        var n = absMin(now), today = boardToday(now), out = [];
        if (n === null || !today) return out;
        var ids = (skip || []).map(Number);
        var list = EB.eventDays(evStart, evEnd);
        for (var i = 0; i < list.length && out.length < max; i++) {
            if (list[i] <= today) continue;
            var d = agendaDay(schedule, list[i], {});
            [].concat.apply([], d.groups.map(function (g) { return g.rows; })).forEach(function (r) {
                if (out.length >= max || r.ongoing) return;
                var s = absMin(r.item.StartTime);
                if (s === null || s <= n || ids.indexOf(+r.item.EventScheduleId) >= 0) return;
                ids.push(+r.item.EventScheduleId);
                r.showDay = true;
                out.push(r);
            });
        }
        return out;
    }

    // Whether anything in the schedule still starts after now.
    function anythingLeft(schedule, now) {
        var n = absMin(now);
        return n !== null && (schedule || []).some(function (it) { return isUpcomingOrOngoing(it, now); });
    }

    // ---- offline snapshot record (localStorage). Me.Dietary is never persisted.
    var SNAP_VER = 2;
    var SNAP_TTL = 3 * 86400000;

    // A hidden roster is never persisted. A dropped roster also drops RosterRev, so the
    // next poll sends rrev='' and the server resends the roster.
    function snapPayload(payload, dropRoster) {
        var out = Object.assign({}, payload);
        if (out.Me) { out.Me = Object.assign({}, out.Me); delete out.Me.Dietary; }
        if (out.RosterHidden) { out.Roster = []; out.RosterRev = ''; delete out.RosterDropped; }
        else if (dropRoster) { out.Roster = []; out.RosterRev = ''; out.RosterDropped = true; }
        return out;
    }

    function snapRecord(payload, uid, atMs, dropRoster) {
        return { v: SNAP_VER, uid: +uid, at: atMs, exp: atMs + SNAP_TTL, payload: snapPayload(payload, dropRoster) };
    }

    // A record is usable only for the same user, same schema version and before expiry.
    function snapValid(rec, uid, nowMs) {
        if (!rec || rec.v !== SNAP_VER || !rec.payload || !+uid) return false;
        if (+rec.uid !== +uid) return false;
        var me = rec.payload.Me;
        if (!me || +me.MundaneId !== +uid) return false;
        return typeof rec.exp === 'number' && nowMs < rec.exp;
    }

    function initials(persona) {
        var w = String(persona || '').trim().split(/\s+/).filter(Boolean);
        if (!w.length) return '?';
        var chars = function (s) { return Array.from(s); };
        if (w.length === 1) return chars(w[0]).slice(0, 2).join('').toUpperCase();
        return (chars(w[0])[0] + chars(w[w.length - 1])[0]).toUpperCase();
    }

    // Lead names for a row. In a list of the viewer's own duties the viewer is "You" (and
    // dropped entirely when they lead alone), so their own name never repeats on every row.
    // Others: "A, B" or "A, B +n".
    function leadLabel(leads, meId, max) {
        leads = leads || [];
        max = max || 2;
        var mine = meId ? leads.filter(function (l) { return +l.MundaneId === +meId; }).length > 0 : false;
        var others = mine ? leads.filter(function (l) { return +l.MundaneId !== +meId; }) : leads;
        if (mine && !others.length) return '';
        var room = mine ? max - 1 : max;
        if (room < 1) room = 1;
        var names = others.slice(0, room).map(function (l) { return l.Persona; });
        if (mine) names.unshift('You');
        return names.join(', ') + (others.length > room ? ' +' + (others.length - room) : '');
    }

    // "Sat 11:30a–12:30p": weekday of the BOARD day (5am rule, as in the Agenda) + the span.
    function dayTime(day, span) {
        var d = EB.dayLabel(day);
        return (d ? d.slice(0, 3) + ' ' : '') + span;
    }

    // Avatar tone 0..7, stable for a persona across reloads and devices (FNV-1a over the
    // folded name). The palette lives in event-mode.css (.evm-avatar[data-c]).
    function avatarTone(persona) {
        var s = fold(persona), h = 2166136261;
        for (var i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 16777619) >>> 0; }
        // FNV's low bits only see the characters' low bits: fold the high bits down first.
        h ^= h >>> 16; h = Math.imul(h, 0x45d9f3b) >>> 0; h = (h ^ (h >>> 16)) >>> 0;
        return h % 8;
    }

    // Masthead only: "The Kingdom of Crystal Groves" -> "Crystal Groves" (full names elsewhere).
    function shortHost(name) {
        var s = String(name == null ? '' : name).trim();
        var t = s.replace(/^(the\s+)?(kingdom|principality|grand\s+duchy)\s+of\s+(the\s+)?/i, '');
        return t || s;
    }

    // Venue address, once: Address often already carries the city ("1 Rd, Clear Brook, VA ...").
    function venueLine(v) {
        v = v || {};
        var addr = String(v.Address || '').trim();
        var city = [v.City, [v.Province, v.PostalCode].filter(Boolean).join(' ')].filter(Boolean).join(', ');
        if (addr && v.City && fold(addr).indexOf(fold(v.City)) >= 0) return addr;
        return [addr, city].filter(Boolean).join(', ');
    }

    // "A, B" ; more than max -> "A +2". Returns { shown: [...], more: n }.
    function namesShort(list, max) {
        list = list || [];
        max = max || 2;
        if (list.length <= max) return { shown: list.slice(), more: 0 };
        return { shown: list.slice(0, 1), more: list.length - 1 };
    }

    // Diet glyphs for a meal's free-text Dietary line. Only icons in FontAwesome 7 Free; no
    // "contains meat" tag (free text like "meat-free" would invert it).
    // Returns [{ key, icon, label }] in a fixed order; `all` is true when every
    // comma/semicolon/slash-separated part of the text was recognised (so the raw text can be omitted).
    var DIET_TAGS = [
        ['vegan', 'fa-seedling', 'Vegan', /\bvegan\b/i],
        ['vegetarian', 'fa-leaf', 'Vegetarian', /\bveg(etarian|gie|gy)?\b(?!an)/i],
        ['gluten', 'fa-wheat-awn-circle-exclamation', 'Gluten-free', /\b(gluten[\s-]*free|gf|celiac|coeliac|no gluten)\b/i],
        ['dairy', 'fa-cheese', 'Dairy-free', /\b(dairy[\s-]*free|lactose[\s-]*free|no dairy|df)\b/i]
    ];
    function dietGlyphs(text) {
        var s = String(text == null ? '' : text).trim();
        if (!s) return { tags: [], all: false };
        var tags = [];
        DIET_TAGS.forEach(function (d) {
            if (d[3].test(s)) tags.push({ key: d[0], icon: d[1], label: d[2] });
        });
        var parts = s.split(/[,;\/\u00b7]+/).map(function (x) { return x.trim(); }).filter(Boolean);
        var all = !!tags.length && parts.every(function (pt) { return DIET_TAGS.some(function (d) { return d[3].test(pt) && pt.replace(d[3], '').replace(/[\s.-]+/g, '') === ''; }); });
        return { tags: tags, all: all };
    }

    function linkify(text) {
        var s = String(text == null ? '' : text), out = [], last = 0, m;
        var re = /https?:\/\/[^\s<>"]+/gi;
        while ((m = re.exec(s))) {
            var url = m[0].replace(/[.,;:!?]+$/, '');
            if (!/^https?:\/\/[^\s\/]/i.test(url)) continue;
            if (m.index > last) out.push({ t: 'text', v: s.slice(last, m.index) });
            out.push({ t: 'link', v: url });
            last = m.index + url.length;
            re.lastIndex = last;
        }
        if (last < s.length) out.push({ t: 'text', v: s.slice(last) });
        return out;
    }

    function money(cost) {
        if (cost === null || cost === undefined || cost === '') return '';
        var n = Number(cost);
        if (!isFinite(n)) return '';
        if (n === 0) return 'Free';
        return Math.round(n * 100) % 100 === 0 ? '$' + Math.round(n) : '$' + n.toFixed(2);
    }

    function icsText(s) {
        return String(s == null ? '' : s).replace(/\\/g, '\\\\').replace(/;/g, '\\;').replace(/,/g, '\\,')
            .replace(/\r\n|\r|\n/g, '\\n');
    }

    function icsTime(naive) {
        var p = EB.parseNaive(naive);
        if (!p) return '';
        var n = EB.toNaive(p.day, p.min);
        return n.slice(0, 4) + n.slice(5, 7) + n.slice(8, 10) + 'T' + n.slice(11, 13) + n.slice(14, 16) + '00';
    }

    function icsStamp(d) {
        return d.toISOString().slice(0, 19).replace(/[-:]/g, '') + 'Z';
    }

    function utf8Len(cp) {
        var c = cp.codePointAt(0);
        return c < 0x80 ? 1 : c < 0x800 ? 2 : c < 0x10000 ? 3 : 4;
    }

    // Fold at 75 octets: continuation lines begin with one space (counted).
    function foldLine(line) {
        var out = [], cur = '', len = 0, limit = 75;
        Array.from(line).forEach(function (ch) {
            var l = utf8Len(ch);
            if (len + l > limit) { out.push(cur); cur = ' '; len = 1; }
            cur += ch; len += l;
        });
        out.push(cur);
        return out.join('\r\n');
    }

    function buildIcs(o) {
        o = o || {};
        var stamp = icsStamp(o.now || new Date());
        var lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:' + (o.prodId || '-//Amtgard ORK//Event Mode//EN'),
            'CALSCALE:GREGORIAN'];
        (o.items || []).forEach(function (it) {
            var s = EB.parseNaive(it.start);
            if (!s) return;
            var e = EB.parseNaive(it.end);
            var endStr = e && absMin(it.end) > absMin(it.start) ? it.end : EB.toNaive(s.day, s.min + 60);
            lines.push('BEGIN:VEVENT', 'UID:' + it.uid, 'DTSTAMP:' + stamp,
                'DTSTART:' + icsTime(it.start), 'DTEND:' + icsTime(endStr), 'SUMMARY:' + icsText(it.title));
            if (it.location) lines.push('LOCATION:' + icsText(it.location));
            if (it.description) lines.push('DESCRIPTION:' + icsText(it.description));
            if (it.url) lines.push('URL:' + it.url);
            lines.push('END:VEVENT');
        });
        lines.push('END:VCALENDAR');
        return lines.map(foldLine).join('\r\n') + '\r\n';
    }

    function slug(name) {
        return fold(name).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    }

    function rosterRevOf(x) {
        return x && x.RosterRev != null ? String(x.RosterRev) : '';
    }

    // A hidden roster carries no rows, whatever arrived with it.
    function hideRoster(p) {
        if (p.RosterHidden) { p.Roster = []; p.RosterRev = ''; delete p.RosterDropped; }
        return p;
    }

    // The payload once the server says this browser is logged out: the public event only.
    function signedOut(p) {
        return Object.assign({}, p, { Me: null, Others: [], Roster: [], RosterRev: '', RosterHidden: true });
    }

    // Full: the response's Payload (Rev, RosterRev, RosterHidden may also sit at top level).
    // Delta: Counts, Me, Others, Rev, RosterRev, and Roster only when the roster changed;
    // an absent Roster key keeps the existing roster. An absent RosterHidden keeps the
    // previous value, except that a roster whose RosterRev drops to '' is read as hidden.
    function mergeSnapshot(payload, resp) {
        if (!resp) return payload;
        if (resp.Full) {
            if (!resp.Payload) return resp.Payload;
            var full = Object.assign({}, resp.Payload);
            if (resp.Rev) full.Rev = resp.Rev;
            if (resp.RosterRev !== undefined && full.RosterRev === undefined) full.RosterRev = resp.RosterRev;
            if (resp.RosterHidden !== undefined && full.RosterHidden === undefined) full.RosterHidden = resp.RosterHidden;
            full.RosterRev = rosterRevOf(full);
            full.RosterHidden = !!full.RosterHidden;
            return hideRoster(full);
        }
        var out = Object.assign({}, payload);
        ['Counts', 'Me', 'Others'].forEach(function (k) {
            if (resp[k] !== undefined) out[k] = resp[k];
        });
        if (resp.Rev) out.Rev = resp.Rev;
        var prevRrev = rosterRevOf(payload);
        if (resp.RosterRev !== undefined) out.RosterRev = rosterRevOf(resp);
        if (resp.RosterHidden !== undefined) out.RosterHidden = !!resp.RosterHidden;
        else if (resp.RosterRev !== undefined && out.RosterRev === '' && prevRrev !== '') out.RosterHidden = true;
        if (resp.Roster !== undefined) {
            out.Roster = resp.Roster || [];
            delete out.RosterDropped;
            if (resp.RosterHidden === undefined && out.RosterRev !== '') out.RosterHidden = false;
        }
        out.RosterRev = rosterRevOf(out);
        out.RosterHidden = !!out.RosterHidden;
        return hideRoster(out);
    }

    // ---- sign-in copy (pure; the app renders it)

    // The toast for a sign-in redirect flag: '1' (today recorded) or 'class' (class changed only).
    function welcomeMessage(flag, me, eventName) {
        var cls = (me && me.ClassName) || 'a player';
        if (flag === '1') return 'You\u2019re signed in as ' + cls + '. Welcome to ' + (eventName || 'the event') + '!';
        if (flag === 'class') return 'Class updated to ' + cls + '. Today\u2019s sign-in is recorded by event staff.';
        return '';
    }

    // The welcome flag in a URL ('1', 'class' or '').
    function welcomeFlag(href) {
        var q = String(href || '').split('#')[0];
        var m = /[?&]welcome=([^&#]*)/.exec(q);
        var v = '';
        try { v = m ? decodeURIComponent(m[1]) : ''; } catch (x) { v = ''; }
        return v === '1' || v === 'class' ? v : '';
    }

    // href without the named query parameter; the hash is kept.
    function stripParam(href, name) {
        var s = String(href || ''), h = s.indexOf('#'), hash = h >= 0 ? s.slice(h) : '';
        var base = h >= 0 ? s.slice(0, h) : s;
        var re = new RegExp('([?&])' + name.replace(/[^\w]/g, '\\$&') + '=[^&]*(&|$)', 'g');
        base = base.replace(re, function (x, a, b) { return b ? a : ''; }).replace(/[?&]$/, '');
        return base + hash;
    }

    // The sign-in line on the status card: { text, sub } or null. today is the board day.
    // tone: 'ok' (signed in for today / the event) | 'warn' (needs action at gate) | '' (info).
    // The app draws the tone as an icon; the text carries no glyph of its own.
    function signinStatus(me, today, st) {
        if (!me) return null;
        var dates = (me.SignedInDates || []).slice().sort();
        if (dates.indexOf(today) >= 0) return { text: 'Signed in today as ' + (me.ClassName || 'a player'), sub: '', tone: 'ok' };
        if (me.SignedIn) {
            var last = dates.pop(), d = last ? ' (' + EB.dayLabel(last).slice(0, 3) + ')' : '';
            if (st === 'ended' || st === 'upcoming') return { text: 'Signed in' + d, sub: '', tone: 'ok' };
            return { text: 'Signed in earlier' + d + ' \u00b7 not counted today', sub: 'Scan at the gate or ask a staffer to sign in for today.', tone: 'warn' };
        }
        if (st === 'live') return { text: 'Not signed in yet', sub: 'Scan the sign-in code at gate, or ask a staffer.', tone: 'warn' };
        if (st === 'upcoming') return { text: 'Sign-in opens at the event', sub: '', tone: '' };
        return null;
    }

    // Today's paperwork rule: once the viewer is signed in for today RSVP is moot, so the
    // signed-in line recedes to a quiet row and no RSVP control is offered; RSVP is never
    // offered after the event has ended.
    function signedInToday(me, today) {
        return !!me && (me.SignedInDates || []).indexOf(today) >= 0;
    }
    function showRsvp(me, today, st) {
        return !!me && st !== 'ended' && !signedInToday(me, today);
    }

    // Wide mode (unfolded foldable, tablet, desktop): the ONE trigger shared with event-mode.css.
    // Landscape phones (too short) and the folded cover screen stay single-column.
    var WIDE_MQ = '(min-width: 720px) and (min-height: 480px)';

    // Where the tab indicator goes, from the active tab's box and its icon's box (both from
    // offsetLeft/Top/Width/Height; the icon's box is relative to the tab). Phone: a rule along
    // the top edge as wide as the tab. Wide (rail): the pill behind the icon.
    function tabInkBox(wide, tab, icon) {
        if (!tab) return null;
        if (!wide || !icon) return { x: tab.left, y: 0, w: tab.width, h: null };
        return { x: tab.left + icon.left, y: tab.top + icon.top, w: icon.width, h: icon.height };
    }

    // ---- Wide Agenda (master-detail) selection. Rows are agendaDay/search rows in list order.

    function itemStartAbs(item) { return absMin(item && item.StartTime); }

    // The item the detail pane opens on when nothing is selected yet. When the list is today's
    // (o.isToday): the item happening now, preferring one the viewer leads or pinned, then the
    // earliest-ending; else the next item to start. Otherwise (or if neither): the first row.
    function agendaDefaultSel(rows, now, o) {
        o = o || {};
        rows = rows || [];
        if (!rows.length) return null;
        var n = absMin(now), pins = (o.pins || []).map(Number);
        if (o.isToday && n !== null) {
            var on = rows.filter(function (r) { return itemOn(r.item, now); });
            if (on.length) {
                var mine = on.filter(function (r) {
                    return (o.meId && leadsOf(r.item, o.meId)) || pins.indexOf(+r.item.EventScheduleId) >= 0;
                });
                var pool = mine.length ? mine : on, best = pool[0];
                pool.forEach(function (r) { if (itemEndAbs(r.item) < itemEndAbs(best.item)) best = r; });
                return +best.item.EventScheduleId;
            }
            for (var i = 0; i < rows.length; i++) {
                var s = absMin(rows[i].item.StartTime);
                if (s !== null && s > n) return +rows[i].item.EventScheduleId;
            }
        }
        return +rows[0].item.EventScheduleId;
    }

    // Previous / Next through the shown list. list: [{ id, t }] in list order (t = start, abs
    // minutes). A selection that is not in the list (filtered out) steps by time from curT.
    // Returns { id, index, total } or null at either end.
    function agendaNeighbour(list, curId, dir, curT) {
        list = list || [];
        var i = -1, j = -1, k;
        for (k = 0; k < list.length; k++) if (+list[k].id === +curId) { i = k; break; }
        if (i >= 0) j = i + (dir < 0 ? -1 : 1);
        else if (curT === null || curT === undefined) j = dir < 0 ? -1 : 0;
        else if (dir < 0) { for (k = list.length - 1; k >= 0; k--) if (list[k].t < curT) { j = k; break; } }
        else { for (k = 0; k < list.length; k++) if (list[k].t > curT) { j = k; break; } }
        if (j < 0 || j >= list.length) return null;
        return { id: +list[j].id, index: j, total: list.length };
    }

    // What the detail pane shows after a re-render (tick, poll, filter change). A selection that
    // still exists always stays, highlighted only when its row is in the list. A deleted one falls
    // to the next row by time (else the previous, else `fallback`). Nothing selected: `fallback`.
    function agendaSelResolve(sel, selT, list, exists, fallback) {
        list = list || [];
        var has = function (id) { return id !== null && list.some(function (x) { return +x.id === +id; }); };
        if (sel !== null && sel !== undefined && exists) return { id: +sel, shown: has(sel), removed: false };
        var removed = sel !== null && sel !== undefined;
        var id = fallback === undefined ? null : fallback;
        if (removed) {
            var nb = agendaNeighbour(list, sel, 1, selT) || agendaNeighbour(list, sel, -1, selT);
            if (nb) id = nb.id;
        }
        return { id: id, shown: has(id), removed: removed };
    }

    // Day switch (wide Agenda): keep the selected item when it is on the new day, or when a
    // search is on (its results span every day). selDay null = the item is gone: re-default.
    function agendaKeepSelOnDay(selDay, day, searching) {
        if (searching) return true;
        return !!selDay && selDay === day;
    }

    // People counts line: "80 signed in · 30 here today · 21 going". Wide: the roster pane's
    // heading already reads "Signed in (80)", so the line leaves that count out. today: null on a
    // one-day event (no "here today").
    function peopleCountsLine(here, today, going, wide) {
        var parts = [];
        if (!wide) parts.push(here + ' signed in');
        if (today !== null && today !== undefined) parts.push(today + ' here today');
        parts.push(going + ' going');
        return parts.join(' \u00b7 ');
    }

    // The site map's places by name, each with its markers and its schedule items soonest
    // first. The server has already matched items to places (item.Place).
    function mapPlaces(payload) {
        var map = payload && payload.SiteMap;
        if (!map) return [];
        var by = Object.create(null), out = [];
        (map.Markers || []).forEach(function (m) {
            if (!by[m.Place]) { by[m.Place] = { name: m.Place, markers: [], items: [] }; out.push(by[m.Place]); }
            by[m.Place].markers.push(m);
        });
        (payload.Schedule || []).forEach(function (it) {
            if (it.Place && by[it.Place]) by[it.Place].items.push(it);
        });
        out.forEach(function (p) {
            p.items.sort(function (a, b) { return String(a.StartTime) < String(b.StartTime) ? -1 : String(a.StartTime) > String(b.StartTime) ? 1 : 0; });
        });
        return out.sort(function (a, b) { return a.name.localeCompare(b.name); });
    }

    // A place's items while the event is live: what is on or still to come (now: true when on),
    // and the finished ones apart. Before and after the event nothing is marked.
    function splitItems(items, now, live) {
        var out = { current: [], earlier: [] };
        (items || []).forEach(function (it) {
            if (live && itemPast(it, now)) out.earlier.push(it);
            else out.current.push({ item: it, now: !!live && itemOn(it, now) });
        });
        return out;
    }

    // One axis of the map's scroll after a zoom, keeping the point in the middle of the view
    // still. size: the stage's length; off: its margin inside the view (it is centred when narrower).
    function zoomScroll(scroll, view, size, off, size2, off2) {
        return (scroll + view / 2 - off) * size2 / size + off2 - view / 2;
    }

    // Which picture to load: the small one shows the whole map well enough, zooming needs detail.
    function mapPicture(sm, zoom) {
        return zoom <= 1 && sm.SmallUrl ? sm.SmallUrl : sm.Url;
    }

    // Marker labels without overlaps. Each marker: { ax, ay (its point), iw, ih (icon), lw, lh
    // (label), anchor, at: { left, top } (its usual label spot), selected }. A label goes in its
    // usual spot, else below, above, right or left of its icon, wherever it covers no other icon
    // or label; with no free spot it is hidden. Selected markers go first and always show.
    function placeLabels(markers, W, H) {
        var GAP = 3, M = 2, placed = [], out = [];
        function over(a, b) { return a.l < b.r && b.l < a.r && a.t < b.b && b.t < a.b; }
        function boxAt(m, p) { return { l: p.left, t: p.top, r: p.left + m.lw, b: p.top + m.lh }; }
        var pins = markers.map(function (m) {
            var t = m.anchor === 'bottom' ? m.ay - m.ih : m.ay - m.ih / 2;
            return { l: m.ax - m.iw / 2, t: t, r: m.ax + m.iw / 2, b: t + m.ih };
        });
        var order = markers.map(function (m, i) { return i; });
        order.sort(function (a, b) { return (markers[b].selected ? 1 : 0) - (markers[a].selected ? 1 : 0) || a - b; });
        order.forEach(function (i) {
            var m = markers[i], p = pins[i];
            var left = Math.max(M, Math.min(W - M - m.lw, m.ax - m.lw / 2)), top = (p.t + p.b - m.lh) / 2;
            var spots = [m.at, { left: left, top: p.b + GAP }, { left: left, top: p.t - GAP - m.lh },
                { left: p.r + GAP, top: top }, { left: p.l - GAP - m.lw, top: top }];
            var spot = spots.filter(function (s, k) {
                var b = boxAt(m, s);
                if (k && (b.l < M || b.t < M || b.r > W - M || b.b > H - M)) return false;
                return !placed.some(function (x) { return over(b, x); }) &&
                    !pins.some(function (x, j) { return j !== i && over(b, x); });
            })[0];
            if (!spot && m.selected) spot = m.at;
            if (spot) placed.push(boxAt(m, spot));
            out[i] = { left: (spot || m.at).left, top: (spot || m.at).top, hidden: !spot };
        });
        return out;
    }

    return {
        mapPlaces: mapPlaces, splitItems: splitItems, zoomScroll: zoomScroll, mapPicture: mapPicture, placeLabels: placeLabels,
        firstDay: firstDay, peopleEmptyTitle: peopleEmptyTitle, signedOut: signedOut,
        agendaKeepSelOnDay: agendaKeepSelOnDay, peopleCountsLine: peopleCountsLine,
        agendaDefaultSel: agendaDefaultSel, agendaNeighbour: agendaNeighbour, agendaSelResolve: agendaSelResolve,
        itemStartAbs: itemStartAbs,
        nowNaive: nowNaive, isRunning: isRunning, eventState: eventState, boardToday: boardToday,
        dayIndex: dayIndex, upcomingLabel: upcomingLabel, days: days, agendaDay: agendaDay,
        search: search, categoriesPresent: categoriesPresent, meals: meals, myDuties: myDuties,
        pinned: pinned, nextMeal: nextMeal, rosterFilter: rosterFilter, letterOf: letterOf,
        hereToday: hereToday, initials: initials, fold: fold, avatarTone: avatarTone, shortHost: shortHost, leadLabel: leadLabel, dayTime: dayTime,
        venueLine: venueLine, namesShort: namesShort, dietGlyphs: dietGlyphs, linkify: linkify, money: money,
        buildIcs: buildIcs, slug: slug, mergeSnapshot: mergeSnapshot, rosterRevOf: rosterRevOf,
        welcomeMessage: welcomeMessage, welcomeFlag: welcomeFlag, stripParam: stripParam, signinStatus: signinStatus,
        signedInToday: signedInToday, showRsvp: showRsvp,
        itemEndAbs: itemEndAbs, itemOn: itemOn, itemPast: itemPast, isUpcomingOrOngoing: isUpcomingOrOngoing,
        laterRows: laterRows, anythingLeft: anythingLeft,
        WIDE_MQ: WIDE_MQ, tabInkBox: tabInkBox,
        SNAP_VER: SNAP_VER, snapPayload: snapPayload, snapRecord: snapRecord, snapValid: snapValid
    };
});
