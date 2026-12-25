/*
 * The words of a post (Imp/studio): what each kind of post starts with, the
 * date, time and place of an event or a park day in plain words, and the
 * caption drafted from them. Pure: no DOM; Node loads it for the tests.
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (!root.ImpPostWords) root.ImpPostWords = api;
})(this, function () {
    'use strict';

    // What a post is for, in the order the studio offers them. layout: the
    // ImpCore layout it opens on; title, subtitle, eyebrow: starter words;
    // from: what fills it ('event' the calendar, 'day' the park's own days).
    var PURPOSES = [
        { key: 'event', label: 'Event', hint: 'A war, feast, tournament or camp', icon: 'fa-calendar-day', layout: 'poster_event', from: 'event' },
        { key: 'practice', label: 'Weekly practice', hint: 'Your park day, from your schedule', icon: 'fa-shield-halved', layout: 'poster_event', title: 'Come fight with us', from: 'day' },
        { key: 'newcomer', label: 'Come try it', hint: 'An invitation to new people', icon: 'fa-hand-sparkles', layout: 'poster_event', title: 'Never tried it? Come play.', from: 'day' },
        { key: 'congrats', label: 'Congratulations', hint: 'An award, a title, a new knight', icon: 'fa-award', layout: 'poster_award', eyebrow: 'Congratulations' },
        { key: 'thanks', label: 'Thank you', hint: 'After an event, or for a volunteer', icon: 'fa-heart', layout: 'poster_headline', title: 'Thank you', subtitle: 'To everyone who made it happen' },
        { key: 'news', label: 'Announcement', hint: 'News, a change, a reminder', icon: 'fa-bullhorn', layout: 'poster_headline' },
        { key: 'photo', label: 'Just a photo', hint: 'Your photo and its credit, no headline', icon: 'fa-image', layout: 'none' }
    ];
    function purpose(key) {
        for (var i = 0; i < PURPOSES.length; i++) if (PURPOSES[i].key === key) return PURPOSES[i];
        return null;
    }

    var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    function str(v) { return String(v == null ? '' : v).replace(/\s+/g, ' ').trim(); }

    function parseDay(iso) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || ''));
        if (!m || +m[2] < 1 || +m[2] > 12 || +m[3] < 1) return null;
        return { y: +m[1], m: +m[2] - 1, d: +m[3], w: new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).getUTCDay() };
    }

    /** '2027-01-16' -> 'Sat, Jan 16' */
    function dayText(iso) {
        var a = parseDay(iso);
        return a ? DAYS[a.w].slice(0, 3) + ', ' + MONTHS[a.m] + ' ' + a.d : '';
    }

    /** '11:00' -> '11 AM', '19:30' -> '7:30 PM', '12:00' -> 'Noon'; '' for midnight, which an all-day event is stored as. */
    function clockText(hm) {
        var m = /^(\d{1,2}):(\d{2})/.exec(String(hm || ''));
        if (!m || +m[1] > 23 || +m[2] > 59) return '';
        var h = +m[1], n = +m[2];
        if (h === 0 && n === 0) return '';
        if (h === 12 && n === 0) return 'Noon';
        return (h % 12 || 12) + (n ? ':' + m[2] : '') + (h < 12 ? ' AM' : ' PM');
    }

    /** One day: 'Sat, Jan 16 · 11 AM'. More: 'Sat, Jan 16 – Sun, Jan 17'. {start, end, time} */
    function whenText(e) {
        var a = dayText(e && e.start), b = dayText(e && e.end);
        if (!a) return '';
        if (b && b !== a) return a + ' – ' + b;
        var t = clockText(e.time);
        return a + (t ? ' · ' + t : '');
    }

    // "1300 Campus Dr, Catonsville, MD 21228, USA" -> "1300 Campus Dr, Catonsville, MD"
    function tidyAddress(s) {
        return str(s).replace(/,?\s*(USA|U\.S\.A\.|United States( of America)?)\.?$/i, '').replace(/([A-Za-z.]{2,})\s+\d{5}(-\d{4})?$/, '$1').replace(/[,\s]+$/, '');
    }

    /**
     * Where, for people who have never been: the site's name (unless it is only
     * the group's own), its street address and town, without saying a town twice.
     * place: {name, address, city, province}
     */
    function placeText(place, groupName) {
        var p = place || {}, out = [];
        var name = str(p.name), addr = tidyAddress(p.address);
        if (name && name.toLowerCase() !== str(groupName).toLowerCase()) out.push(name);
        if (addr) out.push(addr);
        var all = out.join(', ').toLowerCase();
        var city = str(p.city);
        if (city && all.indexOf(city.toLowerCase()) < 0) out.push(city);
        if (city && !addr && str(p.province)) out.push(str(p.province));
        if (addr && city && tidyAddress(p.address).toLowerCase().indexOf(city.toLowerCase()) < 0 && str(p.province)) out.push(str(p.province));
        return out.join(', ');
    }

    function ordinal(n) {
        var t = n % 100;
        return n + (t > 10 && t < 14 ? 'th' : (['th', 'st', 'nd', 'rd'][n % 10] || 'th'));
    }

    /** A park day: 'Saturdays · Noon', '2nd Sunday of the month · 1 PM', 'Every other Friday · 7 PM'. '' when it can't be said. */
    function parkDayText(d) {
        d = d || {};
        var wd = DAYS.indexOf(str(d.weekDay)) >= 0 ? str(d.weekDay) : '', t = clockText(d.time), s = '';
        if (d.recurrence === 'monthly') s = d.monthDay > 0 ? ordinal(+d.monthDay) + ' of every month' : '';
        else if (d.recurrence === 'week-of-month') s = wd && d.weekOfMonth > 0 ? (d.weekOfMonth >= 5 ? 'Last' : ordinal(+d.weekOfMonth)) + ' ' + wd + ' of the month' : '';
        else if (d.recurrence === 'every-x-weeks' && d.weekInterval >= 2) s = wd ? (+d.weekInterval === 2 ? 'Every other ' + wd : 'Every ' + d.weekInterval + ' weeks on ' + wd) : '';
        else s = wd ? wd + 's' : '';
        return s ? s + (t ? ' · ' + t : '') : '';
    }

    var DAY_KINDS = { 'fighter-practice': 'Fighter practice', 'arts-day': 'Arts day' };

    /**
     * The park's days a post can be made for, in-person park days first:
     * [{label, when, place}]. park: {name, address, city, province, days[]}.
     */
    function parkDays(park) {
        var list = (park && Array.isArray(park.days) ? park.days : []).map(function (d, i) {
            var when = parkDayText(d);
            if (!when) return null;
            var place = d.online ? 'Online' : (d.alternate && str(d.place) ? tidyAddress(d.place) : placeText({ address: park.address, city: park.city, province: park.province }));
            return { label: (DAY_KINDS[d.purpose] ? DAY_KINDS[d.purpose] + ' · ' : '') + when, when: when, place: place, rank: (d.online ? 4 : 0) + (d.purpose === 'park-day' ? 0 : 1), i: i };
        }).filter(Boolean);
        list.sort(function (a, b) { return a.rank - b.rank || a.i - b.i; });
        return list.map(function (x) { return { label: x.label, when: x.when, place: x.place }; });
    }

    function line(label, v) { v = str(v); return v ? label + ': ' + v : ''; }
    function sentence(s) { s = str(s); return s && !/[.!?…]$/.test(s) ? s + '.' : s; }

    /**
     * A caption for the post, from its own words and the event's facts only.
     * o: {purpose, title, subtitle, eyebrow, award, when, place, group, fee, url,
     *     credit (the "Photo: …" line), tags}
     */
    function draftCaption(o) {
        o = o || {};
        var title = str(o.title), group = str(o.group), body = [];
        var facts = [line('When', o.when), line('Where', o.place), +o.fee > 0 ? 'Cost: $' + (+o.fee % 1 ? (+o.fee).toFixed(2) : +o.fee) : '', line('Details', o.url)].filter(Boolean).join('\n');
        if (o.purpose === 'event') {
            if (title) body.push(group && title.toLowerCase().indexOf(group.toLowerCase()) < 0 ? 'Join ' + group + ' for ' + sentence(title) : 'Join us for ' + sentence(title));
        } else if (o.purpose === 'practice') {
            body.push([sentence(title), group ? group + ' is your local Amtgard group, and new faces are always welcome.' : 'New faces are always welcome.'].filter(Boolean).join(' '));
        } else if (o.purpose === 'newcomer') {
            body.push([sentence(title), 'Amtgard is live-action battle gaming with foam weapons, and you don’t need any experience to start.' + (group ? ' Come meet ' + sentence(group) : '')].filter(Boolean).join(' '));
        } else if (o.purpose === 'congrats') {
            if (title) body.push((str(o.eyebrow) || 'Congratulations') + ' to ' + (str(o.award) ? title + ': ' + sentence(o.award) : sentence(title)));
        } else {
            body.push([sentence(title), sentence(o.subtitle)].filter(Boolean).join(' '));
        }
        if (o.purpose === 'event' || o.purpose === 'practice' || o.purpose === 'newcomer') body.push(facts);
        body.push(str(o.credit), str(o.tags));
        return body.filter(Boolean).join('\n\n');
    }

    /** The caption as it is copied or shared: the photographer's credit is put back when an edit lost it. */
    function withCredit(caption, credit) {
        var c = String(caption == null ? '' : caption).trim(), k = str(credit);
        return k && str(c).toLowerCase().indexOf(k.toLowerCase()) < 0 ? (c ? c + '\n\n' : '') + k : c;
    }

    return {
        PURPOSES: PURPOSES, purpose: purpose, dayText: dayText, clockText: clockText, whenText: whenText, tidyAddress: tidyAddress,
        placeText: placeText, parkDayText: parkDayText, parkDays: parkDays, draftCaption: draftCaption, withCredit: withCredit
    };
});
