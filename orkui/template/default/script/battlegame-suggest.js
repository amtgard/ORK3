/*
 * Battle game suggestions on the park attendance page (phase 8).
 *
 * Loaded only after the panel is opened (see Attendance_park.tpl). Read-only: it asks
 * BattleGameAjax/suggest for ranked games for today's headcount and shows them. The one write is the
 * "We played this" button, for people who can sign players in at the park. All text goes in with
 * textContent; nothing from the server is ever parsed as HTML.
 *
 * Pure helpers (storageKey, mergeOverride, chipsFor, shouldRefetch, buildRequest) are exported for
 * node tests (tests/js/battlegame-suggest.test.js). Other scripts add controls through BglSlots.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.BglSuggest = api;
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    var REFRESH_MIN_MS = 10000;
    var DEBOUNCE_MS = 400;
    var FAIL = 'Battle game suggestions are not available right now.';
    var PROPS = [
        ['bell', 'Bell'], ['flag', 'Flag'], ['base_marker', 'Base marker'], ['boundary', 'Boundary (cones, ribbon, rope)'],
        ['carried_object', 'Carried object'], ['ball', 'Ball'], ['goal', 'Goal'], ['structure', 'Structure'],
        ['team_marker', 'Team marker (sashes, tabards)'], ['token', 'Tokens'], ['timer', 'Timer'], ['costume', 'Costume'],
        ['map', 'Map'], ['improvised', 'Improvised items'], ['other', 'Other']
    ];
    var MODE_GROUPS = [['classless', 'No classes (Ditch or Militia)'], ['classes_no_casters', 'Classes, no casters'], ['full_magic', 'Full magic']];
    var PURPOSES = [['practice', 'Practice'], ['teaching_drill', 'Teaching drill'], ['warm_up', 'Warm-up'], ['casual', 'Casual'], ['competitive', 'Competitive'], ['filler', 'Filler']];
    var TIERS = [['great', 'Great fit'], ['fits', 'Fits'], ['stretch', 'A stretch']];

    // ---------------------------------------------------------------- pure helpers

    /** localStorage key of the headcount override for one park day. */
    function storageKey(park, date) {
        return 'bgl-suggest:' + parseInt(park, 10) + ':' + String(date);
    }

    /** sessionStorage keys of one park day: whether the panel is open, and the plays logged from it (so Undo survives a reload). */
    function openKey(park, date) { return 'bgl-suggest-open:' + parseInt(park, 10) + ':' + String(date); }
    function loggedKey(park, date) { return 'bgl-suggest-logged:' + parseInt(park, 10) + ':' + String(date); }

    /**
     * The stored {gameId: [playId, ...]} map, oldest play first (a game can be played several times a day, review head-reeve-10).
     * Only positive whole numbers are kept; an older single {gameId: playId} entry becomes a list of one.
     */
    function parseLogged(raw) {
        var o = null, out = {};
        try { o = raw ? JSON.parse(raw) : null; } catch (e) { o = null; }
        if (!o || typeof o !== 'object' || Array.isArray(o)) return out;
        var whole = function (p) { return typeof p === 'number' && p > 0 && Math.floor(p) === p; };
        Object.keys(o).forEach(function (k) {
            var g = parseInt(k, 10), list = Array.isArray(o[k]) ? o[k] : [o[k]];
            if (!/^\d+$/.test(k) || g <= 0) return;
            list = list.filter(whole).filter(function (p, i, a) { return a.indexOf(p) === i; });
            if (list.length) out[g] = list;
        });
        return out;
    }

    /** One short line for the status region: "6 games fit 23 players: 2 great fits". */
    function summaryLine(d, n) {
        var t = (d && d.tiers) || {}, tot = t.totals || {};
        var great = tot.great !== undefined ? tot.great : (t.great || []).length;
        var fits = tot.fits !== undefined ? tot.fits : (t.fits || []).length;
        var fit = great + fits;
        var who = n ? n + (n === 1 ? ' player' : ' players') : 'this many players';
        if (!fit) return 'No games fit ' + who + ' yet.';
        return fit + (fit === 1 ? ' game fits ' : ' games fit ') + who + (great ? ': ' + great + (great === 1 ? ' great fit' : ' great fits') : '');
    }

    /**
     * Combine the stored override with what the server counted. The override wins; `n` null means "use the count".
     * A stored value that is not a whole number from 1 to 2000 is ignored.
     */
    function mergeOverride(stored, signedIn) {
        var o = null;
        try { o = stored ? JSON.parse(stored) : null; } catch (e) { o = null; }
        var n = o && typeof o.n === 'number' && o.n >= 1 && o.n <= 2000 && Math.floor(o.n) === o.n ? o.n : null;
        var reeves = !!(o && o.reeves === true);
        return { n: n, reeves: reeves, used: n !== null ? n : signedIn, overridden: n !== null };
    }

    /** localStorage key of the remembered filters of one park (filters outlive the day; the headcount override does not). */
    function filterKey(park) {
        return 'bgl-suggest-f:' + parseInt(park, 10);
    }

    var LIST_KEYS = ['rules', 'modeGroups', 'props', 'purpose'];

    /**
     * The remembered filters, sanitised: only known keys, lists of short [a-z0-9_] strings (at most 20), booleans for the rest.
     * Anything unreadable gives the defaults. `rules` only matters with `rulesTouched` (an untick of a default-on rule survives a reload).
     */
    function mergeFilters(stored) {
        var o = null;
        try { o = stored ? JSON.parse(stored) : null; } catch (e) { o = null; }
        var out = { rulesTouched: false, rules: [], modeGroups: [], props: [], purpose: [], youth: false, includeUnset: false };
        if (!o || typeof o !== 'object' || Array.isArray(o)) return out;
        LIST_KEYS.forEach(function (k) {
            if (!Array.isArray(o[k])) return;
            o[k].forEach(function (v) {
                if (typeof v === 'string' && /^[a-z0-9_]{1,40}$/.test(v) && out[k].length < 20 && out[k].indexOf(v) < 0) out[k].push(v);
            });
        });
        out.rulesTouched = o.rulesTouched === true;
        out.youth = o.youth === true;
        out.includeUnset = o.includeUnset === true;
        if (!out.rulesTouched) out.rules = [];
        return out;
    }

    /** What to remember of a state (the inverse of mergeFilters); null when it is all defaults. */
    function packFilters(state) {
        var o = mergeFilters(JSON.stringify({
            rulesTouched: !!state.rulesTouched, rules: state.rules, modeGroups: state.modeGroups, props: state.props,
            purpose: state.purpose, youth: !!state.youth, includeUnset: !!state.includeUnset
        }));
        var plain = !o.rulesTouched && !o.youth && !o.includeUnset && !o.modeGroups.length && !o.props.length && !o.purpose.length;
        return plain ? null : JSON.stringify(o);
    }

    /** The "why" chips of a row: server chips first, then the note, then the map chip once. No duplicates. */
    function chipsFor(row) {
        var out = [];
        (row.why || []).forEach(function (w) { if (out.indexOf(w) < 0) out.push(w); });
        if (row.note && out.indexOf(row.note) < 0) out.push(row.note);
        if (row.on_park_field && out.indexOf("Has a map for this park's field") < 0) out.push("Has a map for this park's field");
        return out;
    }

    /**
     * Whether coming back to the page should ask the server again: never while a request is in flight, and not more
     * often than once in 10 seconds.
     */
    function shouldRefetch(lastAt, now, busy) {
        if (busy) return false;
        return !lastAt || now - lastAt >= REFRESH_MIN_MS;
    }

    /** The form fields for a request (array fields as name[]); only what differs from the defaults is sent. */
    function buildRequest(state) {
        var f = [['park_id', state.park], ['date', state.date]];
        if (state.n !== null && state.n !== undefined) f.push(['n', state.n]);
        if (state.reeves) f.push(['reeves_in_count', 1]);
        if (state.minutes) f.push(['minutes', state.minutes]);
        if (state.youth) f.push(['youth', 1]);
        if (state.includeUnset) f.push(['include_unset', 1]);
        if (state.fieldId) f.push(['field_id', state.fieldId]);
        if (state.rulesTouched) {
            f.push(['rules_touched', 1]);
            (state.rules || []).forEach(function (r) { f.push(['rules[]', r]); });
        }
        ['modeGroups', 'props', 'purpose'].forEach(function (k) {
            var name = k === 'modeGroups' ? 'mode_groups[]' : k + '[]';
            (state[k] || []).forEach(function (v) { f.push([name, v]); });
        });
        return f;
    }

    // ---------------------------------------------------------------- slots (extension points)

    /**
     * The one shared registry (README D61). `register(name, fn)`, `render(name, ctx, el)`; callbacks get `fn(ctx, el)`.
     * An add-on script may define window.BglSlots before or after this file loads: the panel uses whichever registry exists
     * and publishes its own only when there is none. A broken callback never breaks the panel.
     */
    function makeSlots() {
        var slots = {};
        return {
            register: function (name, fn) { (slots[name] = slots[name] || []).push(fn); },
            render: function (name, ctx, el) {
                (slots[name] || []).forEach(function (fn) { try { fn(ctx || {}, el); } catch (e) { /* a broken add-on must not break the panel */ } });
            },
            _reset: function () { slots = {}; }
        };
    }
    var BglSlots = root && root.BglSlots && typeof root.BglSlots.register === 'function' && typeof root.BglSlots.render === 'function' ? root.BglSlots : makeSlots();
    if (root && root.BglSlots !== BglSlots) root.BglSlots = BglSlots;

    /**
     * A script address the panel may load: a path, a relative address, or an absolute address on this site's own origin
     * (HTTP_TEMPLATE is absolute). Never another origin, a protocol-relative address, or a javascript:/data: scheme.
     */
    function safeAddonSrc(src, origin) {
        if (typeof src !== 'string' || src.length === 0 || src.length > 300 || /[\s"'<>\\]/.test(src) || src.indexOf('//') === 0) return false;
        if (/^[a-z][a-z0-9+.-]*:/i.test(src)) {
            return typeof origin === 'string' && /^https?:\/\//i.test(origin) && src.indexOf(origin + '/') === 0;
        }
        return true;
    }

    var addonLoaded = {};
    /** Load each add-on script once (by address); `done` runs when every new one has loaded or failed. Returns how many were started. */
    function loadAddons(doc, list, done) {
        var seen = {};
        var origin = root && root.location && root.location.origin;
        var todo = (Array.isArray(list) ? list : []).filter(function (a) {
            if (!a || !safeAddonSrc(a.src, origin) || addonLoaded[a.src] || seen[a.src]) return false;
            seen[a.src] = true;
            return true;
        });
        var left = todo.length;
        todo.forEach(function (a) {
            addonLoaded[a.src] = true;
            var sc = doc.createElement('script');
            sc.src = a.src;
            sc.async = true;
            function fin() { left--; if (left === 0 && done) done(); }
            sc.onload = fin; sc.onerror = fin;
            (doc.head || doc.documentElement).appendChild(sc);
            if (a.css && safeAddonSrc(a.css, origin)) {
                var l = doc.createElement('link'); l.rel = 'stylesheet'; l.href = a.css; (doc.head || doc.documentElement).appendChild(l);
            }
        });
        return todo.length;
    }

    // ---------------------------------------------------------------- DOM

    function init(details) {
        var doc = details.ownerDocument;
        var body = doc.getElementById('bgl-suggest-body');
        if (!body) return null;
        var base = details.getAttribute('data-base') || '';
        var st = {
            park: parseInt(details.getAttribute('data-park'), 10), date: details.getAttribute('data-date') || '',
            n: null, reeves: false, minutes: null, youth: false, includeUnset: false, fieldId: null,
            rulesTouched: false, rules: [], modeGroups: [], props: [], purpose: []
        };
        var key = storageKey(st.park, st.date);
        var busy = false, lastAt = 0, timer = null, csrf = '', data = null, seq = 0, stretchOpen = false;
        var logged = {};
        function session() { try { return root.sessionStorage; } catch (e) { return null; } }
        (function loadLogged() {
            var s = session(), raw = null;
            try { raw = s ? s.getItem(loggedKey(st.park, st.date)) : null; } catch (e) { raw = null; }
            logged = parseLogged(raw);
        }());
        function saveLogged() {
            var s = session();
            try {
                if (!s) return;
                if (Object.keys(logged).length) s.setItem(loggedKey(st.park, st.date), JSON.stringify(logged));
                else s.removeItem(loggedKey(st.park, st.date));
            } catch (e) { /* storage may be blocked */ }
        }

        function store() { try { return root.localStorage; } catch (e) { return null; } }
        (function loadOverride() {
            var s = store(), raw = null;
            try { raw = s ? s.getItem(key) : null; } catch (e) { raw = null; }
            var m = mergeOverride(raw, 0);
            st.n = m.n; st.reeves = m.reeves;
        }());
        (function loadFilters() {
            var s = store(), raw = null;
            try { raw = s ? s.getItem(filterKey(st.park)) : null; } catch (e) { raw = null; }
            var m = mergeFilters(raw);
            LIST_KEYS.forEach(function (k) { st[k] = m[k]; });
            st.rulesTouched = m.rulesTouched; st.youth = m.youth; st.includeUnset = m.includeUnset;
        }());
        function saveFilters() {
            var s = store();
            try {
                if (!s) return;
                var v = packFilters(st);
                if (v === null) s.removeItem(filterKey(st.park)); else s.setItem(filterKey(st.park), v);
            } catch (e) { /* storage may be blocked */ }
        }
        function saveOverride() {
            var s = store();
            try {
                if (!s) return;
                if (st.n === null && !st.reeves) s.removeItem(key);
                else s.setItem(key, JSON.stringify({ n: st.n, reeves: st.reeves }));
            } catch (e) { /* storage may be blocked */ }
        }

        function el(tag, cls, text) {
            var e = doc.createElement(tag);
            if (cls) e.className = cls;
            if (text !== undefined && text !== null) e.textContent = text;
            return e;
        }
        function btn(label, cls, fn) {
            var b = el('button', 'bgl-btn' + (cls ? ' ' + cls : ''), label);
            b.type = 'button';
            b.addEventListener('click', fn);
            return b;
        }
        function check(label, checked, onchange) {
            var l = el('label', 'bgl-suggest-check');
            var c = doc.createElement('input');
            c.type = 'checkbox';
            c.checked = !!checked;
            c.setAttribute('data-k', label);
            c.addEventListener('change', function () { onchange(c.checked); });
            l.appendChild(c);
            l.appendChild(el('span', '', label));
            return l;
        }

        // Skeleton, built once; the bits that change are refilled.
        var top = el('div', 'bgl-suggest-top');
        var countBox = el('div', 'bgl-suggest-count');
        var lblPlaying = el('label', 'bgl-suggest-label', 'Playing');
        var num = doc.createElement('input');
        num.type = 'number'; num.min = '1'; num.max = '2000'; num.inputMode = 'numeric'; num.className = 'bgl-suggest-num';
        num.id = 'bgl-suggest-n';
        lblPlaying.setAttribute('for', 'bgl-suggest-n');
        var signedNote = el('span', 'bgl-suggest-signed');
        var reset = btn('Use the sign-in count', 'bgl-btn-quiet', function () { st.n = null; saveOverride(); num.value = ''; fetchNow(); });
        reset.hidden = true;
        var refresh = btn('Refresh', 'bgl-btn-quiet', function () { fetchNow(); });
        var reeveTick = check('Reeves are in this count (the game will say how many it needs)', st.reeves, function (v) { st.reeves = v; saveOverride(); fetchNow(); });
        countBox.appendChild(lblPlaying); countBox.appendChild(num); countBox.appendChild(signedNote); countBox.appendChild(reset); countBox.appendChild(refresh);
        top.appendChild(countBox); top.appendChild(reeveTick);
        var filters = el('div', 'bgl-suggest-filters');
        var status = el('p', 'bgl-suggest-status');
        status.setAttribute('role', 'status');
        var results = el('div', 'bgl-suggest-results');
        body.textContent = '';
        body.appendChild(top); body.appendChild(filters); body.appendChild(status); body.appendChild(results);

        num.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                var v = parseInt(num.value, 10);
                st.n = isFinite(v) && v >= 1 && v <= 2000 ? v : null;
                saveOverride();
                fetchNow();
            }, DEBOUNCE_MS);
        });
        if (st.n !== null) num.value = String(st.n);

        // The filters are rebuilt after every answer: keep the open "Props we have" / "What kind of game" boxes open
        // and put focus back on the control that had it, so a tick or a typed number does not throw the person out.
        function keyOf(e) { return e ? (e.getAttribute('data-k') || e.id || '') : ''; }
        function renderFilters() {
            if (typeof filters.querySelectorAll !== 'function') { renderFiltersNow(); return; } // a bare test DOM
            var act = doc.activeElement && filters.contains(doc.activeElement) ? keyOf(doc.activeElement) : '';
            var opened = {};
            Array.prototype.forEach.call(filters.querySelectorAll('details[data-k]'), function (dd) { if (dd.open) opened[dd.getAttribute('data-k')] = true; });
            renderFiltersNow();
            Array.prototype.forEach.call(filters.querySelectorAll('details[data-k]'), function (dd) { if (opened[dd.getAttribute('data-k')]) dd.open = true; });
            if (act) {
                var back = null;
                Array.prototype.forEach.call(filters.querySelectorAll('input, select, summary'), function (x) { if (!back && keyOf(x) === act) back = x; });
                if (back) {
                    back.focus();
                    if (back.type === 'number') { try { var v = back.value; back.value = ''; back.value = v; } catch (e) { /* caret only */ } }
                }
            }
        }
        function renderFiltersNow() {
            filters.textContent = '';
            var d = data || {};
            // Park site rules (from the park's saved fields).
            if ((d.park_rules || []).length) {
                var g = el('fieldset', 'bgl-suggest-group');
                g.appendChild(el('legend', '', 'Our field'));
                if ((d.fields || []).length > 1) {
                    var sel = doc.createElement('select');
                    sel.setAttribute('aria-label', 'Which field'); sel.id = 'bgl-suggest-field';
                    var all = doc.createElement('option'); all.value = ''; all.textContent = "All of this park's fields"; sel.appendChild(all);
                    d.fields.forEach(function (f) { var o = doc.createElement('option'); o.value = String(f.id); o.textContent = f.name; if (st.fieldId === f.id) o.selected = true; sel.appendChild(o); });
                    sel.addEventListener('change', function () { st.fieldId = sel.value ? parseInt(sel.value, 10) : null; st.rulesTouched = false; fetchNow(); });
                    g.appendChild(sel);
                }
                d.park_rules.forEach(function (r) {
                    var on = st.rulesTouched ? st.rules.indexOf(r.rule) >= 0 : r.on;
                    var c = check(r.label + ' (' + r.source + ')', on, function (v) {
                        if (!st.rulesTouched) { st.rulesTouched = true; st.rules = d.park_rules.filter(function (x) { return x.on; }).map(function (x) { return x.rule; }); }
                        st.rules = st.rules.filter(function (x) { return x !== r.rule; });
                        if (v) st.rules.push(r.rule);
                        fetchNow();
                    });
                    g.appendChild(c);
                });
                filters.appendChild(g);
            }
            // Class mode mix.
            var mix = el('fieldset', 'bgl-suggest-group');
            mix.appendChild(el('legend', '', 'Class mix'));
            if (d.class_hint) mix.appendChild(el('p', 'bgl-suggest-hint', d.class_hint.casters + ' of ' + d.class_hint.total + ' signed in as a class with spells.'));
            MODE_GROUPS.forEach(function (m) {
                mix.appendChild(check(m[1], st.modeGroups.indexOf(m[0]) >= 0, function (v) { toggle(st.modeGroups, m[0], v); fetchNow(); }));
            });
            filters.appendChild(mix);
            var misc = el('fieldset', 'bgl-suggest-group');
            misc.appendChild(el('legend', '', 'Also'));
            misc.appendChild(check('Youth are playing', st.youth, function (v) { st.youth = v; fetchNow(); }));
            misc.appendChild(check("Include games that don't say", st.includeUnset, function (v) { st.includeUnset = v; fetchNow(); }));
            var min = doc.createElement('input');
            min.type = 'number'; min.min = '1'; min.max = '1440'; min.inputMode = 'numeric'; min.className = 'bgl-suggest-num';
            min.id = 'bgl-suggest-min'; min.value = st.minutes ? String(st.minutes) : '';
            var ml = el('label', 'bgl-suggest-label', 'Minutes left'); ml.setAttribute('for', 'bgl-suggest-min');
            var mrow = el('div', 'bgl-suggest-row'); mrow.appendChild(ml); mrow.appendChild(min);
            var mt = null;
            min.addEventListener('input', function () {
                clearTimeout(mt);
                mt = setTimeout(function () { var v = parseInt(min.value, 10); st.minutes = isFinite(v) && v >= 1 ? v : null; fetchNow(); }, DEBOUNCE_MS);
            });
            misc.appendChild(mrow);
            filters.appendChild(misc);
            var pr = doc.createElement('details'); pr.className = 'bgl-suggest-more'; pr.setAttribute('data-k', 'props');
            pr.appendChild(summ('props', 'Props we have' + (st.props.length ? ' (' + st.props.length + ')' : '')));
            PROPS.forEach(function (p) { pr.appendChild(check(p[1], st.props.indexOf(p[0]) >= 0, function (v) { toggle(st.props, p[0], v); fetchNow(); })); });
            filters.appendChild(pr);
            var pu = doc.createElement('details'); pu.className = 'bgl-suggest-more'; pu.setAttribute('data-k', 'purpose');
            pu.appendChild(summ('purpose', 'What kind of game' + (st.purpose.length ? ' (' + st.purpose.length + ')' : '')));
            PURPOSES.forEach(function (p) { pu.appendChild(check(p[1], st.purpose.indexOf(p[0]) >= 0, function (v) { toggle(st.purpose, p[0], v); fetchNow(); })); });
            filters.appendChild(pu);
            var slotHost = el('div', 'bgl-suggest-slot');
            filters.appendChild(slotHost);
            BglSlots.render('suggest_filters', { park_id: st.park, date: st.date, n: usedCount(), state: st, data: data, refresh: fetchNow }, slotHost);
        }
        function summ(k, text) { var sm = el('summary', '', text); sm.setAttribute('data-k', 'summary-' + k); return sm; }
        function toggle(list, v, on) {
            var i = list.indexOf(v);
            if (on && i < 0) list.push(v);
            if (!on && i >= 0) list.splice(i, 1);
        }

        function renderRow(row, tier) {
            var li = el('li', 'bgl-suggest-row-card');
            var h = el('div', 'bgl-suggest-row-head');
            var a = el('a', 'bgl-suggest-title', row.title);
            a.href = row.url;
            h.appendChild(a);
            if (row.summary_line) h.appendChild(el('span', 'bgl-suggest-line', row.summary_line));
            li.appendChild(h);
            var chips = chipsFor(row);
            if (chips.length) {
                var ul = el('ul', 'bgl-chips');
                chips.forEach(function (c) { ul.appendChild(el('li', 'bgl-chip', c)); });
                li.appendChild(ul);
            }
            var notes = el('div', 'bgl-suggest-notes'); li.appendChild(notes);
            BglSlots.render('suggest_row_notes', { game: row, class_tallies: (data && data.class_tallies) || [], tier: tier }, notes);
            var acts = el('div', 'bgl-suggest-actions');
            if (row.layout_count > 0 && data && data.fields && data.fields.length && csrf) {
                var m = el('a', 'bgl-btn bgl-btn-quiet', 'Check it on our field');
                m.href = base + 'BattleGame/fit/' + row.id + '&field=' + (st.fieldId || data.fields[0].id);
                acts.appendChild(m);
            }
            if (data && data.can_log) acts.appendChild(playButton(row, li));
            li.appendChild(acts);
            var slot = el('div', 'bgl-suggest-slot'); li.appendChild(slot);
            BglSlots.render('suggest_row_actions', { game: row, park_id: st.park, date: st.date, n: usedCount(), tier: tier, data: data }, slot);
            return li;
        }

        function post(action, fields) {
            var fd = new FormData();
            fields.forEach(function (p) { fd.append(p[0], p[1]); });
            return root.fetch(base + 'BattleGameAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf || '' } })
                .then(function (r) { return r.json(); });
        }

        function playButton(row, li) {
            var wrap = el('span', 'bgl-suggest-play');
            function idle() {
                wrap.textContent = '';
                var plays = logged[row.id] || [];
                var played = plays.length ? plays[plays.length - 1] : null;   // Undo takes back the latest play only
                function logPlay() {
                    var f = [['id', row.id], ['park_id', st.park], ['date', st.date]];
                    var used = data && data.count ? data.count.used : null;
                    if (used) f.push(['count', used]);
                    post('play_log', f).then(function (r) {
                        if (r && r.status === 0) {
                            var list = logged[row.id] || [];
                            if (list.indexOf(r.play_id) === -1) list.push(r.play_id);   // a double tap answers the same play
                            logged[row.id] = list; saveLogged(); idle();
                        } else say((r && r.error) || FAIL);
                    }).catch(function () { say(FAIL); });
                }
                if (played) {
                    wrap.appendChild(el('span', 'bgl-suggest-done', (plays.length > 1 ? 'Logged ' + plays.length + ' times for ' : 'Logged for ') + nice(st.date) + '.'));
                    wrap.appendChild(btn('Undo', 'bgl-btn-quiet', function () {
                        post('play_undo', [['play_id', played]]).then(function (r) {
                            if (r && r.status === 0) {
                                var list = (logged[row.id] || []).filter(function (p) { return p !== played; });
                                if (list.length) logged[row.id] = list; else delete logged[row.id];
                                saveLogged(); idle();
                            } else say((r && r.error) || FAIL);
                        }).catch(function () { say(FAIL); });
                    }));
                    wrap.appendChild(btn('Played it again', 'bgl-btn-quiet', logPlay));
                    BglSlots.render('play_logged', { play_id: played, game: row, park_id: st.park, date: st.date }, wrap);
                } else {
                    wrap.appendChild(btn('We played this', '', logPlay));
                }
            }
            idle();
            return wrap;
        }

        function say(msg) { status.textContent = msg || ''; }
        function usedCount() { return data && data.count ? data.count.used : null; }
        function nice(date) {
            var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date || '');
            if (!m) return date;
            return parseInt(m[3], 10) + ' ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][parseInt(m[2], 10) - 1] + ' ' + m[1];
        }

        function renderResults() {
            results.textContent = '';
            var d = data;
            if (!d) return;
            say(d.message || summaryLine(d, usedCount()));
            var t = d.tiers || {};
            var firstTwo = ((t.great || []).length) + ((t.fits || []).length);
            TIERS.forEach(function (tt) {
                var list = t[tt[0]] || [];
                if (!list.length) return;
                var sec = doc.createElement(tt[0] === 'stretch' ? 'details' : 'section');
                sec.className = 'bgl-suggest-tier bgl-suggest-tier-' + tt[0];
                var total = (t.totals && t.totals[tt[0]]) || list.length;
                var head = el(tt[0] === 'stretch' ? 'summary' : 'p', 'bgl-suggest-tier-title', tt[1] + ' (' + total + ')');
                if (tt[0] !== 'stretch') { head.setAttribute('role', 'heading'); head.setAttribute('aria-level', '3'); }
                sec.appendChild(head);
                if (tt[0] === 'stretch') {
                    sec.open = stretchOpen || firstTwo < 5;
                    sec.addEventListener('toggle', function () { stretchOpen = sec.open; });
                    sec.appendChild(el('p', 'bgl-suggest-hint', 'These can work, but not as written for this many people.'));
                }
                var ul = el('ul', 'bgl-suggest-list');
                list.forEach(function (row) { ul.appendChild(renderRow(row, tt[0])); });
                sec.appendChild(ul);
                if (total > list.length) sec.appendChild(el('p', 'bgl-suggest-hint', 'Showing ' + list.length + ' of ' + total + '. Use the filters to narrow it down.'));
                results.appendChild(sec);
            });
            if (t.unknown_count > 0) {
                var p = el('p', 'bgl-suggest-hint');
                var link = el('a', '', "Doesn't say (" + t.unknown_count + ')');
                link.href = base + 'BattleGame/index&include_unset=1&sort=fit&players=' + encodeURIComponent(usedCount() || '');
                p.appendChild(link);
                p.appendChild(doc.createTextNode(' - games that do not state how many people they need.'));
                results.appendChild(p);
            }
            if (d.unset_count > 0 && !st.includeUnset) {
                results.appendChild(el('p', 'bgl-suggest-hint', d.unset_count + ' more would show if games that do not say were included.'));
            }
            if (d.capped) results.appendChild(el('p', 'bgl-suggest-hint', 'There are a lot of games; this shows the best matches of many. Narrow the list with the filters.'));
            if (!firstTwo && !(t.stretch || []).length && !d.message) {
                var none = el('p', 'bgl-suggest-hint', 'No games match these filters for this many people. ');
                var browse = el('a', '', 'Browse the library');
                browse.href = base + 'BattleGame/index&sort=fit&players=' + encodeURIComponent(usedCount() || '');
                none.appendChild(browse);
                results.appendChild(none);
            }
        }

        function fetchNow() {
            clearTimeout(timer);
            var my = ++seq;
            saveFilters();
            busy = true;
            say('Looking for games...');
            return post('suggest', buildRequest(st)).then(function (r) {
                if (my !== seq) return;
                busy = false; lastAt = Date.now();
                if (!r || r.status !== 0) { data = null; results.textContent = ''; say(FAIL); return; }
                data = r;
                if (r.csrf) csrf = r.csrf;
                var c = r.count || {};
                signedNote.textContent = c.signed_in + ' signed in' + (st.n !== null ? ' (you set ' + st.n + ')' : '');
                reset.hidden = st.n === null;
                var sn = doc.querySelector('.bgl-suggest-n');
                if (sn && c.signed_in !== undefined) sn.textContent = ' (' + c.signed_in + ' signed in)';
                loadAddons(doc, r.addons, function () { if (data === r) { renderFilters(); renderResults(); } });
                if (st.n === null && doc.activeElement !== num) num.value = c.signed_in ? String(c.signed_in) : '';
                renderFilters();
                renderResults();
            }).catch(function () {
                if (my !== seq) return;
                busy = false; data = null; results.textContent = ''; say(FAIL);
            });
        }

        // Re-read the count when the person comes back to the tab (no timer), at most once in 10 seconds.
        function revisit() {
            if (!details.open) return;
            if (doc.visibilityState && doc.visibilityState !== 'visible') return;
            if (shouldRefetch(lastAt, Date.now(), busy)) fetchNow();
        }
        doc.addEventListener('visibilitychange', revisit);
        root.addEventListener('focus', revisit);
        details.addEventListener('toggle', revisit);

        fetchNow();
        return { refresh: fetchNow, state: st };
    }

    return {
        init: init, storageKey: storageKey, mergeOverride: mergeOverride, chipsFor: chipsFor, shouldRefetch: shouldRefetch, buildRequest: buildRequest,
        openKey: openKey, loggedKey: loggedKey, parseLogged: parseLogged, summaryLine: summaryLine, filterKey: filterKey, mergeFilters: mergeFilters, packFilters: packFilters, safeAddonSrc: safeAddonSrc, loadAddons: loadAddons, makeSlots: makeSlots,
        BglSlots: BglSlots, FAIL: FAIL
    };
}));
