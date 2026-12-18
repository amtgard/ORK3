/*
 * EvmCore: pure logic for Event Mode (the attendee app). No DOM.
 * Depends on EvBoardCore (evb-core.js), loaded first in the browser.
 * Schedule times are naive 'Y-m-d H:i' strings; nowNaive is the only function
 * that reads a Date (the device wall clock).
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
            if (q && fold(r.Persona).indexOf(q) < 0) return false;
            if (mode === 'today') return r.LastDate === o.today;
            if (mode === 'staff') return !!r.IsStaff;
            if (mode === 'park') {
                return !!o.park && r.ParkAbbr === o.park.ParkAbbr && r.KingdomAbbr === o.park.KingdomAbbr;
            }
            return true;
        });
        return out.sort(function (a, b) { return cmpTitle(a.Persona, b.Persona); });
    }

    function letterOf(persona) {
        var c = fold(String(persona || '').trim()).charAt(0).toUpperCase();
        return c >= 'A' && c <= 'Z' ? c : '#';
    }

    function hereToday(roster, today) {
        return (roster || []).filter(function (r) { return r.LastDate === today; }).length;
    }

    function initials(persona) {
        var w = String(persona || '').trim().split(/\s+/).filter(Boolean);
        if (!w.length) return '?';
        var chars = function (s) { return Array.from(s); };
        if (w.length === 1) return chars(w[0]).slice(0, 2).join('').toUpperCase();
        return (chars(w[0])[0] + chars(w[w.length - 1])[0]).toUpperCase();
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
        var lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:' + (o.prodId || '-//Amtgard ORK//Event Mode//EN'),
            'CALSCALE:GREGORIAN'];
        (o.items || []).forEach(function (it) {
            var s = EB.parseNaive(it.start);
            if (!s) return;
            var e = EB.parseNaive(it.end);
            var endStr = e && absMin(it.end) > absMin(it.start) ? it.end : EB.toNaive(s.day, s.min + 60);
            lines.push('BEGIN:VEVENT', 'UID:' + it.uid, 'DTSTAMP:' + icsTime(it.start),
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

    function mergeSnapshot(payload, resp) {
        if (resp && resp.Full) return resp.Payload;
        var out = Object.assign({}, payload);
        ['Counts', 'Me', 'Others'].forEach(function (k) {
            if (resp && resp[k] !== undefined) out[k] = resp[k];
        });
        return out;
    }

    return {
        nowNaive: nowNaive, isRunning: isRunning, eventState: eventState, boardToday: boardToday,
        dayIndex: dayIndex, upcomingLabel: upcomingLabel, days: days, agendaDay: agendaDay,
        search: search, categoriesPresent: categoriesPresent, meals: meals, myDuties: myDuties,
        pinned: pinned, nextMeal: nextMeal, rosterFilter: rosterFilter, letterOf: letterOf,
        hereToday: hereToday, initials: initials, fold: fold, linkify: linkify, money: money,
        buildIcs: buildIcs, slug: slug, mergeSnapshot: mergeSnapshot
    };
});
