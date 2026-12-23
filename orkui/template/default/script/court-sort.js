/**
 * Court Planner — "Sort this court by…".
 *
 * A sort is a list of levels, each {field, dir, order}: dir is 'asc' or 'desc',
 * and order (precedence and grantor only) is the keys the officer clicked, first
 * first. For precedence, dir turns only the ladder rank; the sets stay in order. A later level only settles what the ones above it left tied, and lines
 * tied all the way down keep their running order.
 *
 * No DOM here, so tests/js can load it.
 */
(function (root) {
    'use strict';

    // The sets an officer can reorder, in their order until clicked.
    var SETS = {
        precedence: ['Ladder', 'Paragon', 'Master', 'Noble', 'Knight'],
        grantor:    ['Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR']
    };

    // Every award kind (Award::OptionGroupLabelFor) belongs to one of the five.
    var PRECEDENCE_OF = {
        'Ladder Awards': 'Ladder', 'Other': 'Ladder', 'Custom Award': 'Ladder',
        'Paragons': 'Paragon', 'Masterhoods': 'Master',
        'Noble Titles': 'Noble', 'Custom Title': 'Noble', 'Associate Titles': 'Noble',
        'Knighthoods': 'Knight'
    };

    // The clicked keys, then the rest of the set in its default order.
    function fullOrder(field, clicked) {
        var all = SETS[field] || [];
        var out = (clicked || []).filter(function (k, i, list) {
            return all.indexOf(k) !== -1 && list.indexOf(k) === i;
        });
        return out.concat(all.filter(function (k) { return out.indexOf(k) === -1; }));
    }

    function compareText(a, b) {
        return String(a || '').localeCompare(String(b || ''), undefined, { sensitivity: 'base', numeric: true });
    }

    // A line with nothing to sort on goes last, whichever way the level runs.
    function blankLast(a, b, sign, compare) {
        if (a === null || b === null) { return (a === null) - (b === null); }
        return sign * compare(a, b);
    }

    // ctx: {groupOf(line) -> award kind, grantorOf(line) -> giver or null}
    function comparator(level, ctx) {
        var sign = level.dir === 'desc' ? -1 : 1;
        var order, key, compare;
        if (level.field === 'persona' || level.field === 'park') {
            key = level.field === 'persona'
                ? function (l) { return l.Persona || null; }
                : function (l) { return l.ParkName || l.ParkAbbrev || null; };
            compare = compareText;
        } else if (level.field === 'precedence') {
            order = fullOrder('precedence', level.order);
            key = function (l) {
                var set = PRECEDENCE_OF[ctx.groupOf(l)] || 'Ladder';
                var rank = parseInt(set === 'Ladder' ? l.Rank : l.TitleClass, 10) || 0;
                return [order.indexOf(set), rank];
            };
            // The sets always run as clicked; dir turns only the ladder rank.
            return function (a, b) {
                var x = key(a), y = key(b);
                var turn = order[x[0]] === 'Ladder' ? sign : 1;
                return (x[0] - y[0]) || turn * (x[1] - y[1]);
            };
        } else if (level.field === 'grantor') {
            order = fullOrder('grantor', level.order);
            key = function (l) {
                var g = ctx.grantorOf(l);
                var i = g ? order.indexOf(g.title) : -1;
                // Kingdom before park within an office, then each person together.
                return i === -1 ? null : [i, g.scope === 'kingdom' ? 0 : 1, g.persona];
            };
            compare = function (a, b) { return (a[0] - b[0]) || (a[1] - b[1]) || compareText(a[2], b[2]); };
        } else {
            return function () { return 0; };
        }
        return function (a, b) { return blankLast(key(a), key(b), sign, compare); };
    }

    function sortLines(lines, levels, groupByRecipient, ctx) {
        var compares = (levels || []).map(function (level) { return comparator(level, ctx); });
        var position = new Map();
        lines.forEach(function (l, i) { position.set(l, i); });
        function compare(a, b) {
            for (var i = 0; i < compares.length; i++) {
                var d = compares[i](a, b);
                if (d) { return d; }
            }
            return position.get(a) - position.get(b);
        }
        var sorted = lines.slice().sort(compare);
        if (!groupByRecipient) { return sorted; }

        var people = new Map();
        sorted.forEach(function (l) {
            var k = String(l.MundaneId);
            if (!people.has(k)) { people.set(k, []); }
            people.get(k).push(l);
        });
        return placePeople(Array.from(people.values()), levels || [], compares, ctx, position);
    }

    // People are placed level by level. A precedence level places a person by the
    // latest type they reach (their highest honor, as the sets are ordered), so
    // everyone who stops at an earlier type is called first. Any other level
    // places them by their first line. Each group arrives already sorted.
    function placePeople(groups, levels, compares, ctx, position) {
        var keys = levels.map(function (level, i) {
            if (level.field !== 'precedence') {
                return { compare: compares[i], of: function (g) { return g[0]; } };
            }
            // Ascending, whatever the rank direction: a person's peak is their
            // latest set and their highest rank in it.
            var rise = comparator({ field: 'precedence', dir: 'asc', order: level.order }, ctx);
            var peak = new Map();
            groups.forEach(function (g) {
                peak.set(g, g.reduce(function (best, l) { return rise(l, best) > 0 ? l : best; }, g[0]));
            });
            return { compare: compares[i], of: function (g) { return peak.get(g); } };
        });
        var called = new Map();   // where a person stands in the running order
        groups.forEach(function (g) {
            called.set(g, Math.min.apply(null, g.map(function (l) { return position.get(l); })));
        });
        groups.sort(function (a, b) {
            for (var i = 0; i < keys.length; i++) {
                var d = keys[i].compare(keys[i].of(a), keys[i].of(b));
                if (d) { return d; }
            }
            return called.get(a) - called.get(b);
        });
        return [].concat.apply([], groups);
    }

    // Notes hold their line numbers through a sort, which can drop one into the
    // middle of a person's awards. Such a note moves to just after that block.
    // personOf(row) is the recipient, or null for a note.
    function notesAfterBlocks(rows, personOf) {
        var next = [], upcoming = null;
        for (var i = rows.length - 1; i >= 0; i--) {
            next[i] = upcoming;
            if (personOf(rows[i]) !== null) { upcoming = personOf(rows[i]); }
        }
        var out = [], held = [], current = null;
        rows.forEach(function (row, i) {
            var person = personOf(row);
            if (person === null) {
                (current !== null && next[i] === current ? held : out).push(row);
                return;
            }
            current = person;
            out.push(row);
            if (next[i] !== current) { out.push.apply(out, held.splice(0)); }
        });
        return out;
    }

    var api = { SETS: SETS, fullOrder: fullOrder, sortLines: sortLines, notesAfterBlocks: notesAfterBlocks };
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
    else { root.cpCourtSort = api; }
})(this);
