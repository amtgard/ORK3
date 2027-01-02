/**
 * Short timezone labels ("MT"), shown only where a place's clock differs from the
 * viewer's: from their device, or from their home park.
 *
 * Times in the ORK are always the place's own wall time and are never converted.
 * PHP prints them with ork_tz_label(), which leaves an empty <span data-tz data-at>
 * for apply() to fill in; scripts that build a time themselves add suffix().
 *
 * Clocks are compared on the date in question, not by timezone name: Indianapolis
 * and New York never differ, Phoenix and Denver only do in summer.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) { module.exports = factory; return; }
    var script = document.currentScript;
    var device = '';
    try { device = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { /* no label without it */ }
    root.OrkTz = factory(device, script ? script.getAttribute('data-home-tz') : '');
    document.addEventListener('DOMContentLoaded', function () { root.OrkTz.apply(document); });
})(this, function (deviceTz, homeTz) {
    'use strict';

    // One code all year where the clock changes with the season. Places that never
    // change keep their exact code: Phoenix is MST, which in July is not Denver's time.
    var SEASONAL = {
        EST: 'ET', EDT: 'ET', CST: 'CT', CDT: 'CT', MST: 'MT', MDT: 'MT', PST: 'PT', PDT: 'PT',
        AKST: 'AKT', AKDT: 'AKT', AST: 'AT', ADT: 'AT', NST: 'NT', NDT: 'NT'
    };
    var clocks = {};

    /** Milliseconds tz is ahead of UTC at an instant. */
    function offset(tz, instant) {
        var f = clocks[tz] || (clocks[tz] = new Intl.DateTimeFormat('en-US', {
            timeZone: tz, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric',
            hour: 'numeric', minute: 'numeric', second: 'numeric'
        }));
        var p = {};
        f.formatToParts(new Date(instant)).forEach(function (x) { p[x.type] = +x.value; });
        return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - instant;
    }

    /** The instant a wall time such as "2027-01-09 13:00" happens in tz, or NaN. */
    function instantOf(tz, at) {
        var m = /^(\d{4})-(\d\d)-(\d\d)[T ](\d\d):(\d\d)/.exec(at || '');
        if (!m || m[1] === '0000') return NaN;
        var wall = Date.UTC(+m[1], m[2] - 1, +m[3], +m[4], +m[5]);
        return wall - offset(tz, wall - offset(tz, wall));
    }

    function shortName(tz, instant) {
        var name = new Intl.DateTimeFormat('en-US', { timeZone: tz, timeZoneName: 'short' })
            .formatToParts(new Date(instant))
            .filter(function (x) { return x.type === 'timeZoneName'; })[0].value;
        var year = new Date(instant).getUTCFullYear();
        var changes = offset(tz, Date.UTC(year, 0, 15)) !== offset(tz, Date.UTC(year, 6, 15));
        return (changes && SEASONAL[name]) || name;
    }

    /** { text: "MT", title: "2:00 PM your time" }, or null when there is nothing to say. */
    function describe(tz, at) {
        try {
            var t = tz ? instantOf(tz, at) : NaN;
            if (isNaN(t)) return null;
            var there = offset(tz, t);
            var awayFromDevice = !!deviceTz && offset(deviceTz, t) !== there;
            var awayFromHome = !!homeTz && offset(homeTz, t) !== there;
            if (!awayFromDevice && !awayFromHome) return null;
            var title = '';
            if (awayFromDevice) {
                var otherDay = Math.floor((t + offset(deviceTz, t)) / 864e5) !== Math.floor((t + there) / 864e5);
                title = new Intl.DateTimeFormat('en-US', {
                    timeZone: deviceTz, weekday: otherDay ? 'short' : undefined, hour: 'numeric', minute: '2-digit'
                }).format(new Date(t)).replace(/\u202f/g, ' ') + ' your time';
            }
            return { text: shortName(tz, t), title: title };
        } catch (e) {
            return null; // a timezone this browser does not know
        }
    }

    /** " MT" to follow a time, or "". */
    function suffix(tz, at) {
        var d = describe(tz, at);
        return d ? ' ' + d.text : '';
    }

    function apply(scope) {
        scope.querySelectorAll('[data-tz]').forEach(function (el) {
            var d = describe(el.getAttribute('data-tz'), el.getAttribute('data-at'));
            var before = el.getAttribute('data-before');
            el.textContent = d ? (before || ' ') + d.text : '';
            // A note such as "Times are MT" stands for many times, so it converts none.
            if (d && d.title && !before) el.title = d.title;
            else el.removeAttribute('title');
        });
    }

    /** FullCalendar eventDidMount: label a timed entry whose extendedProps carry its timezone. */
    function calendarEntry(info) {
        var tz = info.event.extendedProps.timezone;
        var time = info.el.querySelector('.fc-event-time, .fc-list-event-time');
        if (!tz || !time || info.event.allDay) return;
        time.textContent += suffix(tz, info.event.startStr);
    }

    /** The clock in tz right now as "2027-01-09 13:00", or this device's when tz is unknown. */
    function wall(tz, now) {
        var t = now === undefined ? Date.now() : now;
        var ahead;
        try { ahead = offset(tz || deviceTz, t); } catch (e) { ahead = -new Date(t).getTimezoneOffset() * 6e4; }
        return new Date(t + ahead).toISOString().slice(0, 16).replace('T', ' ');
    }

    /** Today's date in tz as "2027-01-09". */
    function today(tz, now) {
        return wall(tz, now).slice(0, 10);
    }

    return { wall: wall, today: today, describe: describe, suffix: suffix, apply: apply, calendarEntry: calendarEntry };
});
