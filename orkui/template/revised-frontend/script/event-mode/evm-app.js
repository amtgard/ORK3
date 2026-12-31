/*
 * EvmApp: the Event Mode (attendee app) interaction layer.
 * Reads #evm-data, renders the five sections with createElement/textContent only
 * (the one innerHTML is Event.DescriptionHtml, sanitised by the server), routes by
 * hash, polls EventModeAjax/snapshot, and talks to EventRsvpAjax.
 * Pure helpers (parseHash, pollDelay, shouldPoll) are exposed on EvmApp._pure for tests.
 * See docs/event-mode/DESIGN.md and BUILD_PLAN.md T5.
 */
(function (root) {
    'use strict';

    var TABS = ['today', 'agenda', 'map', 'feast', 'people', 'info'];
    var TAB_TITLES = { today: 'Today', agenda: 'Agenda', map: 'Map', feast: 'Feast', people: 'People', info: 'Info' };

    // ------------------------------------------------------------------ pure helpers

    function parseHash(hash) {
        var h = String(hash == null ? '' : hash).replace(/^#/, '').trim().toLowerCase();
        if (h === 'me') h = 'today';
        var parts = h.split('/');
        var tab = parts[0] === 'me' ? 'today' : parts[0];
        if (TABS.indexOf(tab) < 0) return { tab: 'today' };
        var out = { tab: tab };
        // Item deep link: #agenda/item-12 (canonical, written by the app) or #agenda/item/12.
        var m = /^item-(\d+)$/.exec(parts[1] || '') || (parts[1] === 'item' ? /^(\d+)$/.exec(parts[2] || '') : null);
        if (m) out.item = parseInt(m[1], 10);
        else if (tab === 'people' && parts[1] === 'staff') out.sub = 'staff';
        return out;
    }

    // Milliseconds until the next poll, or null when polling is off.
    function pollDelay(state, failures) {
        if (state === 'live') {
            var f = failures > 0 ? failures : 0;
            return f === 0 ? 60000 : f === 1 ? 120000 : 300000;
        }
        if (state === 'upcoming') return 300000;
        return null;
    }

    function shouldPoll(state, visible) {
        return (state === 'live' || state === 'upcoming') && !!visible;
    }

    // +/-20% jitter so phones that reconnect together do not retry together. r in [0,1).
    function jitter(ms, r) {
        if (ms === null || ms === undefined) return null;
        return Math.round(ms * (0.8 + 0.4 * r));
    }

    // Which way 'now' is from the visible band: the rule's top vs the band's top edge.
    function jumpDir(ruleTop, bandTop) { return ruleTop < bandTop ? 'up' : 'down'; }

    // Sheet drag release: dismiss past 25% of the panel height, or on a downward flick
    // (>= 0.5 px/ms after at least 12px of travel); otherwise spring back.
    function dragOutcome(dy, height, velocity) {
        if (!(height > 0)) return 'stay';
        if (dy > height * 0.25) return 'dismiss';
        if (velocity >= 0.5 && dy >= 12) return 'dismiss';
        return 'stay';
    }

    // The app menu, as data: two inset groups. kind 'nav' rows get a trailing chevron.
    function menuModel(hasOthers) {
        var g1 = [
            { key: 'share', icon: 'fa-share-nodes', label: 'Share event' },
            { key: 'ics', icon: 'fa-calendar-plus', label: 'Add event to calendar' }
        ];
        if (hasOthers) g1.push({ key: 'switch', icon: 'fa-right-left', label: 'Switch event', nav: true });
        g1.push({ key: 'refresh', icon: 'fa-rotate', label: 'Refresh' });
        var g2 = [
            { key: 'clear', icon: 'fa-trash-can', label: 'Clear saved event data', tone: 'danger',
              sub: 'Removes pins, filters and the offline copy from this phone.' },
            { key: 'exit', icon: 'fa-right-from-bracket', label: 'Exit Event Mode', nav: true, tone: 'neutral' }
        ];
        return [g1, g2];
    }

    // A server reply. Only status 5 means logged out: HTML (a proxy error, a campsite Wi-Fi
    // sign-in page) or an HTTP error is a failed request, retried like any other.
    function readReply(ok, text) {
        var j;
        try { j = JSON.parse(text); } catch (e) { j = null; }
        if (j && j.status === 5) return { kind: 'auth' };
        if (j && j.status === 3) return { kind: 'gone' };
        return ok && j && j.status === 0 ? { kind: 'ok', data: j } : { kind: 'fail' };
    }

    // No answer yet presses nothing. 'Not going' ('') only withdraws, so it is never pressed.
    function rsvpPressed(rsvp, option) { return !!option && rsvp === option; }

    // A selector for the same control after a rebuild, from its data-act + data-*; null without an action.
    var FOCUS_DATA = ['id', 'status', 'tab', 'day', 'cat', 'mode', 'sub', 'place', 'dir', 'src'];
    function focusSelector(attr) {
        if (!attr('data-act')) return null;
        return ['act'].concat(FOCUS_DATA).map(function (k) {
            var v = attr('data-' + k);
            return v === null ? '' : '[data-' + k + '="' + String(v).replace(/["\\]/g, '\\$&') + '"]';
        }).join('');
    }

    // The first two lines of a meal's menu. Menus are stored with CRLF line breaks.
    function menuPreview(menu) {
        return String(menu || '').split('\n').map(function (x) { return x.trim(); }).filter(Boolean).slice(0, 2).join(', ');
    }

    var pure = { menuPreview: menuPreview, parseHash: parseHash, pollDelay: pollDelay, shouldPoll: shouldPoll, jitter: jitter,
        jumpDir: jumpDir, dragOutcome: dragOutcome, menuModel: menuModel,
        readReply: readReply, rsvpPressed: rsvpPressed, focusSelector: focusSelector };

    if (typeof document === 'undefined') {
        if (typeof module === 'object' && module.exports) module.exports = { _pure: pure };
        return;
    }

    // ------------------------------------------------------------------ app

    var EB = root.EvBoardCore, Core = root.EvmCore;
    var S = {
        ink: {}, pendingFlash: null,
        payload: null, tab: 'today', sub: 'all', item: null, uir: '', main: null,
        pins: [], day: '', cats: [], pinned: false, mine: false, q: '', searchOpen: false,
        peopleQ: '', peopleMode: 'all',
        failures: 0, lastOk: 0, offline: false, auth: false, errored: false, refreshing: false,
        pollTimer: null, tickTimer: null, tickKey: '',
        sheet: null, sheetPushed: false, toastTimer: null, pollAgain: false,
        // Map: chosen place, zoom step, scroll position, the kept picture, finished items unfolded.
        mapSel: null, mapReveal: false, mapZoom: 1, mapAt: null, mapImg: null, mapEarlier: false,
        scroll: {}, lastTab: null, mealOpen: {}, aboutOpen: false, menuOpen: false,
        uid: 0, inflight: false, rsvpSeq: 0, rsvpPending: false, snapSig: '', viewSig: '',
        timeSig: '', noPersist: false, snapWarned: false, statusSig: '', afterPop: null,
        // Wide Agenda master-detail: selected EventScheduleId (+ its start), the rows shown, the
        // pane's current item and content signature.
        agSplit: false, agSel: null, agSelT: null, agRows: [], agShown: null, agSig: ''
    };
    var POLL_TIMEOUT = 9000, VIS_GAP = 15000, STALE_MS = 6 * 3600000;
    var RSVP_OPTS = [['going', 'Going'], ['interested', 'Interested'], ['', 'Not going']];

    // Wide mode (unfolded foldable / tablet / desktop): same query as event-mode.css. Renderers
    // branch on it to add column wrappers; the phone DOM is built exactly as before.
    var wideMql = root.matchMedia ? root.matchMedia(Core.WIDE_MQ) : null;
    function isWide() { return !!(wideMql && wideMql.matches); }

    // ---- DOM helpers

    function $(id) { return document.getElementById(id); }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }

    function icon(name, extra) {
        var i = el('i', (name && name.indexOf('fa-regular') === 0 ? '' : 'fa-solid ') + (name || '') + (extra ? ' ' + extra : ''));
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function btn(cls, label, act, data) {
        var b = el('button', cls, label);
        b.type = 'button';
        if (act) b.setAttribute('data-act', act);
        if (data) Object.keys(data).forEach(function (k) { b.setAttribute('data-' + k, data[k]); });
        return b;
    }

    function link(cls, label, href, external) {
        var a = el('a', cls, label);
        a.href = href;
        if (external) { a.target = '_blank'; a.rel = 'noopener noreferrer'; }
        return a;
    }

    function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); return n; }
    function sr(text) { return el('span', 'evm-sr', text); }
    function profileUrl(id) { return S.uir + 'Player/profile/' + id; }
    function ev() { return S.payload.Event; }
    function detailKey() { return String(ev().DetailId); }

    function store(kind) {
        try { return kind === 's' ? root.sessionStorage : root.localStorage; } catch (e) { return null; }
    }
    function sget(kind, key) {
        var s = store(kind);
        try { var v = s && s.getItem(key); return v ? JSON.parse(v) : null; } catch (e) { return null; }
    }
    function sset(kind, key, val) {
        var s = store(kind);
        try { if (s) s.setItem(key, JSON.stringify(val)); return true; } catch (e) { return false; /* quota / private mode */ }
    }
    function sdel(kind, key) {
        var s = store(kind);
        try { if (s) s.removeItem(key); } catch (e) { /* ignore */ }
    }
    function skeys(kind, prefix) {
        var s = store(kind), out = [];
        try { for (var i = 0; s && i < s.length; i++) { var k = s.key(i); if (k && k.indexOf(prefix) === 0) out.push(k); } } catch (e) { /* ignore */ }
        return out;
    }

    // Every stored key is scoped to the signed-in player: evm:{kind}:{uid}:{detail}.
    function ukey(kind, detail) { return 'evm:' + kind + ':' + S.uid + ':' + detail; }

    // Wipe every evm:* key in local and session storage (logout, user change, menu).
    function purgeStorage() {
        ['l', 's'].forEach(function (k) { skeys(k, 'evm:').forEach(function (key) { sdel(k, key); }); });
        S.snapSig = '';
    }

    // Drop keys of other players, legacy unscoped keys, and stale or surplus snapshots.
    function pruneStorage() {
        ['l', 's'].forEach(function (k) {
            skeys(k, 'evm:').forEach(function (key) {
                var parts = key.split(':');
                if (parts.length !== 4 || +parts[2] !== +S.uid) sdel(k, key);
            });
        });
        var mine = skeys('l', 'evm:snap:' + S.uid + ':'), keep = [], now = Date.now();
        mine.forEach(function (key) {
            var rec = sget('l', key);
            if (!Core.snapValid(rec, S.uid, now)) sdel('l', key); else keep.push({ k: key, at: rec.at });
        });
        keep.sort(function (a, b) { return b.at - a.at; }).slice(3).forEach(function (x) { sdel('l', x.k); });
    }

    function personalSig(p) {
        try { return JSON.stringify([p.Counts, p.Me, p.Others]); } catch (e) { return String(Math.random()); }
    }

    // Persist the offline copy only when it changed. Quota failure retries without the roster.
    function saveSnapshot(force) {
        if (S.noPersist || !S.uid || !S.payload) return;
        var sig = (S.payload.Rev || '') + '|' + Core.rosterRevOf(S.payload) + '|' + (S.payload.RosterHidden ? 1 : 0) + '|' + personalSig(S.payload);
        if (!force && sig === S.snapSig) return;
        var key = ukey('snap', detailKey()), at = S.lastOk || Date.now();
        var ok = sset('l', key, Core.snapRecord(S.payload, S.uid, at, false));
        if (!ok) { pruneStorage(); ok = sset('l', key, Core.snapRecord(S.payload, S.uid, at, true)); }
        if (ok) S.snapSig = sig;
        else if (!S.snapWarned) { S.snapWarned = true; toast('Offline copy not saved \u2014 this phone is out of storage.'); }
    }

    function loadSnapshot(detail) {
        var key = ukey('snap', detail), rec = sget('l', key);
        if (!rec) return null;
        if (!Core.snapValid(rec, S.uid, Date.now())) { sdel('l', key); return null; }
        return rec;
    }

    function clearSavedData() {
        // Best-effort: also empty the server-side dismissed-banner list; never blocks local clearing.
        try {
            var fd = new FormData();
            fetch(S.uir + 'EventModeAjax/clear', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }).catch(function () {});
        } catch (x) {}
        purgeStorage();
        S.pins = [];
        resetFilters();
        S.noPersist = true;
        S.agSig = ''; // the wide detail pane is keyed on the item alone: redraw it without the pin
        render('all');
        toast('Saved event data and the dismissed Event Mode banner cleared.');
    }

    function nowN() { return Core.nowNaive(new Date()); }
    function state() { return Core.eventState(ev().Start, ev().End, nowN()); }
    function boardToday() { return Core.boardToday(nowN()); }

    // ---- time formatting

    function tlabel(naive) {
        var p = EB.parseNaive(naive);
        return p ? EB.fmtTime(p.min) : '';
    }

    function longTime(min) {
        return EB.fmtTime(min).replace(/([ap])$/, function (m) { return m === 'a' ? ' AM' : ' PM'; });
    }

    function dateShort(day) {
        var l = EB.dayLabelLong(day).split(', ');
        var md = (l[1] || '').split(' ');
        return l[0].slice(0, 3) + ' ' + md[1] + ' ' + (md[0] || '').slice(0, 3);
    }

    function rangeShort(start, end) {
        var s = EB.parseNaive(start), e = EB.parseNaive(end);
        if (!s) return '';
        if (!e || e.day === s.day) return dateShort(s.day);
        return dateShort(s.day) + ' – ' + dateShort(e.day);
    }

    function dateRange() { return rangeShort(ev().Start, ev().End); }

    function rowOf(item) {
        var sg = EB.segments(item)[0];
        if (!sg) return null;
        return {
            item: item, start: { day: sg.day, min: sg.startMin }, end: { day: sg.day, min: sg.endMin },
            span: EB.fmtSpan(sg.day, sg.startMin, sg.endMin), ongoing: EB.isOngoing(item)
        };
    }

    function rowFromNow(entry) {
        var st = entry.start, en = entry.end;
        var endMin = en.min + EB.diffDays(st.day, en.day) * 1440;
        return {
            item: entry.item, start: st, end: { day: st.day, min: endMin },
            span: EB.fmtSpan(st.day, st.min, endMin), ongoing: entry.ongoing
        };
    }

    function itemOn(item, now) { return Core.itemOn(item, now); }
    function itemPast(item, now) { return Core.itemPast(item, now); }

    function findItem(id) {
        var list = S.payload.Schedule || [];
        for (var i = 0; i < list.length; i++) if (+list[i].EventScheduleId === +id) return list[i];
        return null;
    }

    function catStyle(node, name) {
        var c = (S.payload.Categories || {})[name];
        if (!c) return;
        node.setAttribute('data-evm-cat', name); // CSS hook: palette fallbacks per category
        node.style.setProperty('--cat', c.Color);
        node.style.setProperty('--cat-bg', c.Bg);
        node.style.setProperty('--cat-dark', c.ColorDark);
        node.style.setProperty('--cat-bg-dark', c.BgDark);
        node.style.setProperty('--cat-bold', c.Bold);
    }

    function catIcon(name) {
        var c = (S.payload.Categories || {})[name];
        return c && c.Icon ? c.Icon : 'fa-calendar';
    }

    function leadNames(item, max) {
        var l = item.Leads || [];
        if (!l.length) return '';
        var names = l.slice(0, max).map(function (x) { return x.Persona; }).join(', ');
        return l.length > max ? names + ' +' + (l.length - max) : names;
    }

    // ---- toast and status

    // The single polite live region for transient messages (#evm-announce); clear first and
    // set on a short timeout so a repeated message is announced again.
    function announce(msg) {
        var a = $('evm-announce');
        if (!a) return;
        a.textContent = '';
        clearTimeout(S.announceTimer);
        S.announceTimer = setTimeout(function () { a.textContent = msg; }, 60);
    }

    function toast(msg) {
        announce(msg);
        var t = $('evm-toast');
        if (!t) return;
        t.textContent = msg;
        motionToggle(t, true, 'translateX(-50%)');
        clearTimeout(S.toastTimer);
        S.toastTimer = setTimeout(function () {
            motionToggle(t, false, 'translateX(-50%)');
            setTimeout(function () { if (t.hidden) t.textContent = ''; }, 200);
        }, 3000);
    }

    function hhmm(ms) {
        var n = Core.nowNaive(new Date(ms)), p = EB.parseNaive(n);
        if (!p) return '';
        var t = EB.fmtTime(p.min);
        return Core.boardToday(n) === boardToday() ? t : EB.dayLabel(p.day).slice(0, 3) + ' ' + t;
    }
    // Live-only data (counts, roster) is hidden once the offline copy is older than STALE_MS.
    function isStale() {
        return (S.offline || S.errored) && !!S.lastOk && Date.now() - S.lastOk > STALE_MS;
    }

    function setStatus(kind, time) {
        var n = $('evm-status');
        if (!n) return;
        var draft = S.payload && S.payload.Event.Status && S.payload.Event.Status !== 'published';
        // Unchanged status: leave the live region alone so it does not re-announce.
        var sig = kind + '|' + (time || '') + '|' + (draft ? 1 : 0);
        if (sig === S.statusSig) return;
        S.statusSig = sig;
        var wasEmpty = !n.firstChild;
        clear(n);
        n.className = 'evm-status';
        n.setAttribute('aria-live', 'polite');
        var text = '', cls = '';
        if (kind === 'offline') { text = 'Offline · Last updated ' + time; cls = 'evm-is-offline'; }
        else if (kind === 'error') { cls = 'evm-is-error'; }
        else if (kind === 'auth' || kind === 'gone') { cls = 'evm-is-auth'; }
        else if (kind === 'refreshing') { text = 'Updating…'; }
        else if (kind === 'stale') { text = 'Updated ' + time; }
        else if (draft) { text = 'Draft — only staff can see this event'; cls = 'evm-is-draft'; }
        if (kind === 'offline') n.appendChild(icon('fa-wifi'));
        if (kind === 'error') {
            n.appendChild(document.createTextNode('Couldn\u2019t update · '));
            n.appendChild(btn('', 'Retry', 'retry'));
        } else if (kind === 'auth') {
            n.appendChild(document.createTextNode('You\u2019ve been logged out · '));
            n.appendChild(link('', 'Log in', S.uir + 'Login/login'));
        } else if (kind === 'gone') {
            n.appendChild(document.createTextNode('This event is no longer available · '));
            var ge = ev();
            n.appendChild(link('', 'Event page', S.uir + 'Event/detail/' + ge.EventId + '/' + ge.DetailId));
        } else if (text) {
            n.appendChild(document.createTextNode(text));
        }
        if (cls) n.classList.add(cls);
        if (wasEmpty && n.firstChild && S.lastTab !== null && canAnimate()) {
            n.animate([{ opacity: 0, transform: 'translateY(-60%)' }, { opacity: 1, transform: 'none' }], { duration: 170, easing: MOTION_EASE });
        }
        // Reserve layout space only for states that stay put (offline, error, auth, draft);
        // transient 'Updating\u2026'/'Updated' text overlays so the page never jumps.
        document.body.classList.toggle('evm-status-block', !!cls);
    }

    function refreshStatusLine() {
        var p = EB.parseNaive(nowN());
        var t = S.lastOk ? hhmm(S.lastOk) : tlabel(nowN());
        if (S.auth) return setStatus('auth');
        if (S.gone) return setStatus('gone');
        if (S.offline) return setStatus('offline', t);
        if (S.errored) return setStatus('error');
        if (S.refreshing) return setStatus('refreshing');
        if (S.lastOk && Date.now() - S.lastOk >= 120000 && p) return setStatus('stale', t);
        setStatus('fresh');
    }

    // ---- app bar

    function renderAppBar() {
        var e = ev(), st = state(), now = nowN();
        var nameEl = document.querySelector('.evm-appbar-name');
        if (nameEl) nameEl.textContent = e.Name;
        var sub = '';
        if (st === 'upcoming') {
            var s = EB.parseNaive(e.Start);
            sub = 'Starts ' + dateShort(s.day) + ', ' + EB.fmtTime(s.min);
        } else if (st === 'live') {
            var di = Core.dayIndex(e.Start, e.End, now);
            if (di && di.of > 1) sub = EB.dayLabel(boardToday()).slice(0, 3) + ' · Day ' + di.n + ' of ' + di.of;
            else sub = 'Today until ' + tlabel(e.End);
        } else {
            var en = EB.parseNaive(e.End) || EB.parseNaive(e.Start);
            sub = en ? 'Ended ' + dateShort(en.day) : 'Ended';
        }
        // Live: a small pulsing dot leads the sub-line, which carries the state; the name keeps
        // the width a LIVE pill used to take. Upcoming / ended keep their pill.
        var subEl = document.querySelector('.evm-appbar-sub');
        if (subEl) {
            clear(subEl);
            if (st === 'live') {
                var d = el('span', 'evm-live-dot'); d.setAttribute('aria-hidden', 'true');
                subEl.appendChild(d);
                subEl.appendChild(sr('Live now: '));
            }
            subEl.appendChild(document.createTextNode(sub));
        }
        var pill = document.querySelector('.evm-pill');
        if (pill) {
            clear(pill);
            pill.className = 'evm-pill evm-pill-' + st;
            pill.hidden = st === 'live';
            if (st === 'upcoming') pill.textContent = Core.upcomingLabel(e.Start, now);
            else if (st === 'ended') pill.textContent = 'ENDED';
        }
        var dot = document.querySelector('.evm-tab[href="#agenda"] .evm-tab-dot');
        var tab = document.querySelector('.evm-tab[href="#agenda"]');
        var onNow = st === 'live' && (S.payload.Schedule || []).some(function (it) { return itemOn(it, now); });
        if (tab) {
            if (onNow && !dot) { dot = el('span', 'evm-tab-dot'); dot.setAttribute('aria-hidden', 'true'); tab.appendChild(dot); }
            else if (!onNow && dot) dot.parentNode.removeChild(dot);
        }
    }

    // ---- shared builders

    function emptyState(iconName, title, text, actionLabel, act, data) {
        var d = el('div', 'evm-empty');
        var i = icon(iconName, 'evm-empty-icon');
        d.appendChild(i);
        d.appendChild(el('div', 'evm-empty-title', title));
        if (text) d.appendChild(el('div', 'evm-empty-text', text));
        if (actionLabel) d.appendChild(btn('evm-btn' + (data && data.primary ? ' evm-btn-primary' : ''), actionLabel, act, data && data.attrs));
        return d;
    }

    // Inset-list row (menu, Links, hosts, staff, switch event): a tinted rounded-square icon,
    // a label with an optional one-line sub, and a trailing glyph. href -> <a>, else <button>.
    // opts: { href, external, act, data, sub, tone: 'danger'|'neutral', trail: 'chevron'|'external'|'' }
    function irow(iconName, label, opts) {
        opts = opts || {};
        var r = opts.href ? link('evm-irow', '', opts.href, opts.external) : btn('evm-irow', '', opts.act, opts.data);
        if (opts.tone) r.classList.add('evm-irow-' + opts.tone);
        if (opts.lead) r.appendChild(opts.lead);
        else if (iconName) { var ic = el('span', 'evm-irow-ico'); ic.appendChild(icon(iconName)); r.appendChild(ic); }
        var body = el('span', 'evm-irow-body');
        body.appendChild(el('span', 'evm-irow-label', label));
        if (opts.sub) body.appendChild(el('span', 'evm-irow-sub', opts.sub));
        if (opts.extra) body.appendChild(opts.extra);
        r.appendChild(body);
        var trail = opts.trail === undefined ? (opts.external ? 'external' : opts.href ? 'chevron' : '') : opts.trail;
        if (trail) r.appendChild(icon(trail === 'external' ? 'fa-arrow-up-right-from-square' : 'fa-chevron-right', 'evm-irow-trail'));
        if (opts.external) r.setAttribute('aria-label', label + (opts.sub ? ', ' + opts.sub : '') + ' (opens in a new tab)');
        return r;
    }

    // Equal-width action grid (sheet actions: icon over label; 'row' variant: icon beside label).
    function actGrid(cols, variant) {
        return el('div', 'evm-act-grid evm-act-grid-' + cols + (variant ? ' evm-act-grid-' + variant : ''));
    }
    function actBtn(iconName, label, act, data, href, external) {
        var b = href ? link('evm-act', '', href, external) : btn('evm-act', '', act, data);
        b.appendChild(icon(iconName));
        b.appendChild(el('span', 'evm-act-label', label));
        if (external) b.setAttribute('aria-label', label + ' (opens in a new tab)');
        return b;
    }
    function pinAct(it) {
        var pinned = S.pins.indexOf(+it.EventScheduleId) >= 0;
        var b = actBtn(pinned ? 'fa-star' : 'fa-regular fa-star', pinned ? 'Pinned' : 'Pin', 'pin', { id: it.EventScheduleId });
        b.setAttribute('aria-pressed', pinned ? 'true' : 'false');
        b.setAttribute('aria-label', 'Pin ' + it.Title);
        return b;
    }

    // Search field: type=search, a visible-to-AT label, a 44px clear (x) inside the field.
    function searchField(id, value, placeholder, label, clearAct) {
        var w = el('div', 'evm-field');
        var lb = el('label', 'evm-sr', label);
        lb.setAttribute('for', id);
        w.appendChild(lb);
        w.appendChild(icon('fa-magnifying-glass', 'evm-field-glyph'));
        var inp = el('input', 'evm-search-input');
        inp.type = 'search'; inp.id = id; inp.value = value || '';
        inp.placeholder = placeholder;
        inp.setAttribute('inputmode', 'search'); inp.setAttribute('enterkeyhint', 'search');
        inp.setAttribute('autocomplete', 'off'); inp.setAttribute('autocapitalize', 'off'); inp.setAttribute('spellcheck', 'false');
        w.appendChild(inp);
        var xb = btn('evm-search-clear', '', clearAct);
        xb.appendChild(icon('fa-xmark'));
        xb.id = id + '-clear';
        xb.setAttribute('aria-label', 'Clear search');
        xb.hidden = !value;
        w.appendChild(xb);
        return w;
    }

    function card(title, extraCls) {
        var c = el('div', 'evm-card' + (extraCls ? ' ' + extraCls : ''));
        if (title) c.appendChild(el('h3', 'evm-card-title', title));
        return c;
    }

    function itemRow(row, opts) {
        opts = opts || {};
        var it = row.item, now = nowN(), live = state() === 'live';
        var isNow = live && itemOn(it, now);
        var isPast = live && !isNow && itemPast(it, now) && row.start.day === boardToday();
        var d = el('div', 'evm-item' + (isNow ? ' evm-is-now' : '') + (isPast ? ' evm-is-past' : ''));
        d.setAttribute('data-id', it.EventScheduleId);
        catStyle(d, it.Category);
        d.appendChild(el('span', 'evm-item-bar'));
        var open = btn('evm-item-open', '', 'open', { id: it.EventScheduleId });
        var title = el('span', 'evm-item-title');
        title.appendChild(icon(catIcon(it.Category), 'evm-item-icon'));
        title.appendChild(document.createTextNode(' ' + it.Title + ' '));
        if (isNow) title.appendChild(el('span', 'evm-badge evm-badge-now', 'NOW'));
        open.appendChild(title);
        var meta = el('span', 'evm-item-meta');
        var time = row.span;
        // Lists that span days (You're leading, Pinned, Up next from later days) name the
        // board day's weekday: "Sat 11:30a-12:30p". Happening now never does (it is today).
        var dayShown = !!(opts.day || row.showDay);
        if (dayShown) time = Core.dayTime(row.start.day, time);
        meta.appendChild(sr((dayShown ? EB.dayLabel(row.start.day) + ' ' : '') + 'from ' + longTime(row.start.min) + ' to ' + longTime(row.end.min)));
        var vis = el('span', '', time);
        vis.setAttribute('aria-hidden', 'true');
        meta.appendChild(vis);
        if (it.Location) meta.appendChild(document.createTextNode(' · ' + it.Location));
        var leads = opts.meId ? Core.leadLabel(it.Leads, opts.meId, 2) : leadNames(it, 2);
        if (leads) {
            meta.appendChild(document.createTextNode(' · '));
            meta.appendChild(icon('fa-user', 'evm-meta-icon'));
            meta.appendChild(sr('led by '));
            meta.appendChild(document.createTextNode(leads));
        }
        open.appendChild(meta);
        d.appendChild(open);
        if (it.Place && siteMap()) {
            var at = btn('evm-item-map', '', 'map-place', { place: it.Place, id: it.EventScheduleId });
            at.setAttribute('aria-label', 'Show ' + it.Place + ' on the map');
            at.appendChild(icon('fa-location-dot'));
            d.appendChild(at);
        }
        var pinned = S.pins.indexOf(+it.EventScheduleId) >= 0;
        var pin = btn('evm-item-pin', '', 'pin', { id: it.EventScheduleId });
        pin.setAttribute('aria-pressed', pinned ? 'true' : 'false');
        pin.setAttribute('aria-label', 'Pin ' + it.Title);
        pin.appendChild(icon(pinned ? 'fa-star' : 'fa-regular fa-star'));
        d.appendChild(pin);
        return d;
    }

    function section(tab) { return $('evm-sec-' + tab); }

    // Returns the content container of a section, creating the h2 when the server did not.
    function bodyOf(tab) {
        var sec = section(tab);
        if (!sec) return null;
        var h = $('evm-h-' + tab);
        if (!h) {
            h = el('h2', 'evm-section-title', TAB_TITLES[tab]);
            h.id = 'evm-h-' + tab;
            sec.insertBefore(h, sec.firstChild);
        }
        h.tabIndex = -1;
        var b = sec.querySelector('.evm-body-' + tab);
        if (!b) { b = el('div', 'evm-body-' + tab); sec.appendChild(b); }
        // Drop server-rendered no-JS content (everything except the heading and our container).
        Array.prototype.slice.call(sec.children).forEach(function (c) { if (c !== h && c !== b && !c.hasAttribute('data-evm-keep')) sec.removeChild(c); });
        return clear(b);
    }

    // ---- Today

    function renderToday() {
        var b = bodyOf('today');
        if (!b) return;
        var p = S.payload, e = p.Event, me = p.Me, st = state(), now = nowN();
        b.appendChild(masthead(e));
        // Wide: the field (what's on) left, the context (paperwork, leading, pinned, meal,
        // counts) right; DOM order unchanged, so the field still reads first.
        var wide = isWide(), field = b, side = b;
        b.classList.toggle('evm-two-col', wide);
        if (wide) {
            field = b.appendChild(el('div', 'evm-today-col evm-today-field'));
            side = b.appendChild(el('div', 'evm-today-col evm-today-side'));
        }

        if (st === 'ended') {
            var endC = card('This event has ended.');
            endC.appendChild(el('p', '', 'Thanks for coming!'));
            if (me && me.SignedIn && me.ClassName) endC.appendChild(el('p', 'evm-item-meta', 'You were signed in as ' + me.ClassName));
            endC.appendChild(link('evm-card-more', 'See the event page ›', S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId));
            field.appendChild(endC);
        }
        if (st === 'upcoming') {
            var s = EB.parseNaive(e.Start);
            var lbl = Core.upcomingLabel(e.Start, now);
            var when = lbl === 'TODAY' ? 'today' : lbl === 'TOMORROW' ? 'tomorrow' : EB.dayLabelLong(s.day);
            var cd = card('');
            var pEl = el('p', '');
            pEl.appendChild(document.createTextNode('Starts '));
            pEl.appendChild(el('strong', '', when + ' at ' + EB.fmtTime(s.min)));
            cd.appendChild(pEl);
            field.appendChild(cd);
        }

        // Field first: what's on leads; paperwork follows (DESIGN brief, wave 2).
        if (st === 'live') nowNextCards(field, now);
        if (st === 'upcoming') firstUp(field);
        if (me) statusBlock(side, me, st);
        leadingCard(side, me, st, now);
        pinnedCard(side, st, now);
        mealCard(side, now);
        countsStrip(side);
    }

    // Compact masthead (<= 96px): the event's banner when it has one; otherwise its own
    // heraldry or the HOST park/kingdom heraldry, unframed, on the neutral ground. The
    // event name lives in the app bar, so the masthead carries dates and place only.
    function masthead(e) {
        var v = S.payload.Venue || {};
        var place = [v.City, v.Province].filter(Boolean).join(', ');
        // "The Kingdom of X" -> "X" on this one line so it fits at 390 (full names elsewhere).
        var host = Core.shortHost(e.HostName || (e.Park && e.Park.Id ? e.Park.Name : e.Kingdom && e.Kingdom.Name) || '');
        var art = e.HeraldryUrl || e.HostHeraldryUrl || '';
        var m = el('div', 'evm-masthead ' + (e.BannerUrl ? 'evm-masthead-banner' : 'evm-masthead-plate'));
        if (e.BannerUrl) {
            m.style.backgroundImage = 'url("' + String(e.BannerUrl).replace(/["\\]/g, '\\$&') + '")';
            m.style.backgroundPosition = (e.BannerOffsetX != null ? e.BannerOffsetX : 50) + '% ' + (e.BannerOffsetY != null ? e.BannerOffsetY : 50) + '%';
            art = e.HeraldryUrl || '';
        }
        if (art) {
            var h = el('img', 'evm-masthead-heraldry');
            h.src = art; h.alt = ''; h.decoding = 'async'; h.width = 56; h.height = 56;
            h.addEventListener('error', function () { if (h.parentNode) h.parentNode.removeChild(h); });
            m.appendChild(h);
        }
        var t = el('div', 'evm-masthead-text');
        t.appendChild(el('div', 'evm-masthead-dates', dateRange()));
        var where = [place, host].filter(Boolean).join(' · ');
        if (where) t.appendChild(el('div', 'evm-masthead-meta', where));
        m.appendChild(t);
        return m;
    }

    // Grouped list (one inset card, row dividers) with its header outside, native style.
    function group(title, extraCls) {
        var g = el('section', 'evm-tgroup' + (extraCls ? ' ' + extraCls : ''));
        if (title) g.appendChild(el('h3', 'evm-tgroup-title', title));
        var l = el('div', 'evm-tgroup-list');
        g.appendChild(l);
        g.list = l;
        return g;
    }
    function groupMore(label, act, data) {
        var m = btn('evm-card-more evm-tgroup-more', '', act, data);
        m.appendChild(document.createTextNode(label));
        m.appendChild(icon('fa-chevron-right', 'evm-tgroup-chev'));
        return m;
    }
    function quiet(iconName, text, tone) {
        var q = el('div', 'evm-quiet' + (tone ? ' evm-quiet-' + tone : ''));
        if (iconName) q.appendChild(icon(iconName, 'evm-quiet-icon'));
        q.appendChild(el('span', '', text));
        return q;
    }

    // Paperwork. Signed in today: no card, no RSVP, one quiet line. Otherwise one compact
    // card: needs-action rows in the warn treatment, then RSVP while it still means
    // something (Core.showRsvp: never after the event, never once signed in today).
    function statusBlock(b, me, st) {
        var today = boardToday();
        var si = Core.signinStatus(me, today, st);
        var rsvp = Core.showRsvp(me, today, st);
        function row(text, sub, tone) {
            var r = el('div', 'evm-status-row' + (tone ? ' evm-has-icon evm-is-' + tone : ''));
            if (tone) r.appendChild(icon(tone === 'ok' ? 'fa-circle-check' : 'fa-triangle-exclamation', 'evm-state-icon'));
            var t = el('div', '');
            t.appendChild(document.createTextNode(text));
            if (sub) t.appendChild(el('div', 'evm-item-meta', sub));
            r.appendChild(t);
            return r;
        }
        var rows = [];
        if (si && si.tone !== 'ok') rows.push(row(si.text, si.sub, si.tone));
        if ((S.offline || S.errored) && S.lastOk) rows.push(row('Last updated ' + hhmm(S.lastOk), 'Sign-in and RSVP may have changed since.', 'warn'));
        if (me.Waivered === false) rows.push(row('No waiver on file \u2014 ask at gate', '', 'warn'));
        if (rows.length || rsvp) {
            var c = el('div', 'evm-status-card');
            rows.forEach(function (r) { c.appendChild(r); });
            if (rsvp) c.appendChild(rsvpControl(me));
            b.appendChild(c);
        }
        // The done states recede: a quiet footer line each.
        var q = el('div', 'evm-quiet-group');
        if (si && si.tone === 'ok') q.appendChild(quiet('fa-circle-check', si.text, 'ok'));
        if (st === 'ended' && !rsvp) q.appendChild(quiet('', me.Rsvp === 'going' ? 'You were going' : me.Rsvp === 'interested' ? 'You were interested' : 'No RSVP'));
        if (me.IsStaff) q.appendChild(quiet('fa-id-badge', 'You\u2019re staff: ' + (me.StaffRole || 'Staff')));
        if (me.CanManage) q.appendChild(link('evm-card-more evm-quiet-link', 'Manage this event \u203a', S.uir + 'Event/detail/' + ev().EventId + '/' + ev().DetailId));
        if (q.firstChild) b.appendChild(q);
    }

    function rsvpControl(me) {
        var wrap = el('div', 'evm-rsvp-wrap');
        var lbl = el('div', 'evm-rsvp-label', 'RSVP');
        lbl.id = 'evm-rsvp-label';
        wrap.appendChild(lbl);
        var g = el('div', 'evm-seg evm-rsvp');
        g.setAttribute('role', 'group');
        g.setAttribute('aria-labelledby', 'evm-rsvp-label');
        RSVP_OPTS.forEach(function (o) {
            var on = rsvpPressed(me.Rsvp, o[0]);
            var b = btn('evm-seg-opt evm-rsvp-opt', '', 'rsvp', { status: o[0] });
            if (on) b.appendChild(icon('fa-check', 'evm-seg-check'));
            b.appendChild(document.createTextNode(o[1]));
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            if (S.offline || S.auth) b.disabled = true;
            g.appendChild(b);
        });
        wrap.appendChild(g);
        inkSeg(g, 'rsvp');
        if (S.offline) {
            var off = el('div', 'evm-item-meta', 'You\u2019re offline \u2014 RSVP needs a connection. ');
            off.appendChild(btn('evm-card-more', 'Retry', 'retry'));
            wrap.appendChild(off);
        }
        return wrap;
    }

    function listCard(title, rows, moreLabel, moreAct, opts) {
        var g = group(title);
        rows.forEach(function (r) { g.list.appendChild(itemRow(r, opts)); });
        if (moreLabel) g.list.appendChild(groupMore(moreLabel.replace(/\s*\u203a$/, ''), moreAct));
        return g;
    }

    function nowNextCards(b, now) {
        var nn = EB.nowNext(S.payload.Schedule || [], now, ev().Start, ev().End);
        var nowRows = nn ? nn.now.map(rowFromNow) : [];
        var nextRows = nn ? nn.next.slice(0, 3).map(rowFromNow) : [];
        // Overnight / after the evening's last item: fill Up next from the following board day.
        if (nextRows.length < 3) {
            var skip = nowRows.concat(nextRows).map(function (r) { return r.item.EventScheduleId; });
            nextRows = nextRows.concat(Core.laterRows(S.payload.Schedule, now, ev().Start, ev().End, 3 - nextRows.length, skip));
        }
        if (!nowRows.length && !nextRows.length) {
            var c = card('');
            var left = Core.anythingLeft(S.payload.Schedule, now);
            c.appendChild(el('p', '', left ? 'Nothing on right now.' : 'Nothing else scheduled for this event.'));
            c.appendChild(btn('evm-card-more', 'See full agenda ›', 'goto', { tab: 'agenda' }));
            b.appendChild(c);
            return;
        }
        if (nowRows.length) {
            var g = listCard('Happening now', nowRows, nn.more > 0 ? '+ ' + nn.more + ' more' : '', 'goto', null);
            if (nn.more > 0) g.list.lastChild.setAttribute('data-tab', 'agenda');
            b.appendChild(g);
        }
        if (nextRows.length) b.appendChild(listCard('Up next', nextRows));
    }

    function firstUp(b) {
        var days = Core.days(S.payload);
        if (!days.length) return;
        var first = Core.firstDay(S.payload), d = Core.agendaDay(S.payload.Schedule, first, {});
        var rows = d.allDay.concat([].concat.apply([], d.groups.map(function (g) { return g.rows; }))).slice(0, 3);
        if (!rows.length) return;
        var g = listCard('First up', rows, 'See full agenda', 'goto', { day: first !== days[0] });
        g.list.lastChild.setAttribute('data-tab', 'agenda');
        b.appendChild(g);
    }

    function leadingCard(b, me, st, now) {
        if (!me) return;
        var items = Core.myDuties(S.payload.Schedule, me.MundaneId);
        if (st === 'live') items = items.filter(function (it) { return Core.isUpcomingOrOngoing(it, now); });
        if (!items.length) return;
        var rows = items.slice(0, 5).map(rowOf).filter(Boolean);
        b.appendChild(listCard('You\u2019re leading (' + items.length + ')', rows, items.length > 5 ? 'See all in Agenda' : '', 'mine', { day: true, meId: me.MundaneId }));
    }

    function pinnedCard(b, st, now) {
        var items = Core.pinned(S.payload.Schedule, S.pins);
        if (st === 'live') items = items.filter(function (it) { return Core.isUpcomingOrOngoing(it, now); });
        if (!items.length) return;
        var g = group('Pinned (' + items.length + ')');
        items.slice(0, 5).map(rowOf).filter(Boolean).forEach(function (r) { g.list.appendChild(itemRow(r, { day: true })); });
        g.appendChild(el('p', 'evm-tgroup-foot', 'Pins are saved on this phone only.'));
        b.appendChild(g);
    }

    function costText(it) {
        var m = Core.money(it.Cost);
        return m;
    }

    // One row: the next meal, tapping through to Feast (menus, allergens and staff live there).
    function mealCard(b, now) {
        var m = Core.nextMeal(S.payload.Schedule, now);
        if (!m) return;
        var g = group('Next meal');
        var row = rowOf(m);
        var r = btn('evm-trow', '', 'goto', { tab: 'feast' });
        catStyle(r, 'Feast and Food');
        var body = el('span', 'evm-trow-body');
        var t = el('span', 'evm-item-title');
        t.appendChild(icon('fa-utensils', 'evm-item-icon'));
        t.appendChild(document.createTextNode(' ' + m.Title));
        body.appendChild(t);
        var bits = [row ? (row.start.day !== boardToday() ? EB.dayLabel(row.start.day).slice(0, 3) + ' ' : '') + row.span : '', m.Location, costText(m)].filter(Boolean);
        body.appendChild(el('span', 'evm-item-meta', bits.join(' \u00b7 ')));
        var menu = menuPreview(m.Menu);
        if (menu) body.appendChild(el('span', 'evm-item-meta evm-trow-menu', menu));
        r.appendChild(body);
        r.appendChild(icon('fa-chevron-right', 'evm-tgroup-chev'));
        r.setAttribute('aria-label', m.Title + ', ' + bits.join(', ') + '. Open Feast');
        g.list.appendChild(r);
        b.appendChild(g);
    }

    // Calm stat line, not a card: "80 signed in · 30 here today · 21 going ›" -> People.
    function countsStrip(b) {
        var cn = S.payload.Counts || {};
        if (isStale()) {
            b.appendChild(el('p', 'evm-item-meta evm-counts-off', 'Counts hidden while offline \u2014 last updated ' + hhmm(S.lastOk) + '.'));
            return;
        }
        var multi = Core.days(S.payload).length > 1;
        var today = Core.hereToday(S.payload.Roster, boardToday());
        var parts = [[cn.Here || 0, multi ? 'signed in' : 'here']];
        if (multi && today) parts.push([today, 'here today']);
        if (cn.Going) parts.push([cn.Going, 'going']);
        var c = btn('evm-counts', '', 'goto', { tab: 'people' });
        c.appendChild(icon('fa-users', 'evm-counts-icon'));
        var line = el('span', 'evm-counts-line');
        // Number and label are separate flex items, so the name must be explicit.
        c.setAttribute('aria-label', parts.map(function (x) { return x[0] + ' ' + x[1]; }).join(', ') + '. Open People');
        parts.forEach(function (x, i) {
            if (i) { var dot = el('span', 'evm-count-sep', '\u00b7'); dot.setAttribute('aria-hidden', 'true'); line.appendChild(dot); }
            var s = el('span', 'evm-count');
            s.appendChild(el('strong', 'evm-count-n', String(x[0])));
            s.appendChild(document.createTextNode(' '));
            s.appendChild(el('span', 'evm-count-label', x[1]));
            line.appendChild(s);
        });
        c.appendChild(line);
        c.appendChild(icon('fa-chevron-right', 'evm-tgroup-chev'));
        b.appendChild(c);
    }

    // ---- Agenda

    function loadFilters() {
        var f = sget('s', ukey('filters', detailKey()));
        if (f) {
            S.day = f.day || ''; S.cats = Array.isArray(f.cats) ? f.cats : [];
            S.pinned = !!f.pinned; S.mine = !!f.mine; S.q = f.q || '';
            S.searchOpen = !!S.q;
        }
    }
    function resetFilters() {
        S.day = ''; S.cats = []; S.pinned = false; S.mine = false; S.q = ''; S.searchOpen = false;
        S.peopleQ = ''; S.peopleMode = 'all';
    }
    function saveFilters() {
        if (S.auth) return; // logged out: nothing more is stored on this phone
        sset('s', ukey('filters', detailKey()), { day: S.day, cats: S.cats, pinned: S.pinned, mine: S.mine, q: S.q });
    }

    function defaultDay() {
        var days = Core.days(S.payload), st = state();
        if (!days.length) return '';
        if (st === 'live') { var t = boardToday(); return days.indexOf(t) >= 0 ? t : days[0]; }
        return st === 'ended' ? days[days.length - 1] : Core.firstDay(S.payload);
    }

    function renderAgenda() {
        // Read before bodyOf() empties the tab.
        var oldChips = document.querySelector('#evm-sec-agenda .evm-ag-head .evm-chips');
        var chipScroll = oldChips ? oldChips.scrollLeft : 0;
        var b = bodyOf('agenda');
        if (!b) return;
        var p = S.payload, days = Core.days(p);
        // Wide: master (this body: header + list) and detail (a kept sibling pane) side by side.
        var split = isWide() && !!(p.Schedule && p.Schedule.length);
        agendaSplit(split, b);
        if (!p.Schedule || !p.Schedule.length) {
            b.appendChild(emptyState('fa-calendar-xmark', 'The schedule hasn\u2019t been posted yet.', 'Organisers add it on the event page. Check back soon.'));
            return;
        }
        if (!S.day || days.indexOf(S.day) < 0) S.day = defaultDay();
        // One sticky header block: search + Pinned, the day control, the category chips.
        var head = el('div', 'evm-ag-head');
        var row1 = el('div', 'evm-ag-row');
        row1.appendChild(searchField('evm-search-q', S.q, 'Search agenda', 'Search the agenda by title, place or person', 'search-clear'));
        // Labelled filter chip, so it is never mistaken for a row's own pin star.
        var pb = btn('evm-chip evm-pin-filter', '', 'pinned-toggle');
        pb.setAttribute('aria-pressed', S.pinned ? 'true' : 'false');
        pb.appendChild(icon(S.pinned ? 'fa-star' : 'fa-regular fa-star', 'evm-chip-icon'));
        pb.appendChild(document.createTextNode('Pinned'));
        row1.appendChild(pb);
        head.appendChild(row1);
        if (days.length > 1) {
            var dg = el('div', 'evm-seg evm-dayseg');
            dg.setAttribute('role', 'group'); dg.setAttribute('aria-label', 'Day');
            var today = boardToday(), live = state() === 'live';
            days.forEach(function (d) {
                var x = btn('evm-seg-opt evm-dayseg-opt', '', 'day', { day: d });
                if (d === today && live) {
                    var nd = el('span', 'evm-today-dot'); nd.setAttribute('aria-hidden', 'true');
                    x.appendChild(nd);
                    x.setAttribute('aria-current', 'date');
                }
                x.appendChild(document.createTextNode(EB.dayLabel(d).slice(0, 3) + ' ' + (+d.slice(8))));
                if (d === today && live) x.appendChild(sr(', today'));
                x.setAttribute('aria-pressed', d === S.day ? 'true' : 'false');
                dg.appendChild(x);
            });
            head.appendChild(dg);
            inkSeg(dg, 'day');
        }
        var chips = el('div', 'evm-chips evm-ag-chips');
        chips.setAttribute('role', 'group'); chips.setAttribute('aria-label', 'Category');
        function chip(cls, label, act, data, on, catName) {
            var c = btn('evm-chip' + (cls ? ' ' + cls : ''), '', act, data);
            if (catName) catStyle(c, catName);
            // Selected = check glyph + weight + fill, never colour alone.
            if (on) c.appendChild(icon('fa-check', 'evm-chip-icon evm-chip-check'));
            else if (catName) c.appendChild(icon(catIcon(catName), 'evm-chip-icon'));
            c.appendChild(document.createTextNode(label));
            c.setAttribute('aria-pressed', on ? 'true' : 'false');
            return c;
        }
        chips.appendChild(chip('', 'All', 'cat', { cat: '' }, !S.cats.length && !S.mine));
        if (p.Me && Core.myDuties(p.Schedule, p.Me.MundaneId).length) chips.appendChild(chip('evm-chip-mine', 'Mine', 'mine-toggle', null, S.mine));
        Core.categoriesPresent(p.Schedule, p.Categories || {}).forEach(function (n) {
            chips.appendChild(chip('', n, 'cat', { cat: n }, S.cats.indexOf(n) >= 0, n));
        });
        head.appendChild(chips);
        b.appendChild(head);
        if (chipScroll) chips.scrollLeft = chipScroll;
        var list = el('div', 'evm-agenda-list');
        list.id = 'evm-ag-list';
        list.tabIndex = -1; // takes focus when the last pinned row goes
        list.setAttribute('role', 'group'); list.setAttribute('aria-label', 'Agenda items');
        b.appendChild(list);
        var jump = btn('evm-jump-now', '', 'jump-now');
        jump.id = 'evm-jump-now'; jump.hidden = true;
        jump.setAttribute('aria-label', 'Jump to now');
        jump.appendChild(icon('fa-arrow-down', 'evm-jump-icon'));
        jump.appendChild(el('span', 'evm-jump-label', 'Now'));
        // Lives on <body>, not inside the Agenda section: the section is transformed during the tab
        // entrance and a transformed ancestor would turn this fixed pill into a section-relative one.
        var oldJump = $('evm-jump-now');
        if (oldJump && oldJump.parentNode) oldJump.parentNode.removeChild(oldJump);
        document.body.appendChild(jump);
        renderAgendaList();
    }



    // ---- UI motion: tab entrance, change highlights, toast/status/pill, scroll elevation --------
    // All short (<= 200ms; the change highlight is a slow fade), transform/opacity only, and driven
    // by something the user did or something that changed. Never on first load; none under
    // prefers-reduced-motion. WAAPI so nothing is left behind if a render replaces the node.
    var MOTION_EASE = 'cubic-bezier(.3,.9,.3,1)';
    function canAnimate() { return !reducedMotion() && !!Element.prototype.animate; }

    // Incoming tab: fade + a short slide from the side it sits on in the tab bar.
    function tabEnter(tab, dir) {
        var sec = section(tab);
        if (!sec || !dir || !canAnimate()) return;
        var dx = (dir > 0 ? 1 : -1) * 14;
        // The rail is vertical: the incoming tab rises or drops in from where it sits.
        var from = isWide() ? 'translateY(' + (dx * 0.7) + 'px)' : 'translateX(' + dx + 'px)';
        sec.animate([{ opacity: 0, transform: from }, { opacity: 1, transform: 'none' }], { duration: 170, easing: MOTION_EASE });
    }

    // Rows whose content changed (or that are new) after a refresh get a slow teal wash.
    function itemSig(it) {
        return [it.Title, it.StartTime, it.EndTime, it.Location, it.Category, it.Description, it.Modified].join('\u241f');
    }
    function changedItemIds(prevPayload, nextPayload) {
        var before = {};
        (prevPayload.Schedule || []).forEach(function (it) { before[it.EventScheduleId] = itemSig(it); });
        if (!Object.keys(before).length) return [];
        var out = [];
        (nextPayload.Schedule || []).forEach(function (it) {
            if (before[it.EventScheduleId] !== itemSig(it)) out.push(+it.EventScheduleId);
        });
        return out;
    }
    function flashRows(ids) {
        var shown = 0;
        if (!ids || !ids.length || !canAnimate()) return shown;
        ids.slice(0, 30).forEach(function (id) {
            document.querySelectorAll('.evm-item[data-id="' + id + '"]').forEach(function (n) {
                if (n.closest('.evm-ghost') || !n.offsetParent) return;
                shown++;
                n.classList.remove('evm-flash');
                void n.offsetWidth;
                n.classList.add('evm-flash');
                n.addEventListener('animationend', function done(e) {
                    if (e.target !== n) return;
                    n.classList.remove('evm-flash');
                    n.removeEventListener('animationend', done);
                });
            });
        });
        return shown;
    }
    // A change that arrives while its row is on another tab waits (90s) for the tab that shows it.
    function flashPending() {
        var f = S.pendingFlash;
        if (!f) return;
        if (Date.now() - f.at > 90000) { S.pendingFlash = null; return; }
        if (flashRows(f.ids)) S.pendingFlash = null;
    }
    // Items that just went live (a minute tick) pop their NOW badge in.
    function nowIds() {
        var ids = {};
        document.querySelectorAll('.evm-item.evm-is-now[data-id]').forEach(function (n) { ids[n.getAttribute('data-id')] = true; });
        return ids;
    }
    function popNewNow(before) {
        if (!canAnimate()) return;
        document.querySelectorAll('.evm-item.evm-is-now[data-id]').forEach(function (n) {
            if (before[n.getAttribute('data-id')]) return;
            var b = n.querySelector('.evm-badge-now');
            if (b) b.animate([{ opacity: 0, transform: 'scale(.6)' }, { opacity: 1, transform: 'scale(1.12)', offset: .6 }, { opacity: 1, transform: 'scale(1)' }], { duration: 260, easing: MOTION_EASE });
        });
    }

    // Show/hide with a short fade + rise, for elements toggled through the `hidden` attribute.
    // `base` is the element's own resting transform (the toast and the Now pill centre with translateX).
    function motionToggle(node, show, base) {
        if (!node) return;
        base = base || '';
        var tf = function (y) { return (base + ' translateY(' + y + 'px)').trim(); };
        if (node._evmAnim) { node._evmAnim.cancel(); node._evmAnim = null; }
        if (show) {
            var wasHidden = node.hidden;
            node.hidden = false;
            if (wasHidden && canAnimate()) {
                node._evmAnim = node.animate([{ opacity: 0, transform: tf(10) }, { opacity: 1, transform: tf(0) }], { duration: 160, easing: MOTION_EASE });
            }
            return;
        }
        if (node.hidden) return;
        if (!canAnimate()) { node.hidden = true; return; }
        var a = node._evmAnim = node.animate([{ opacity: 1, transform: tf(0) }, { opacity: 0, transform: tf(8) }], { duration: 120, easing: 'ease-in' });
        a.onfinish = function () { node._evmAnim = null; node.hidden = true; };
    }

    // Scroll elevation: the app bar and any pinned header gain a soft shadow once content moves under them.
    function updateStuck() {
        var y = root.pageYOffset;
        document.body.classList.toggle('evm-scrolled', y > 2);
        document.querySelectorAll('.evm-ag-head, .evm-body-people .evm-search').forEach(function (h) {
            if (!h.offsetParent) return;
            var top = parseFloat(getComputedStyle(h).top) || 0;
            h.classList.toggle('evm-stuck', y > 2 && h.getBoundingClientRect().top <= top + 0.5);
        });
    }
    var stuckQueued = false;
    function queueStuck() {
        if (stuckQueued) return;
        stuckQueued = true;
        root.requestAnimationFrame(function () { stuckQueued = false; updateStuck(); });
    }

    // ---- filter motion -----------------------------------------------------------------------
    // Filtering rebuilds the list, so the motion is done around the rebuild: snapshot the rows that
    // are on screen, rebuild, then (FLIP) glide surviving rows from their old position, fade new
    // rows in, and fade removed rows out as short-lived ghost copies. ~110-150ms. Visible rows
    // only (a 100-row day stays cheap); none under prefers-reduced-motion; day switches skip it.
    var LIST_EASE = 'cubic-bezier(.3,.9,.3,1)';
    var LIST_SEL = '.evm-item[data-id], .evm-group-time, .evm-now-rule';
    function listKey(n) {
        if (n.classList.contains('evm-item')) return 'i:' + n.getAttribute('data-id');
        if (n.classList.contains('evm-now-rule')) return 'now';
        return 'h:' + n.textContent.trim();
    }
    function inBand(r) { return r.bottom > -60 && r.top < (root.innerHeight || 800) + 60; }
    function listSnap() {
        var list = $('evm-ag-list');
        if (!list || S.tab !== 'agenda' || reducedMotion() || !Element.prototype.animate) return null;
        var snap = { map: {}, rows: [] };
        list.querySelectorAll(LIST_SEL).forEach(function (n) {
            var r = n.getBoundingClientRect();
            if (!inBand(r)) return;
            var o = { key: listKey(n), top: r.top, left: r.left, width: r.width, node: n.cloneNode(true) };
            snap.map[o.key] = o;
            snap.rows.push(o);
        });
        return snap.rows.length ? snap : null;
    }
    function listPlay(snap) {
        var list = $('evm-ag-list');
        if (!snap || !list) return;
        var lr = list.getBoundingClientRect(), seen = {};
        list.querySelectorAll(LIST_SEL).forEach(function (n) {
            var k = listKey(n);
            seen[k] = true;
            var r = n.getBoundingClientRect();
            if (!inBand(r)) return;
            var old = snap.map[k];
            if (old) {
                var dy = old.top - r.top;
                if (Math.abs(dy) > 1) n.animate([{ transform: 'translateY(' + dy + 'px)' }, { transform: 'none' }], { duration: 150, easing: LIST_EASE });
            } else {
                n.animate([{ opacity: 0, transform: 'translateY(6px) scale(.98)' }, { opacity: 1, transform: 'none' }], { duration: 140, easing: 'ease-out' });
            }
        });
        snap.rows.forEach(function (o) {
            if (seen[o.key]) return;
            var g = o.node;
            [g].concat(Array.prototype.slice.call(g.querySelectorAll('[id],[data-act]'))).forEach(function (x) { x.removeAttribute('id'); x.removeAttribute('data-act'); });
            var w = el('div', 'evm-group evm-ghost');
            w.setAttribute('aria-hidden', 'true');
            w.inert = true;
            w.style.cssText = 'position:absolute;margin:0;pointer-events:none;left:' + (o.left - lr.left) + 'px;top:' + (o.top - lr.top) + 'px;width:' + o.width + 'px;';
            w.appendChild(g);
            list.appendChild(w);
            var a = w.animate([{ opacity: 1, transform: 'none' }, { opacity: 0, transform: 'scale(.96)' }], { duration: 90, easing: 'ease-out', fill: 'forwards' });
            a.onfinish = a.oncancel = function () { if (w.parentNode) w.parentNode.removeChild(w); };
        });
    }
    function filterAnim(fn) {
        var snap = listSnap();
        fn();
        if (snap) listPlay(snap);
    }

    function renderAgendaList() {
        var list = $('evm-ag-list');
        if (!list) return;
        clear(list);
        S.agRows = fillAgendaList(list);
        watchNowRule(); // also for an empty list or search results: no rule, no Now button
        if (S.agSplit) syncAgendaSel();
    }

    // Builds the list; returns the rows shown, in list order (for the wide selection).
    function fillAgendaList(list) {
        var p = S.payload, now = nowN(), live = state() === 'live';
        var opts = { cats: S.cats, pins: S.pins, pinned: S.pinned, mine: S.mine, meId: p.Me ? p.Me.MundaneId : 0 };
        var dayName = S.day ? EB.dayLabel(S.day) : '';
        if (S.q.trim()) {
            var rows = Core.search(p.Schedule, S.q).filter(function (r) {
                if (S.pinned && S.pins.indexOf(+r.item.EventScheduleId) < 0) return false;
                return true;
            });
            if (!rows.length) {
                var e = emptyState('fa-magnifying-glass', 'No results for \u201C' + S.q + '\u201D.', '', 'Clear search', 'search-clear');
                list.appendChild(e);
                return [];
            }
            rows.forEach(function (r) { list.appendChild(itemRow(r, { day: true })); });
            return rows;
        }
        var d = Core.agendaDay(p.Schedule, S.day, opts);
        if (!d.allDay.length && !d.groups.length) {
            if (S.pinned && !S.pins.length) {
                list.appendChild(emptyState('fa-star', 'No pins yet.', 'Tap the star on any item to add it to your agenda. Pins are saved on this phone only.'));
            } else if (S.cats.length || S.mine || S.pinned) {
                list.appendChild(emptyState('fa-filter', 'No ' + (S.cats.join(', ') || (S.mine ? 'led' : 'pinned')) + ' items on ' + dayName + '.', '', 'Clear filters', 'filters-clear'));
            } else {
                list.appendChild(emptyState('fa-calendar', 'Nothing scheduled on ' + dayName + '.'));
            }
            return [];
        }
        if (d.allDay.length) {
            var g0 = el('div', 'evm-group');
            g0.appendChild(el('div', 'evm-group-time', 'All day'));
            d.allDay.forEach(function (r) { g0.appendChild(itemRow(r)); });
            list.appendChild(g0);
        }
        var isToday = live && S.day === boardToday();
        var np = EB.parseNaive(now);
        var nowMin = np ? np.min + (np.day === S.day ? 0 : 0) : 0;
        if (np && np.min < 300) nowMin = np.min + 1440;
        var ruleDone = !isToday;
        d.groups.forEach(function (g) {
            if (!ruleDone && g.min > nowMin) { list.appendChild(nowRule(now)); ruleDone = true; }
            var gel = el('div', 'evm-group');
            gel.appendChild(el('div', 'evm-group-time', g.label));
            g.rows.forEach(function (r) { gel.appendChild(itemRow(r)); });
            list.appendChild(gel);
        });
        if (!ruleDone) list.appendChild(nowRule(now));
        return d.allDay.concat([].concat.apply([], d.groups.map(function (g) { return g.rows; })));
    }

    function nowRule(now) {
        var r = el('div', 'evm-now-rule', 'now ' + tlabel(now));
        r.id = 'evm-now-rule';
        return r;
    }

    // Bottom edge of the sticky chrome above the content (app bar + env + status + agenda head).
    function stickyBottom() {
        var h = document.querySelector('#evm-sec-agenda .evm-ag-head');
        if (h && S.tab === 'agenda') return Math.round((parseFloat(getComputedStyle(h).top) || 0) + h.offsetHeight);
        var m = S.main ? parseFloat(getComputedStyle(S.main).paddingTop) : 0;
        return Math.max(0, Math.round((m || 16) - 16));
    }

    // 'Jump to now': shown while the now-rule is outside the visible band (under the sticky
    // header or below the tab bar); the arrow says which way now is.
    function watchNowRule() {
        var rule = $('evm-now-rule'), jump = $('evm-jump-now');
        if (!jump) return;
        if (S.io) { S.io.disconnect(); S.io = null; }
        positionJump();
        if (!rule) { motionToggle(jump, false, 'translateX(-50%)'); return; }
        if (!root.IntersectionObserver) { motionToggle(jump, S.tab === 'agenda', 'translateX(-50%)'); return; }
        var tb = document.querySelector('.evm-tabbar');
        // Wide: the tab bar is the side rail, so nothing covers the bottom edge.
        var bottom = isWide() ? 0 : tb ? Math.round(tb.getBoundingClientRect().height) : 60;
        S.io = new root.IntersectionObserver(function (es) {
            var e = es[es.length - 1];
            motionToggle(jump, !(e.isIntersecting || S.tab !== 'agenda'), 'translateX(-50%)');
            jumpArrow();
        }, { rootMargin: '-' + stickyBottom() + 'px 0px -' + bottom + 'px 0px' });
        S.io.observe(rule);
        jumpArrow();
    }

    // The observer only fires on crossings (a jump scroll can skip past the band), so the
    // arrow is also refreshed on scroll.
    function jumpArrow() {
        var rule = $('evm-now-rule'), jump = $('evm-jump-now');
        if (!rule || !jump || jump.hidden) return;
        var ic = jump.querySelector('.evm-jump-icon');
        var up = jumpDir(rule.getBoundingClientRect().top, stickyBottom()) === 'up';
        if (ic) ic.className = 'fa-solid ' + (up ? 'fa-arrow-up' : 'fa-arrow-down') + ' evm-jump-icon';
    }

    function jumpToNow() {
        var rule = $('evm-now-rule');
        if (!rule) return;
        var reduce = root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches;
        // Land the rule just under the sticky header, with the previous row's tail in view.
        var y = rule.getBoundingClientRect().top + root.pageYOffset - stickyBottom() - 72;
        root.scrollTo({ top: Math.max(0, y), behavior: reduce ? 'auto' : 'smooth' });
    }

    // Wide: the Now pill centres on the master (list) column, the column the rule lives in.
    function positionJump() {
        var jump = $('evm-jump-now');
        if (!jump) return;
        var m = S.agSplit ? document.querySelector('#evm-sec-agenda .evm-ag-master') : null;
        if (!m || !m.offsetWidth) { jump.style.left = ''; return; }
        var r = m.getBoundingClientRect();
        jump.style.left = Math.round(r.left + r.width / 2) + 'px';
    }

    // ---- wide Agenda: master-detail ----------------------------------------------------------
    // Wide only. #evm-sec-agenda.evm-ag-split is a two-column grid: the master (the Agenda body,
    // .evm-ag-master: sticky header + list, scrolling with the page) and the detail pane
    // (#evm-ag-detail.evm-ag-detail: sticky, its own scroll) showing S.agSel. The pane is a kept
    // sibling of the body (data-evm-keep), so list rebuilds never detach it: focus inside it and
    // its scroll position survive filter changes, ticks and polls. A row tap selects (no dialog);
    // the phone keeps the bottom sheet. Selection rules: EvmCore.agendaDefaultSel / agendaSelResolve.
    function agendaSplit(on, body) {
        var sec = section('agenda');
        S.agSplit = on;
        sec.classList.toggle('evm-ag-split', on);
        body.classList.toggle('evm-ag-master', on);
        var pane = $('evm-ag-detail');
        if (!on) {
            if (pane && pane.parentNode) pane.parentNode.removeChild(pane);
            S.agShown = null; S.agSig = '';
            return;
        }
        if (pane) return;
        pane = el('div', 'evm-ag-detail');
        pane.id = 'evm-ag-detail';
        pane.setAttribute('data-evm-keep', '');
        pane.setAttribute('role', 'region');
        var lbl = sr('Item details');
        lbl.id = 'evm-ag-d-label';
        pane.appendChild(lbl);
        pane.setAttribute('aria-labelledby', 'evm-ag-d-label');
        var bar = el('div', 'evm-ag-d-bar');
        var day = el('span', 'evm-ag-d-day');
        day.id = 'evm-ag-d-day';
        bar.appendChild(day);
        [[-1, 'Previous item', 'fa-chevron-up'], [1, 'Next item', 'fa-chevron-down']].forEach(function (x) {
            var b = btn('evm-ag-step', '', 'ag-step', { dir: x[0] });
            b.setAttribute('aria-label', x[1]);
            b.setAttribute('aria-disabled', 'true');
            b.appendChild(icon(x[2]));
            bar.appendChild(b);
        });
        pane.appendChild(bar);
        var pb = el('div', 'evm-ag-d-body');
        pb.id = 'evm-ag-d-body';
        pane.appendChild(pb);
        sec.appendChild(pane);
        S.agShown = null; S.agSig = '';
    }

    // The shown list as [{ id, t }] in list order (t = start in absolute minutes).
    function agList() {
        return (S.agRows || []).map(function (r) { return { id: +r.item.EventScheduleId, t: Core.itemStartAbs(r.item) }; });
    }
    function agRowEl(id) {
        return document.querySelector('#evm-ag-list > .evm-group:not(.evm-ghost) > .evm-item[data-id="' + (+id) + '"], #evm-ag-list > .evm-item[data-id="' + (+id) + '"]');
    }
    function setAgSel(id) {
        S.agSel = id === null || id === undefined ? null : +id;
        var it = S.agSel !== null ? findItem(S.agSel) : null;
        S.agSelT = it ? Core.itemStartAbs(it) : null;
    }
    function agDefault() {
        var p = S.payload, live = state() === 'live';
        return Core.agendaDefaultSel(S.agRows, nowN(), {
            isToday: live && (!!S.q.trim() || S.day === boardToday()), meId: p.Me ? p.Me.MundaneId : 0, pins: S.pins
        });
    }
    function agFiltered() { return !!(S.cats.length || S.mine || S.pinned || S.q.trim()); }

    // After every list build: keep the selection (re-applied by id, so it survives the filter
    // FLIP rebuild), pick the default when there is none (only while Agenda is showing), and
    // fall back when a refresh deleted the selected item.
    function syncAgendaSel() {
        var sel = S.agSel, exists = sel !== null && !!findItem(sel);
        if (exists) S.agSelT = Core.itemStartAbs(findItem(sel)); // a refresh may have moved it
        if (!exists && (sel !== null || S.tab === 'agenda')) {
            var r = Core.agendaSelResolve(sel, S.agSelT, agList(), exists, agDefault());
            setAgSel(r.id);
            if (r.removed && S.tab === 'agenda') {
                toast('That item was removed.');
                if (/\/item[-\/]\d+/.test(root.location.hash)) {
                    try { root.history.replaceState(null, '', '#agenda' + (S.agSel !== null ? '/item-' + S.agSel : '')); } catch (e) { /* ignore */ }
                }
            }
        }
        markAgSel();
        renderAgendaDetail();
    }

    function markAgSel() {
        document.querySelectorAll('#evm-ag-list .evm-item.evm-is-selected').forEach(function (n) {
            n.classList.remove('evm-is-selected');
            var o = n.querySelector('.evm-item-open');
            if (o) o.removeAttribute('aria-current');
        });
        var row = S.agSel !== null ? agRowEl(S.agSel) : null;
        if (row) {
            row.classList.add('evm-is-selected');
            var o = row.querySelector('.evm-item-open');
            if (o) o.setAttribute('aria-current', 'true');
        }
        updateAgSteps();
    }

    function updateAgSteps() {
        var pane = $('evm-ag-detail');
        if (!pane) return;
        var list = agList();
        pane.querySelectorAll('.evm-ag-step').forEach(function (b) {
            var ok = S.agSel !== null && !!Core.agendaNeighbour(list, S.agSel, +b.getAttribute('data-dir'), S.agSelT);
            b.setAttribute('aria-disabled', ok ? 'false' : 'true');
        });
    }

    // Rebuilds the pane body only when what it shows changed (another item, or this item's data);
    // pin state is patched in place by togglePin. A new selection cross-fades in (120ms), never
    // on first paint and never under reduced motion.
    function renderAgendaDetail() {
        var pane = $('evm-ag-detail'), body = $('evm-ag-d-body');
        if (!pane || !body) return;
        var it = S.agSel !== null ? findItem(S.agSel) : null;
        var empty = !it ? (!(S.agRows || []).length && agFiltered() ? 'filtered' : 'none') : '';
        var sig = it ? S.agSel + '|' + JSON.stringify(it) : 'empty|' + empty;
        if (sig === S.agSig) return;
        var prev = S.agShown, same = !!it && prev === +it.EventScheduleId;
        var y = same ? pane.scrollTop : 0;
        clear(body);
        var bar = pane.querySelector('.evm-ag-d-bar');
        if (it) {
            itemContent(body, it, 'evm-ag-d-title', true);
            pane.setAttribute('aria-labelledby', 'evm-ag-d-label evm-ag-d-title');
            var row = rowOf(it);
            $('evm-ag-d-day').textContent = row ? EB.dayLabelLong(row.start.day) : '';
        } else {
            body.appendChild(empty === 'filtered'
                ? emptyState('fa-filter', 'Nothing selected', 'No items match these filters.', 'Clear filters', 'filters-clear-all')
                : emptyState('fa-rectangle-list', 'Nothing selected', 'Choose an item in the list to see its details here.'));
            pane.setAttribute('aria-labelledby', 'evm-ag-d-label');
            $('evm-ag-d-day').textContent = '';
        }
        if (bar) bar.hidden = !it;
        pane.classList.toggle('evm-is-empty', !it);
        S.agSig = sig;
        S.agShown = it ? +it.EventScheduleId : null;
        pane.scrollTop = y;
        if (it && !same && prev !== null && canAnimate()) {
            body.animate([{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }], { duration: 120, easing: MOTION_EASE });
        }
        updateAgSteps();
    }

    // o.hash: write #agenda/item-N (replace, so Back leaves the tab); o.reveal: 'center' | 'nearest'.
    function selectAgItem(id, o) {
        o = o || {};
        if (!findItem(id)) return;
        setAgSel(id);
        markAgSel();
        renderAgendaDetail();
        if (o.hash !== false) { try { root.history.replaceState(null, '', '#agenda/item-' + (+id)); } catch (e) { /* ignore */ } }
        if (o.reveal) revealAgRow(+id, o.reveal, o.smooth);
    }

    // Bring a row into the band under the sticky header: centred (deep link) or the least scroll.
    function revealAgRow(id, mode, smooth) {
        var row = agRowEl(id);
        if (!row) return;
        var r = row.getBoundingClientRect(), top = stickyBottom() + 12, bottom = (root.innerHeight || 800) - 24;
        var dy;
        if (mode === 'center') dy = r.top - (top + Math.max(0, (bottom - top - r.height) / 2));
        else if (r.top < top) dy = r.top - top;
        else if (r.bottom > bottom) dy = r.bottom - bottom;
        else return;
        root.scrollTo({ top: Math.max(0, root.pageYOffset + dy), behavior: smooth && !reducedMotion() ? 'smooth' : 'auto' });
    }

    // Whether a row is outside the band between the sticky header and the bottom edge.
    function agRowOffscreen(id) {
        var row = agRowEl(id);
        if (!row) return false;
        var r = row.getBoundingClientRect();
        return r.top < stickyBottom() || r.bottom > (root.innerHeight || 800);
    }

    function stepAgSel(dir) {
        var nb = S.agSel !== null ? Core.agendaNeighbour(agList(), S.agSel, dir, S.agSelT) : null;
        if (!nb) return;
        selectAgItem(nb.id, { reveal: 'nearest', smooth: true });
        var it = findItem(nb.id);
        announce('Item ' + (nb.index + 1) + ' of ' + nb.total + ': ' + (it ? it.Title : ''));
    }

    // ArrowUp / ArrowDown on a list row: focus and select the neighbouring row. Only from a row
    // (never the search field or other controls), and the key is consumed only when handled.
    function agArrowKey(e) {
        if ((e.key !== 'ArrowDown' && e.key !== 'ArrowUp') || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
        if (!S.agSplit || S.sheet || S.tab !== 'agenda') return;
        var t = e.target;
        if (!t || !t.classList || !t.classList.contains('evm-item-open') || !t.closest('#evm-ag-list') || t.closest('.evm-ghost')) return;
        var rows = Array.prototype.filter.call(document.querySelectorAll('#evm-ag-list .evm-item-open'), function (n) { return !n.closest('.evm-ghost'); });
        var j = rows.indexOf(t) + (e.key === 'ArrowDown' ? 1 : -1);
        if (rows.indexOf(t) < 0 || j < 0 || j >= rows.length) return;
        e.preventDefault();
        try { rows[j].focus({ preventScroll: true }); } catch (x) { rows[j].focus(); }
        selectAgItem(rows[j].getAttribute('data-id'), { reveal: 'nearest' });
    }

    // Wide: switching the day keeps the selection when it is on the new day (or a search spans
    // days); otherwise the pane re-defaults for that day (EvmCore.agendaKeepSelOnDay /
    // agendaDefaultSel) and the new row is brought into view.
    function agDayChanged() {
        var it = S.agSplit && S.agSel !== null ? findItem(S.agSel) : null, row = it ? rowOf(it) : null;
        var redefault = S.agSplit && S.agSel !== null && !Core.agendaKeepSelOnDay(row ? row.start.day : null, S.day, !!S.q.trim());
        if (redefault) setAgSel(null);
        renderAgenda();
        if (!redefault || S.agSel === null) return;
        if (/\/item[-\/]\d+/.test(root.location.hash)) { try { root.history.replaceState(null, '', '#agenda/item-' + S.agSel); } catch (e) { /* ignore */ } }
        if (agRowOffscreen(S.agSel)) revealAgRow(S.agSel, 'center');
    }

    // A deep link shows the day its item is on. Returns whether the day changed.
    function agShowDay(it) {
        var row = rowOf(it);
        if (S.q.trim() || !row || row.start.day === S.day || Core.days(S.payload).indexOf(row.start.day) < 0) return false;
        S.day = row.start.day;
        saveFilters();
        return true;
    }

    // ---- Feast

    function renderFeast() {
        var b = bodyOf('feast');
        if (!b) return;
        var p = S.payload, meals = Core.meals(p.Schedule), now = nowN();
        // Wide: meals left; the viewer's dietary profile, the feast staff line and the allergen
        // note in a side column that stays in view (it comes first in the DOM, as on the phone).
        var wide = isWide(), main = b, side = b;
        b.classList.toggle('evm-two-col', wide);
        if (wide) {
            side = b.appendChild(el('div', 'evm-feast-col evm-feast-side'));
            main = b.appendChild(el('div', 'evm-feast-col evm-feast-main'));
        }
        // Safety first: the viewer's own needs lead the tab when they have any.
        if (p.Me) side.appendChild(dietCard(p.Me));
        if (!meals.length) {
            main.appendChild(emptyState('fa-utensils', 'No meals posted for this event.', 'If there\u2019s a feast, its details will appear here once feast staff add it.'));
        } else {
            var noMenus = !meals.some(function (m) { return m.Menu && m.Menu.trim(); });
            // Feast staff drawn from the event's staff list (not a meal's own leads) are the same
            // for every meal: say it once here, not once per card.
            var shared = feastContacts({});
            var notes = el('div', 'evm-feast-notes');
            if (shared.length) notes.appendChild(runByLine(shared, 'Feast run by '));
            if (noMenus) notes.appendChild(el('p', 'evm-item-meta', 'Menu not posted yet.'));
            if (notes.firstChild) side.appendChild(notes);
            var byDay = {}, order = [];
            meals.forEach(function (m) {
                var sg = EB.segments(m)[0];
                if (!sg) return;
                if (!byDay[sg.day]) { byDay[sg.day] = []; order.push(sg.day); }
                byDay[sg.day].push(m);
            });
            order.forEach(function (day) {
                var g = el('div', 'evm-meal-day');
                g.appendChild(el('h3', 'evm-tgroup-title', EB.dayDateLabel(day)));
                byDay[day].forEach(function (m) { g.appendChild(mealCardFull(m, now)); });
                main.appendChild(g);
            });
        }
        var note = el('p', 'evm-item-meta', 'Allergen notes come from the feast staff. If in doubt, ask them before you eat.');
        side.appendChild(note);
    }

    // "Run by A, B" / "Run by A +2": compact, linked, muted.
    function runByLine(people, prefix) {
        var l = el('p', 'evm-item-meta evm-run-by');
        l.appendChild(icon('fa-user', 'evm-meta-icon'));
        l.appendChild(document.createTextNode(prefix));
        var ns = Core.namesShort(people, 2);
        ns.shown.forEach(function (x, i) {
            if (i) l.appendChild(document.createTextNode(', '));
            l.appendChild(link('evm-inline-link', x.name, profileUrl(x.id)));
        });
        if (ns.more) {
            l.appendChild(document.createTextNode(' +' + ns.more));
            l.appendChild(sr(' more: ' + people.slice(1).map(function (x) { return x.name; }).join(', ')));
        }
        return l;
    }

    function dietTags(text) {
        var g = Core.dietGlyphs(text);
        if (!g.tags.length) return null;
        var w = el('div', 'evm-diet-tags');
        g.tags.forEach(function (t) {
            var x = el('span', 'evm-diet-tag');
            x.appendChild(icon(t.icon));
            x.appendChild(document.createTextNode(t.label));
            w.appendChild(x);
        });
        w.allTagged = g.all;
        return w;
    }

    function mealCardFull(m, now) {
        var live = state() === 'live';
        var row = rowOf(m);
        var past = live && itemPast(m, now);
        var isNow = live && itemOn(m, now);
        var c = el('div', 'evm-meal');
        c.setAttribute('data-id', m.EventScheduleId);
        catStyle(c, 'Feast and Food');
        if (past && !S.mealOpen[m.EventScheduleId]) {
            // Done: one 44px row, the category icon, tap to expand.
            c.classList.add('evm-meal-past');
            var one = btn('evm-meal-past-row', '', 'meal-open', { id: m.EventScheduleId });
            one.setAttribute('aria-expanded', 'false');
            one.appendChild(icon('fa-utensils', 'evm-item-icon'));
            var tl = el('span', 'evm-meal-past-title', m.Title);
            one.appendChild(tl);
            one.appendChild(el('span', 'evm-meal-past-meta', (row ? row.span + ' \u00b7 ' : '') + 'done'));
            one.appendChild(icon('fa-chevron-down', 'evm-tgroup-chev'));
            c.appendChild(one);
            return c;
        }
        var t = el('h3', 'evm-card-title');
        t.appendChild(icon('fa-utensils', 'evm-item-icon'));
        t.appendChild(document.createTextNode(' ' + m.Title + ' '));
        if (isNow) t.appendChild(el('span', 'evm-badge evm-badge-now', 'NOW'));
        c.appendChild(t);
        var bits = [row ? row.span : '', m.Location, costText(m)].filter(Boolean);
        c.appendChild(el('div', 'evm-item-meta', bits.join(' · ')));
        var tags = m.Dietary ? dietTags(m.Dietary) : null;
        if (tags) c.appendChild(tags);
        if (m.Menu && m.Menu.trim()) {
            var menu = el('div', 'evm-meal-menu');
            var lines = m.Menu.split('\n');
            var mt = el('div', 'evm-meal-lines');
            lines.slice(0, S.mealOpen['m' + m.EventScheduleId] ? lines.length : 6).forEach(function (ln) { mt.appendChild(el('div', '', ln)); });
            menu.appendChild(mt);
            if (lines.length > 6) menu.appendChild(btn('evm-card-more', S.mealOpen['m' + m.EventScheduleId] ? 'Show less' : 'Show full menu', 'menu-more', { id: m.EventScheduleId }));
            c.appendChild(menu);
        }
        if (m.Dietary && !(tags && tags.allTagged)) {
            var dr = el('div', 'evm-meal-row');
            dr.appendChild(el('strong', '', 'Dietary '));
            dr.appendChild(document.createTextNode(m.Dietary));
            c.appendChild(dr);
        }
        if (m.Allergens) {
            var al = el('div', 'evm-meal-allergens');
            al.appendChild(icon('fa-triangle-exclamation'));
            al.appendChild(el('strong', '', ' Allergens '));
            al.appendChild(document.createTextNode(m.Allergens));
            c.appendChild(al);
        }
        if (m.Description) { var ds = el('div', 'evm-meal-row'); appendLinked(ds, m.Description); c.appendChild(ds); }
        // Only a meal's OWN leads go on the card; the shared feast staff line sits at the top.
        var own = (m.Leads || []).map(function (l) { return { id: l.MundaneId, name: l.Persona }; });
        if (own.length) c.appendChild(runByLine(own, 'Run by '));
        var acts = actGrid(2, 'row');
        acts.appendChild(pinAct(m));
        acts.appendChild(actBtn('fa-calendar-plus', 'Calendar', 'ics-item', { id: m.EventScheduleId }));
        c.appendChild(acts);
        return c;
    }

    // Meal leads, else staff leading 'Feast and Food', else staff whose role reads as feast.
    function feastContacts(m) {
        var all = S.payload.Staff || [];
        var pick = function (s) { return { id: s.MundaneId, name: s.Persona, role: s.RoleName || '' }; };
        var out = ((m && m.Leads) || []).map(function (l) { return { id: l.MundaneId, name: l.Persona, role: '' }; });
        if (!out.length) out = all.filter(function (s) { return (s.LeadCategories || []).indexOf('Feast and Food') >= 0; }).map(pick);
        if (!out.length) out = all.filter(function (s) { return /feast|food|tavern|kitchen/i.test(s.RoleName || ''); }).map(pick);
        return out;
    }

    // The event's lead contact: staff whose role names the autocrat (or event lead).
    function helpContact() {
        var re = /auto-?crat|\bevent\s*(lead|head|coordinator|organi[sz]er)\b/i;
        var all = S.payload.Staff || [];
        for (var i = 0; i < all.length; i++) if (re.test(all[i].RoleName || '') && !/feast|food/i.test(all[i].RoleName)) return all[i];
        return null;
    }

    function helpLine() {
        var h = helpContact();
        if (!h) return null;
        var p = el('p', 'evm-item-meta evm-help-line');
        p.appendChild(document.createTextNode('Need help? Ask '));
        p.appendChild(link('evm-inline-link', h.Persona, profileUrl(h.MundaneId)));
        p.appendChild(document.createTextNode(' (' + h.RoleName + '), or any staffer.'));
        return p;
    }

    // Your needs: a card at the top when there is anything to show; otherwise one line.
    function dietCard(me) {
        var d = me.Dietary, edit = profileUrl(me.MundaneId);
        if (d === undefined && S.fromSnap) return quiet('fa-circle-info', 'Your dietary profile isn\u2019t kept for offline use.');
        var labels = d && !d.NoRestrictions ? (d.Labels || []) : [];
        if (!labels.length) {
            var q = el('p', 'evm-diet-line');
            if (d && d.NoRestrictions) {
                q.appendChild(icon('fa-circle-check', 'evm-quiet-icon evm-ok-ink'));
                q.appendChild(document.createTextNode(' No dietary restrictions \u00b7 '));
                q.appendChild(link('evm-inline-link', 'Edit', edit));
            } else {
                q.appendChild(icon('fa-utensils', 'evm-quiet-icon'));
                q.appendChild(document.createTextNode(' '));
                q.appendChild(link('evm-inline-link', 'Set dietary preferences', edit));
            }
            return q;
        }
        var c = el('div', 'evm-diet');
        c.appendChild(el('h3', 'evm-card-title', 'Your dietary needs'));
        var w = el('div', 'evm-diet-tags');
        labels.forEach(function (l) {
            var sev = /\(severe\)$/.test(l);
            var x = el('span', 'evm-diet-tag' + (sev ? ' evm-diet-tag-severe' : ''));
            if (sev) x.appendChild(icon('fa-triangle-exclamation'));
            x.appendChild(document.createTextNode(l));
            w.appendChild(x);
        });
        c.appendChild(w);
        var foot = el('p', 'evm-item-meta evm-diet-foot', (d.IsAnonymous ? 'Feast staff see your needs without your name. ' : 'Feast staff see this when planning. '));
        foot.appendChild(link('evm-inline-link', 'Edit on your profile', edit));
        c.appendChild(foot);
        return c;
    }

    function appendLinked(node, text) {
        Core.linkify(text).forEach(function (seg) {
            if (seg.t === 'link') node.appendChild(link('evm-inline-link', seg.v, seg.v, true));
            else {
                var parts = seg.v.split('\n');
                parts.forEach(function (ln, i) { if (i) node.appendChild(document.createElement('br')); node.appendChild(document.createTextNode(ln)); });
            }
        });
    }

    // ---- People

    function renderPeople() {
        var b = bodyOf('people');
        if (!b) return;
        var p = S.payload, cn = p.Counts || {}, staff = p.Staff || [];
        b.classList.toggle('evm-two-col', isWide());
        if (isWide()) { renderPeoplePanes(b, cn, staff); return; }
        var seg = el('div', 'evm-seg');
        seg.setAttribute('role', 'group'); seg.setAttribute('aria-label', 'People');
        [['all', 'On site (' + (cn.Here || 0) + ')'], ['staff', 'Staff (' + staff.length + ')']].forEach(function (o) {
            var s = btn('evm-seg-opt', o[1], 'people-sub', { sub: o[0] });
            s.setAttribute('aria-pressed', S.sub === o[0] ? 'true' : 'false');
            if (S.sub === o[0]) s.insertBefore(icon('fa-check', 'evm-seg-check'), s.firstChild);
            seg.appendChild(s);
        });
        b.appendChild(seg);
        inkSeg(seg, 'people');
        var c = el('div', 'evm-people-body');
        c.id = 'evm-people-body';
        b.appendChild(c);
        if (S.sub === 'staff') renderStaff(c); else renderHere(b, c);
    }

    // Wide: both lists side by side, so there is no Signed in | Staff switch. The roster pane
    // keeps the sticky search, filters and counts line; #people/staff focuses the staff pane.
    function renderPeoplePanes(b, cn, staff) {
        function pane(cls, id, title) {
            var s = el('section', 'evm-people-pane ' + cls);
            s.setAttribute('aria-labelledby', id);
            var h = el('h3', 'evm-tgroup-title evm-pane-title', title);
            h.id = id; h.tabIndex = -1;
            s.appendChild(h);
            return s;
        }
        var here = b.appendChild(pane('evm-people-here', 'evm-people-here-h', 'On site (' + (cn.Here || 0) + ')'));
        var c = here.appendChild(el('div', 'evm-people-body'));
        c.id = 'evm-people-body';
        var st = b.appendChild(pane('evm-people-staff', 'evm-people-staff-h', 'Staff (' + staff.length + ')'));
        renderHere(here, c);
        renderStaff(st.appendChild(el('div', 'evm-people-body evm-people-staff-body')));
    }

    // Wide + #people/staff: bring the staff pane into view and move focus to its heading.
    function focusStaffPane() {
        var h = $('evm-people-staff-h');
        if (!h) return;
        try { h.focus({ preventScroll: true }); } catch (e) { h.focus(); }
        var y = h.getBoundingClientRect().top + root.pageYOffset - stickyBottom() - 16;
        if (Math.abs(y - root.pageYOffset) > 4) root.scrollTo(0, Math.max(0, y));
    }

    function renderHere(b, c) {
        var p = S.payload, cn = p.Counts || {}, st = state(), me = p.Me;
        var controls = el('div', 'evm-people-controls');
        controls.setAttribute('data-evm-controls', '1');
        // Hidden roster: no search or roster filters, only the public counts.
        if (p.RosterHidden) {
            // Wide: the pane heading already says 'On site (N)', so the line starts at going.
            var hl = (isWide() ? '' : (cn.Here || 0) + ' signed in \u00b7 ') + (cn.Going || 0) + ' going';
            if ((S.offline || S.errored) && S.lastOk) hl += ' \u00b7 last updated ' + hhmm(S.lastOk);
            controls.appendChild(el('div', 'evm-item-meta', hl));
            b.insertBefore(controls, c);
            renderPeopleList();
            return;
        }
        var sw = el('div', 'evm-search');
        sw.appendChild(searchField('evm-people-q', S.peopleQ, 'Search by persona or park', 'Search players by persona or park', 'people-q-clear'));
        var chips = el('div', 'evm-chips');
        chips.setAttribute('role', 'group'); chips.setAttribute('aria-label', 'Filter players');
        [['all', 'All'], ['today', 'Here today'], ['park', 'My park'], ['staff', 'Staff']].forEach(function (o) {
            if (o[0] === 'park' && !(me && me.ParkAbbr)) return;
            var x = btn('evm-chip', o[1], 'people-mode', { mode: o[0] });
            x.setAttribute('aria-pressed', S.peopleMode === o[0] ? 'true' : 'false');
            chips.appendChild(x);
        });
        controls.appendChild(chips);
        var today = Core.hereToday(p.Roster, boardToday());
        var cl = Core.peopleCountsLine(cn.Here || 0, Core.days(p).length > 1 ? today : null, cn.Going || 0, isWide());
        if ((S.offline || S.errored) && S.lastOk) cl += ' · last updated ' + hhmm(S.lastOk);
        controls.appendChild(el('div', 'evm-item-meta', cl));
        b.insertBefore(controls, c);
        b.insertBefore(sw, controls);
        var f = el('p', 'evm-item-meta', 'Only players signed in to this event are listed. Visible to players who RSVP\u2019d, signed in, or are on staff.');
        f.id = 'evm-people-foot';
        b.appendChild(f);
        renderPeopleList();
    }

    function renderPeopleList() {
        var c = $('evm-people-body');
        if (!c) return;
        clear(c);
        var p = S.payload, st = state(), me = p.Me;
        if (S.auth) {
            c.appendChild(emptyState('fa-right-from-bracket', 'You\u2019ve been logged out.', 'Log in again to see who\u2019s here.'));
            return;
        }
        if (st === 'upcoming') {
            c.appendChild(emptyState('fa-clock', 'Sign-in opens at the event.', (p.Counts.Going || 0) + ' going · ' + (p.Counts.Interested || 0) + ' interested.'));
            return;
        }
        if (p.RosterHidden) {
            c.appendChild(emptyState('fa-qrcode', 'RSVP or sign in to see who\u2019s here.', 'The list is shown to players who RSVP\u2019d, signed in, or are on staff. ' + (p.Counts.Here || 0) + ' signed in · ' + (p.Counts.Going || 0) + ' going.',
                st === 'live' ? 'Sign in at gate' : 'RSVP on Today', 'goto', { primary: true, attrs: { tab: 'today' } }));
            return;
        }
        if (isStale()) {
            c.appendChild(emptyState('fa-wifi', 'Roster hidden while offline.', 'Last updated ' + hhmm(S.lastOk) + '. Reconnect to see who\u2019s signed in.', 'Retry', 'retry'));
            return;
        }
        if (p.RosterDropped && !(p.Roster || []).length) {
            c.appendChild(emptyState('fa-wifi', 'Roster not saved for offline use.', 'Reconnect to see who\u2019s signed in.', 'Retry', 'retry'));
            return;
        }
        if (!(p.Roster || []).length) {
            var meIn = me && Core.signedInToday(me, boardToday());
            c.appendChild(emptyState('fa-qrcode', 'No one\u2019s signed in yet.', 'Players appear here once they\u2019re signed in at gate. ' + (p.Counts.Going || 0) + ' going · ' + (p.Counts.Interested || 0) + ' interested.',
                meIn ? '' : 'Sign in at gate', 'goto', { primary: true, attrs: { tab: 'today' } }));
            return;
        }
        var rows = Core.rosterFilter(p.Roster, { q: S.peopleQ, mode: S.peopleMode, today: boardToday(), park: me ? { ParkAbbr: me.ParkAbbr, KingdomAbbr: me.KingdomAbbr } : null });
        if (!rows.length) {
            var searched = !!S.peopleQ.trim();
            c.appendChild(emptyState(searched ? 'fa-magnifying-glass' : 'fa-users', Core.peopleEmptyTitle(S.peopleQ, S.peopleMode, st), '',
                searched ? 'Clear' : 'Show everyone', 'people-clear'));
            return;
        }
        var last = '';
        rows.forEach(function (r) {
            var l = Core.letterOf(r.Persona);
            if (l !== last) {
                var lh = el('div', 'evm-letter', l);
                c.appendChild(lh); last = l;
            }
            c.appendChild(personRow(r, me));
        });
    }

    // 36px initial circle, tone from the persona (stable everywhere this person appears).
    function avatar(persona) {
        var av = el('span', 'evm-avatar', Core.initials(persona));
        av.setAttribute('data-c', String(Core.avatarTone(persona)));
        av.setAttribute('aria-hidden', 'true');
        return av;
    }

    function personRow(r, me) {
        var a = el('a', 'evm-person');
        a.href = profileUrl(r.MundaneId);
        a.appendChild(avatar(r.Persona));
        var t = el('span', 'evm-person-body');
        var n = el('span', 'evm-person-name', r.Persona);
        var badges = el('span', 'evm-person-badges');
        if (r.IsStaff) badges.appendChild(el('span', 'evm-badge evm-badge-staff', 'STAFF'));
        if (me && +me.MundaneId === +r.MundaneId) badges.appendChild(el('span', 'evm-badge evm-badge-you', 'YOU'));
        if (r.Online) badges.appendChild(el('span', 'evm-badge evm-badge-online', 'ONLINE'));
        var line = el('span', 'evm-person-line');
        line.appendChild(n);
        if (badges.firstChild) line.appendChild(badges);
        t.appendChild(line);
        t.appendChild(el('span', 'evm-person-meta', [r.ParkName, r.KingdomAbbr, r.ClassName].filter(Boolean).join(' · ')));
        a.appendChild(t);
        return a;
    }

    // Staff: one grouped list; each row is the persona, the role, lead categories, one tap to the profile.
    function renderStaff(c) {
        var staff = S.payload.Staff || [];
        if (!staff.length) {
            c.appendChild(emptyState('fa-user-shield', 'No staff listed.', 'The organisers haven\u2019t added staff for this event.'));
            return;
        }
        var list = el('div', 'evm-tgroup-list evm-ilist evm-staff-list');
        staff.forEach(function (s) {
            var cats = null;
            if ((s.LeadCategories || []).length) {
                cats = el('span', 'evm-irow-chips');
                s.LeadCategories.forEach(function (cat) {
                    var bd = el('span', 'evm-badge');
                    catStyle(bd, cat);
                    bd.appendChild(icon(catIcon(cat)));
                    bd.appendChild(document.createTextNode(' ' + cat));
                    cats.appendChild(bd);
                });
            }
            list.appendChild(irow('', s.Persona, { href: profileUrl(s.MundaneId), sub: s.RoleName || 'Staff', lead: avatar(s.Persona), extra: cats }));
        });
        c.appendChild(list);
        c.appendChild(helpLine() || el('p', 'evm-item-meta', 'Need help? Look for staff at gate or ask any staffer listed here.'));
    }

    // ---- Info

    function venueLine() { return Core.venueLine(S.payload.Venue); }

    function renderInfo() {
        var b = bodyOf('info');
        if (!b) return;
        var p = S.payload, e = p.Event, v = p.Venue || {};
        // Wide: About / When / Where left; Admission / Links / Hosted by / help / actions right.
        var wide = isWide(), colA = b, colB = b;
        b.classList.toggle('evm-two-col', wide);
        if (wide) {
            colA = b.appendChild(el('div', 'evm-info-col evm-info-col-a'));
            colB = b.appendChild(el('div', 'evm-info-col evm-info-col-b'));
        }
        if (e.DescriptionHtml) {
            var ab = el('div', 'evm-info-about');
            ab.appendChild(el('h3', 'evm-card-title', 'About'));
            var body = el('div', 'evm-info-about-body');
            body.innerHTML = e.DescriptionHtml; // server-sanitised (ork_markdown_safe)
            body.style.overflow = 'hidden';
            if (!S.aboutOpen) body.style.maxHeight = '12em';
            ab.appendChild(body);
            var more = btn('evm-card-more', S.aboutOpen ? 'Show less ' : 'Read more ', 'about-toggle');
            more.appendChild(icon(S.aboutOpen ? 'fa-chevron-up' : 'fa-chevron-down', 'evm-more-icon'));
            more.setAttribute('aria-expanded', S.aboutOpen ? 'true' : 'false');
            more.hidden = true;
            ab.appendChild(more);
            colA.appendChild(ab);
            root.requestAnimationFrame(function () {
                if (S.aboutOpen || body.scrollHeight > body.clientHeight + 2) more.hidden = false;
                else body.style.maxHeight = '';
            });
        }
        var days = Core.days(p).length;
        var w = el('div', 'evm-info-when');
        w.appendChild(el('h3', 'evm-card-title', 'When'));
        var s = EB.parseNaive(e.Start), en = EB.parseNaive(e.End);
        var when = s ? dateShort(s.day) + ' ' + EB.fmtTime(s.min) : '';
        if (en) when += ' – ' + dateShort(en.day) + ' ' + EB.fmtTime(en.min);
        w.appendChild(el('p', '', when + (days > 1 ? ' · ' + days + ' days' : '')));
        var cb = btn('evm-btn', ' Add event to calendar', 'ics-event');
        cb.insertBefore(icon('fa-calendar-plus'), cb.firstChild);
        w.appendChild(cb);
        colA.appendChild(w);

        var wh = el('div', 'evm-info-where');
        wh.appendChild(el('h3', 'evm-card-title', 'Where'));
        var line = venueLine();
        if (!v.AtParkName && !line) wh.appendChild(el('p', '', 'Location not posted.'));
        else {
            // Venue name, then the address once (Address already carries the city).
            if (v.AtParkName) wh.appendChild(el('p', 'evm-venue-name', v.AtParkName));
            if (line) wh.appendChild(el('p', 'evm-venue-addr', line));
            var map = v.MapLink || (line ? 'https://maps.google.com/maps?q=' + encodeURIComponent(line) : '');
            var acts = actGrid(2, 'row');
            if (map) acts.appendChild(actBtn('fa-map-location-dot', 'Open in Maps', '', null, map, true));
            if (v.MapUrl) acts.appendChild(actBtn('fa-map', v.MapUrlName || 'Site map', '', null, v.MapUrl, true));
            if (acts.children.length === 1) acts.classList.add('evm-act-grid-solo');
            if (acts.firstChild) wh.appendChild(acts);
        }
        colA.appendChild(wh);

        var fees = p.Fees || [];
        if (fees.length || +e.Price > 0) {
            var fc = el('div', 'evm-info-fees');
            fc.appendChild(el('h3', 'evm-card-title', 'Admission'));
            var rows = fees.length ? fees.map(function (f) { return [f.AdmissionType, Core.money(f.Cost)]; }) : [['Admission', Core.money(e.Price)]];
            rows.forEach(function (r) {
                var row = el('div', 'evm-status-row');
                row.appendChild(el('span', '', r[0]));
                row.appendChild(el('strong', '', r[1]));
                fc.appendChild(row);
            });
            colB.appendChild(fc);
        }

        // Links: the native inset list (icon, label, trailing external glyph).
        var links = (p.Links || []).slice();
        if (e.Url) links.unshift({ Title: e.UrlName || 'Event website', Url: e.Url, Icon: 'fa-globe' });
        if (links.length) {
            var lg = group('Links', 'evm-info-links-group');
            links.forEach(function (l) { lg.list.appendChild(irow(l.Icon || 'fa-link', l.Title, { href: l.Url, external: true })); });
            colB.appendChild(lg);
        }

        // Hosts as a grouped list, one tap to each profile.
        var hosts = [];
        if (e.Kingdom && e.Kingdom.Name && e.Kingdom.Id) hosts.push(['fa-crown', e.Kingdom.Name, 'Kingdom', S.uir + 'Kingdom/profile/' + e.Kingdom.Id]);
        if (e.Park && e.Park.Name && e.Park.Id) hosts.push(['fa-tree', e.Park.Name, 'Park', S.uir + 'Park/profile/' + e.Park.Id]);
        if (hosts.length) {
            var hg = group('Hosted by', 'evm-info-host-group');
            hosts.forEach(function (h) { hg.list.appendChild(irow(h[0], h[1], { href: h[3], sub: h[2] })); });
            colB.appendChild(hg);
        }
        var help = helpLine();
        if (help) {
            var hc = el('div', 'evm-card evm-help-card');
            hc.appendChild(icon('fa-circle-question', 'evm-help-icon'));
            hc.appendChild(help);
            colB.appendChild(hc);
        }

        var ac = actGrid(2, 'row');
        ac.classList.add('evm-info-actions');
        ac.appendChild(actBtn('fa-share-nodes', 'Share event', 'share'));
        ac.appendChild(actBtn('fa-arrow-up-right-from-square', 'Event page', '', null, S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId));
        colB.appendChild(ac);
    }

    // ---- render + route

    // ---- Map (the organisers' picture of the site; the tab only exists when there is one)

    var MapCore = root.EvSiteMapCore;
    function siteMap() { return (S.payload && S.payload.SiteMap) || null; }

    function syncMapTab() {
        var tab = document.querySelector('.evm-tab[href="#map"]');
        if (!tab || tab.hidden === !siteMap()) return;
        tab.hidden = !siteMap();
        placeTabInk(false); // the other tabs just changed width
    }

    function countLabel(n) { return n ? n + ' schedule item' + (n === 1 ? '' : 's') : 'Nothing scheduled here'; }

    function mapMarker(m) {
        var li = el('li', 'esm-poi');
        li.style.left = m.X + '%';
        li.style.top = m.Y + '%';
        li.style.zIndex = String(Math.round(m.Y * 10));
        li.setAttribute('data-place', m.Place);
        var b = btn('evm-map-marker', '', 'map-select', { place: m.Place, id: m.Id });
        b.setAttribute('data-anchor', m.Anchor);
        b.setAttribute('aria-label', m.Label);
        var pin = el('span', 'esm-pin esm-pin--' + m.Style);
        pin.style.setProperty('--esm-fill', m.Color);
        pin.appendChild(icon(m.Fa));
        b.appendChild(pin);
        var label = el('span', 'esm-label', m.Label);
        label.setAttribute('aria-hidden', 'true');
        b.appendChild(label);
        li.appendChild(b);
        return li;
    }

    // Zoom 1 shows the whole picture: as wide as the box, or narrower when its height would not
    // fit (62vh in event-mode.css, less the box's 1px borders).
    function stageWidth(sm, z) { return 'calc(min(100%, (62vh - 2px) * ' + (sm.Width / sm.Height).toFixed(4) + ') * ' + z + ')'; }

    // The picture is one <img> kept across renders, so a map that has loaded stays on screen
    // with no connection. S.mapImg: { node, key: the full picture's URL, failed }.
    function mapImage(sm) {
        if (S.mapImg && S.mapImg.key === sm.Url) return S.mapImg.node;
        var img = el('img', 'evm-map-img'), rec = { node: img, key: sm.Url, failed: false };
        img.alt = 'Site map';
        img.width = sm.Width;
        img.height = sm.Height;
        img.addEventListener('load', function () {
            rec.failed = false;
            if (S.mapImg === rec) { mapError(false); layoutMap(true); }
        });
        img.addEventListener('error', function () {
            if (img.getAttribute('src') !== sm.Url) { img.src = sm.Url; return; } // no small copy: try the full one
            rec.failed = true;
            if (S.mapImg === rec) mapError(true);
        });
        S.mapImg = rec;
        img.src = Core.mapPicture(sm, S.mapZoom);
        return img;
    }

    // Zoomed in: fetch the full picture, and swap it in only once it has loaded.
    function sharpenMap(sm) {
        var rec = S.mapImg, want = Core.mapPicture(sm, S.mapZoom);
        if (!rec || rec.failed || want !== sm.Url || rec.node.getAttribute('src') === want) return;
        var full = new root.Image();
        full.onload = function () { rec.node.src = want; };
        full.src = want;
    }

    function mapError(on) {
        var box = $('evm-map-error');
        if (!box) return;
        // A Retry that worked removes its own button: keep the keyboard on this tab.
        if (!on && box.contains(document.activeElement)) $('evm-h-map').focus({ preventScroll: true });
        clear(box);
        if (!on) return;
        box.appendChild(el('span', '', 'The map picture could not load. Check your connection.'));
        box.appendChild(btn('evm-card-more', 'Retry', 'map-retry'));
    }

    function retryMap() {
        var rec = S.mapImg, sm = siteMap();
        if (!rec || !sm) return;
        rec.failed = false;
        rec.node.src = Core.mapPicture(sm, S.mapZoom);
    }

    // Built only while its tab is showing (route() renders it on entry): a hidden map has no
    // scroll position to keep, and the picture is not fetched until someone looks at it.
    function renderMap() {
        if (S.tab !== 'map') return;
        var b = bodyOf('map');
        var sm = siteMap();
        if (!b || !sm) return;
        var places = Core.mapPlaces(S.payload);

        var bar = el('div', 'evm-map-bar');
        [['-1', 'fa-minus', 'Zoom out'], ['1', 'fa-plus', 'Zoom in'], ['0', 'fa-expand', 'Fit the whole map']].forEach(function (z) {
            var zb = btn('evm-map-zoom', '', 'map-zoom', { dir: z[0] });
            zb.setAttribute('aria-label', z[2]);
            zb.appendChild(icon(z[1]));
            bar.appendChild(zb);
        });
        b.appendChild(bar);
        var err = el('div', 'evm-map-error');
        err.id = 'evm-map-error';
        err.setAttribute('role', 'status');
        b.appendChild(err);

        var view = el('div', 'evm-map-view');
        view.id = 'evm-map-view';
        var stage = el('div', 'evm-map-stage');
        stage.style.width = stageWidth(sm, S.mapZoom);
        stage.style.aspectRatio = sm.Width + ' / ' + sm.Height; // markers keep their places without the picture
        stage.appendChild(mapImage(sm));
        var list = el('ul', 'evm-map-markers');
        sm.Markers.forEach(function (m) { list.appendChild(mapMarker(m)); });
        stage.appendChild(list);
        view.appendChild(stage);
        b.appendChild(view);

        var here = el('div', 'evm-map-here');
        here.id = 'evm-map-here';
        b.appendChild(here);

        if (places.length) {
            var pg = group('Places', 'evm-map-places');
            places.forEach(function (p) {
                pg.list.appendChild(irow(p.markers[0].Fa, p.name, { act: 'map-select', data: { place: p.name, src: 'list' }, sub: countLabel(p.items.length) }));
            });
            b.appendChild(pg);
        }
        paintMapSelection();
        if (S.mapImg.failed) retryMap();
        else sharpenMap(sm);
        view.addEventListener('scroll', function () {
            if (view.offsetWidth) S.mapAt = { x: view.scrollLeft, y: view.scrollTop };
        }, { passive: true });
        root.requestAnimationFrame(function () {
            if (S.mapAt) { view.scrollLeft = S.mapAt.x; view.scrollTop = S.mapAt.y; }
            layoutMap(true);
        });
    }

    // Ring the selected place's markers and list what is on there.
    function paintMapSelection() {
        var here = $('evm-map-here');
        if (!here) return;
        clear(here);
        var place = Core.mapPlaces(S.payload).filter(function (p) { return p.name === S.mapSel; })[0];
        Array.prototype.forEach.call(document.querySelectorAll('.evm-map-markers .esm-poi'), function (li) {
            li.classList.toggle('esm-ring', !!place && li.getAttribute('data-place') === place.name);
        });
        Array.prototype.forEach.call(document.querySelectorAll('#evm-sec-map [data-act="map-select"]'), function (b) {
            b.setAttribute('aria-pressed', place && b.getAttribute('data-place') === place.name ? 'true' : 'false');
        });
        if (!place) return;
        var g = group(place.name, 'evm-map-here-group');
        if (!place.items.length) g.list.appendChild(el('p', 'evm-empty-text', countLabel(0)));
        function itemLine(it, isNow, done) {
            var s = EB.parseNaive(it.StartTime);
            var r = irow(catIcon(it.Category), it.Title, {
                act: 'open', data: { id: it.EventScheduleId }, sub: (s ? Core.dayTime(s.day, EB.fmtTime(s.min)) : '') + (done ? ' \u00b7 done' : '')
            });
            if (isNow) {
                var lb = r.querySelector('.evm-irow-label');
                lb.appendChild(document.createTextNode(' '));
                lb.appendChild(el('span', 'evm-badge evm-badge-now', 'NOW'));
            }
            if (done) r.classList.add('evm-is-past');
            g.list.appendChild(r);
        }
        // Finished items fold away under the ones that still matter.
        var split = Core.splitItems(place.items, nowN(), state() === 'live'), n = split.earlier.length;
        split.current.forEach(function (x) { itemLine(x.item, x.now, false); });
        if (n) {
            var more = irow('fa-clock-rotate-left', (S.mapEarlier ? 'Hide ' : 'Show ') + n + ' earlier item' + (n === 1 ? '' : 's'), { act: 'map-earlier', tone: 'neutral' });
            more.setAttribute('aria-expanded', S.mapEarlier ? 'true' : 'false');
            g.list.appendChild(more);
            if (S.mapEarlier) split.earlier.forEach(function (it) { itemLine(it, false, true); });
        }
        here.appendChild(g);
    }

    // Repaint the selected place's list without losing the keyboard's place in it.
    function repaintMapSelection() {
        var fk = focusKey();
        paintMapSelection();
        restoreFocus(fk);
    }

    // Keep each label inside the picture and clear of the others (Core.placeLabels hides the ones
    // with no room; zooming in or choosing the place shows them), and (once) bring a newly chosen
    // place into view.
    // Measures the laid-out page, so it does nothing while the Map tab is hidden.
    function layoutMap(mayReveal) {
        var view = $('evm-map-view');
        if (!view || !view.offsetWidth || !MapCore) return;
        var list = view.querySelector('.evm-map-markers');
        var W = list.clientWidth, H = list.clientHeight;
        if (!W || !H) return;
        var marks = Array.prototype.map.call(list.children, function (li) {
            var b = li.firstChild, pin = b.firstChild, label = b.lastChild;
            var m = {
                W: W, H: H, ax: li.offsetLeft, ay: li.offsetTop, iw: pin.offsetWidth, ih: pin.offsetHeight,
                lw: label.offsetWidth, lh: label.offsetHeight, anchor: b.getAttribute('data-anchor')
            };
            m.at = MapCore.placeLabel(m);
            m.selected = li.classList.contains('esm-ring');
            m.label = label;
            return m;
        });
        Core.placeLabels(marks, W, H).forEach(function (at, i) {
            var m = marks[i];
            m.label.style.transform = 'translate(' + (at.left - m.ax) + 'px,' + (at.top - m.ay) + 'px)';
            m.label.classList.toggle('evm-label-off', at.hidden);
        });
        var sel = mayReveal && S.mapReveal && list.querySelector('.esm-ring');
        if (sel) {
            S.mapReveal = false;
            view.scrollLeft = sel.offsetLeft - view.clientWidth / 2;
            view.scrollTop = sel.offsetTop - view.clientHeight / 2;
        }
    }

    function zoomMap(dir) {
        var view = $('evm-map-view');
        if (!view || !MapCore) return;
        var next = dir === 0 ? 1 : MapCore.nextZoom(S.mapZoom, dir), stage = view.firstChild;
        var was = { x: view.scrollLeft, y: view.scrollTop, w: stage.offsetWidth, h: stage.offsetHeight, l: stage.offsetLeft, t: stage.offsetTop };
        if (!was.w || !was.h) return;
        S.mapZoom = next;
        stage.style.width = stageWidth(siteMap(), next);
        layoutMap(false);
        view.scrollLeft = Core.zoomScroll(was.x, view.clientWidth, was.w, was.l, stage.offsetWidth, stage.offsetLeft);
        view.scrollTop = Core.zoomScroll(was.y, view.clientHeight, was.h, was.t, stage.offsetHeight, stage.offsetTop);
        sharpenMap(siteMap());
    }

    // From a schedule item or the Places list: select the place and show it on the map.
    function showPlace(name) {
        // From an item sheet on this very tab: the sheet covers the map, so it goes first.
        if (S.tab === 'map' && S.sheet) { closeSheet(function () { showPlace(name); }); return; }
        if (name !== S.mapSel) S.mapEarlier = false;
        S.mapSel = name;
        S.mapReveal = true;
        var place = Core.mapPlaces(S.payload).filter(function (p) { return p.name === name; })[0];
        if (place) announce(name + ', ' + countLabel(place.items.length));
        if (S.tab !== 'map') { S.scroll.map = 0; root.location.hash = '#map'; return; }
        repaintMapSelection();
        layoutMap(true);
        var view = $('evm-map-view');
        if (view) view.scrollIntoView({ block: 'nearest' });
    }

    var RENDERERS = { map: renderMap, today: renderToday, agenda: renderAgenda, feast: renderFeast, people: renderPeople, info: renderInfo };

    // A selector that finds the same control after a rebuild (id, else data-act + data-*).
    function focusKey() {
        var a = document.activeElement;
        if (!a || a === document.body) return null;
        if (a.id) return { sel: '#' + a.id, caret: a.selectionStart, node: a };
        var sel = a.getAttribute && focusSelector(function (k) { return a.getAttribute(k); });
        if (!sel) return null;
        // The wide Agenda's detail pane repeats data-act/data-id of a list row (the pin): scope to it.
        var sec = a.closest && (a.closest('#evm-ag-detail') || a.closest('.evm-section'));
        return { sel: (sec && sec.id ? '#' + sec.id + ' ' : '') + sel, node: a };
    }

    function restoreFocus(k) {
        if (!k || document.contains(k.node)) return;
        var again;
        try { again = document.querySelector(k.sel); } catch (e) { again = null; }
        if (!again) return;
        try { again.focus({ preventScroll: true }); } catch (e) { again.focus(); }
        if (k.caret !== undefined && k.caret !== null) { try { again.setSelectionRange(k.caret, k.caret); } catch (e) { /* not text */ } }
    }

    function render(which) {
        if (!S.payload) return;
        var list = !which || which === 'all' ? TABS : Array.isArray(which) ? which : [which];
        syncMapTab();
        // The map was removed while it was open: replace its history entry, so Back is not a dead press.
        if (S.tab === 'map' && !siteMap()) {
            try { root.history.replaceState(null, '', '#today'); } catch (e) { /* route() falls back to Today */ }
            route();
        }
        var y = root.pageYOffset;
        var fk = focusKey();
        renderAppBar();
        list.forEach(function (t) { RENDERERS[t](); });
        restoreFocus(fk);
        if (list.length) root.scrollTo(0, y);
        updateStuck();
        refreshStatusLine();
        if (S.sheet && S.sheet.kind === 'item') refreshSheet();
    }


    // ---- sliding indicators (tab bar rule, segmented-control pill) -------------------------
    // Both controls are rebuilt on render, so the indicator is a persistent element that is
    // positioned from the selected option's box, starting at the previous option's box so it
    // slides in ~160ms. No motion under prefers-reduced-motion; no JS = the static styles.
    function reducedMotion() { return !!(root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches); }

    function placeTabInk(animate) {
        var bar = document.querySelector('.evm-tabbar');
        if (!bar) return;
        var ink = bar.querySelector('.evm-tab-ink'), cur = bar.querySelector('.evm-tab[aria-current="page"]');
        if (!ink || !cur || !cur.offsetWidth) return;
        bar.classList.toggle('evm-ink-anim', !!animate && !reducedMotion());
        if (isWide()) {
            // Rail: the pill slides vertically behind the active icon.
            var ic = cur.querySelector('.evm-tab-icon');
            var bx = Core.tabInkBox(true, { left: cur.offsetLeft, top: cur.offsetTop, width: cur.offsetWidth },
                ic ? { left: ic.offsetLeft, top: ic.offsetTop, width: ic.offsetWidth, height: ic.offsetHeight } : null);
            ink.style.width = bx.w + 'px';
            ink.style.height = bx.h === null ? '' : bx.h + 'px';
            ink.style.transform = 'translate(' + bx.x + 'px,' + bx.y + 'px)';
        } else {
            ink.style.height = '';
            ink.style.width = cur.offsetWidth + 'px';
            ink.style.transform = 'translateX(' + cur.offsetLeft + 'px)';
        }
        bar.classList.add('evm-ink-on');
    }

    function inkSeg(seg, key) {
        var opts = Array.prototype.slice.call(seg.querySelectorAll('.evm-seg-opt'));
        var idx = -1;
        opts.forEach(function (o, i) { if (idx < 0 && (o.getAttribute('aria-pressed') === 'true' || o.getAttribute('aria-selected') === 'true')) idx = i; });
        var prev = S.ink[key]; // last PLACED position (a build that is replaced before it paints never counts)
        if (idx < 0) { S.ink[key] = null; return; }
        root.requestAnimationFrame(function () {
            if (!seg.isConnected) return;
            var to = opts[idx];
            if (!to.offsetWidth) return; // hidden tab: leave the static styles
            var ink = el('span', 'evm-seg-ink');
            ink.setAttribute('aria-hidden', 'true');
            seg.appendChild(ink);
            var put = function (o) {
                ink.style.width = o.offsetWidth + 'px';
                ink.style.height = o.offsetHeight + 'px';
                ink.style.transform = 'translate(' + o.offsetLeft + 'px,' + o.offsetTop + 'px)';
            };
            var from = (prev && prev.n === opts.length && prev.i >= 0 && prev.i !== idx && !reducedMotion()) ? opts[prev.i] : null;
            if (from && from.offsetWidth) {
                put(from);
                void ink.offsetWidth; // commit the start position before enabling the transition
                ink.classList.add('evm-ink-anim');
            }
            put(to);
            seg.classList.add('evm-seg-inked');
            S.ink[key] = { i: idx, n: opts.length };
        });
    }

    function route(opts) {
        opts = opts || {};
        // Back from the menu (its pushed entry popped): close it, then run any queued action.
        if (S.sheet && S.sheet.kind === 'menu' && !(root.history.state && root.history.state.evmMenu)) {
            var after = S.afterPop;
            S.afterPop = null;
            closeSheetDom();
            if (after) after();
        }
        var h = parseHash(root.location.hash);
        var raw = root.location.hash.replace(/^#/, '').toLowerCase();
        if (raw === '' || raw === 'me' || TABS.indexOf(raw.split('/')[0]) < 0) {
            try { root.history.replaceState(null, '', '#' + h.tab + (h.sub ? '/' + h.sub : '')); } catch (e) { /* ignore */ }
        }
        if (h.tab === 'map' && !siteMap()) {
            h = { tab: 'today' };
            try { root.history.replaceState(null, '', '#today'); } catch (e) { /* ignore */ }
        }
        var changed = S.tab !== h.tab || S.lastTab === null;
        var oldTab = S.tab;
        if (S.lastTab) S.scroll[S.lastTab] = root.pageYOffset;
        S.tab = h.tab;
        S.sub = h.tab === 'people' ? (h.sub || 'all') : S.sub;
        if (h.tab === 'people') S.sub = h.sub || 'all';
        TABS.forEach(function (t) {
            var sec = section(t);
            if (sec) sec.hidden = t !== h.tab;
        });
        Array.prototype.forEach.call(document.querySelectorAll('.evm-tab'), function (a) {
            if (a.getAttribute('href') === '#' + h.tab) a.setAttribute('aria-current', 'page');
            else a.removeAttribute('aria-current');
        });
        placeTabInk(S.lastTab !== null && changed);
        // Wide Agenda deep link (#agenda/item-N): select it (no sheet), on its own day, before the
        // render so the pane paints it first. Re-routing to the current selection (e.g. Back from
        // the menu) does not scroll again.
        var agDeep = null;
        if (h.item && h.tab === 'agenda' && isWide()) {
            var ai = findItem(h.item);
            if (ai) {
                agDeep = { id: +h.item, reveal: changed || S.agSel !== +h.item };
                setAgSel(h.item);
                agDeep.dayChanged = agShowDay(ai);
            }
        }
        if (changed || h.tab === 'people') RENDERERS[h.tab]();
        else if (agDeep && agDeep.dayChanged) renderAgenda();
        if (changed) {
            var heading = $('evm-h-' + h.tab);
            if (S.lastTab !== null && heading) { try { heading.focus({ preventScroll: true }); } catch (e) { heading.focus(); } }
            var fresh = !S.scroll[h.tab];
            root.scrollTo(0, S.scroll[h.tab] || 0);
            if (S.lastTab !== null) { tabEnter(h.tab, TABS.indexOf(h.tab) - TABS.indexOf(oldTab)); flashPending(); }
            // Wide Agenda, first entry (no scroll position to restore): the default selection is
            // often below the fold (now is mid-day). When its row is off-screen, centre it in the
            // band under the sticky header (as a deep link does), clear of the Now pill.
            if (h.tab === 'agenda' && S.agSplit && fresh && !agDeep && S.agSel !== null && agRowOffscreen(S.agSel)) revealAgRow(S.agSel, 'center');
        }
        if (h.tab === 'people' && S.sub === 'staff' && isWide() && S.lastTab !== null) focusStaffPane();
        S.lastTab = h.tab;
        var jump = $('evm-jump-now');
        if (jump && h.tab !== 'agenda') { if (jump._evmAnim) jump._evmAnim.cancel(); jump.hidden = true; }
        else if (h.tab === 'agenda') watchNowRule();
        if (agDeep) {
            if (S.sheet && S.sheet.kind === 'item') closeSheetDom();
            selectAgItem(agDeep.id, { hash: false, reveal: agDeep.reveal ? 'center' : false });
            if (!/\/item-\d+$/.test(root.location.hash)) { try { root.history.replaceState(null, '', '#agenda/item-' + agDeep.id); } catch (e) { /* ignore */ } }
        } else if (h.item) {
            var it = findItem(h.item);
            if (it) { S.sheetPushed = S.sheetPushed || !!opts.pushed; showItemSheet(it); }
            else { try { root.history.replaceState(null, '', '#' + h.tab); } catch (e) { /* ignore */ } closeSheetDom(); }
        } else if (S.sheet && S.sheet.kind === 'item') closeSheetDom();
        // A pushed item sheet has just popped: run what closeSheet(then) was asked to do.
        if (S.afterPop && !S.sheet) {
            var then = S.afterPop;
            S.afterPop = null;
            then();
        }
    }

    // ---- sheet

    function sheetRoot() { return $('evm-sheet'); }

    // While a sheet is open the page behind is inert and does not scroll.
    function setBackground(open) {
        ['#evm-main', '.evm-appbar', '.evm-tabbar', '#evm-status'].forEach(function (q) {
            var n = document.querySelector(q);
            if (!n) return;
            if (open) { n.setAttribute('inert', ''); n.inert = true; } else { n.removeAttribute('inert'); n.inert = false; }
        });
        document.body.classList.toggle('evm-sheet-open', !!open);
        var mb = document.querySelector('.evm-appbar-menu');
        if (mb) mb.setAttribute('aria-expanded', open && S.sheet && S.sheet.kind === 'menu' ? 'true' : 'false');
    }

    function closeSheetDom() {
        var s = sheetRoot();
        if (!s || !S.sheet) return;
        var opener = S.sheet.opener;
        S.sheet = null;
        S.sheetPushed = false;
        S.menuPushed = false;
        clear(s);
        s.hidden = true;
        setBackground(false);
        if (opener && document.contains(opener)) { try { opener.focus(); } catch (e) { /* ignore */ } }
        else if (S.openerId) {
            var again = document.querySelector('.evm-item[data-id="' + S.openerId + '"] .evm-item-open');
            if (again) again.focus();
        }
    }

    // Close the sheet; `then` runs once it is gone (after its pushed history entry pops).
    function closeSheet(then) {
        if (!S.sheet) { if (then) then(); return; }
        if (S.sheet.kind === 'menu' && S.menuPushed) {
            S.afterPop = then || null;
            root.history.back();
            return;
        }
        if (S.sheet.kind === 'item' && /\/item-\d+/.test(root.location.hash)) {
            if (S.sheetPushed) { S.afterPop = then || null; root.history.back(); return; }
            try { root.history.replaceState(null, '', '#' + S.tab); } catch (e) { /* ignore */ }
        }
        closeSheetDom();
        if (then) then();
    }

    function openShell(kind, id, labelId, build) {
        var s = sheetRoot();
        if (!s) return null;
        var opener = S.sheet ? S.sheet.opener : document.activeElement;
        clear(s);
        s.hidden = false;
        var bd = el('div', 'evm-sheet-backdrop');
        bd.setAttribute('data-act', 'sheet-close');
        var panel = el('div', 'evm-sheet-panel');
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-modal', 'true');
        panel.setAttribute('aria-labelledby', labelId);
        panel.classList.add('evm-sheet-' + kind);
        // Grabber: a 44px drag strip (pointer drag to dismiss); decorative to assistive tech,
        // which keeps the Close button and Escape.
        var grab = el('div', 'evm-sheet-grab');
        grab.setAttribute('aria-hidden', 'true');
        grab.appendChild(el('span', 'evm-sheet-grabber'));
        panel.appendChild(grab);
        var close = btn('evm-sheet-close', '', 'sheet-close');
        close.setAttribute('aria-label', 'Close');
        close.appendChild(icon('fa-xmark'));
        panel.appendChild(close);
        build(panel);
        s.appendChild(bd);
        s.appendChild(panel);
        S.sheet = { kind: kind, id: id, opener: opener, panel: panel };
        sheetDrag(panel, bd, grab);
        setBackground(true);
        var t = $(labelId);
        if (t) { t.tabIndex = -1; t.focus(); }
        return panel;
    }


    // One drag-to-dismiss for every sheet (item, menu, switch, share). Pointer Events cover
    // touch and mouse; the panel follows the finger, the backdrop fades with it; release
    // past 25% of the height or on a fast downward flick dismisses, otherwise it springs back.
    // Reduced motion: no animation, the drag itself still works.
    function sheetDrag(panel, bd, grab) {
        var d = null;
        function move(e) {
            if (!d || e.pointerId !== d.id) return;
            var dy = e.clientY - d.y0;
            dy = dy < 0 ? -Math.min(24, Math.sqrt(-dy) * 2) : dy; // a little resistance upward
            var dt = e.timeStamp - d.lt;
            if (dt > 0) d.v = (e.clientY - d.ly) / dt;
            d.ly = e.clientY; d.lt = e.timeStamp; d.dy = dy;
            panel.style.transform = 'translateY(' + dy + 'px)';
            bd.style.opacity = String(Math.max(0, 1 - Math.max(0, dy) / d.h));
        }
        function end(e) {
            if (!d || e.pointerId !== d.id) return;
            var out = dragOutcome(d.dy, d.h, e.type === 'pointercancel' ? 0 : d.v);
            d = null;
            panel.classList.remove('evm-is-dragging');
            if (out === 'dismiss') {
                if (reducedMotion()) { closeSheet(); return; }
                panel.classList.add('evm-is-leaving');
                panel.style.transform = 'translateY(100%)';
                bd.style.opacity = '0';
                var done = false;
                var fin = function () { if (done) return; done = true; if (S.sheet && S.sheet.panel === panel) closeSheet(); };
                panel.addEventListener('transitionend', fin, { once: true });
                setTimeout(fin, 260);
            } else {
                panel.style.transform = '';
                bd.style.opacity = '';
            }
        }
        grab.addEventListener('pointerdown', function (e) {
            if (e.button > 0 || isWide()) return; // wide: a centred dialog, no drag-to-dismiss
            d = { id: e.pointerId, y0: e.clientY, ly: e.clientY, lt: e.timeStamp, v: 0, dy: 0, h: panel.getBoundingClientRect().height };
            try { grab.setPointerCapture(e.pointerId); } catch (x) { /* ignore */ }
            panel.classList.add('evm-is-dragging');
            e.preventDefault();
        });
        grab.addEventListener('pointermove', move);
        grab.addEventListener('pointerup', end);
        grab.addEventListener('pointercancel', end);
    }

    function showItemSheet(it) {
        if (S.sheet && S.sheet.kind === 'item' && S.sheet.id === +it.EventScheduleId) return;
        buildItemSheet(it);
    }

    function refreshSheet() {
        var it = findItem(S.sheet.id);
        if (!it) { closeSheet(); toast('That item was removed.'); return; }
        var op = S.sheet.opener, y = S.sheet.panel.scrollTop;
        buildItemSheet(it, op);
        if (S.sheet) S.sheet.panel.scrollTop = y;
    }

    function buildItemSheet(it, keepOpener) {
        var p = openShell('item', +it.EventScheduleId, 'evm-sheet-title', function (panel) { itemContent(panel, it, 'evm-sheet-title'); });
        if (p && keepOpener) S.sheet.opener = keepOpener;
    }

    // An item's content (category badges, title, when, where, leads, description, meal block,
    // the Pin / Add to calendar / Share grid), appended straight into `panel`: the item sheet's
    // panel, or the wide Agenda's detail pane body. The title (h2) gets `titleId`. `pane`: each
    // icon line's text goes in one span, so a long lead list wraps as prose beside its icon.
    function itemContent(panel, it, titleId, pane) {
        var row = rowOf(it);
        function line(ic) {
            var p = el('p', 'evm-sheet-line');
            p.appendChild(icon(ic));
            panel.appendChild(p);
            return pane ? p.appendChild(el('span', 'evm-sheet-line-text')) : p;
        }
        var cats = el('div', 'evm-sheet-cats');
        [it.Category, it.SecondaryCategory].filter(Boolean).forEach(function (c) {
            var bd = el('span', 'evm-badge');
            catStyle(bd, c);
            bd.appendChild(icon(catIcon(c)));
            bd.appendChild(document.createTextNode(' ' + c));
            cats.appendChild(bd); cats.appendChild(document.createTextNode(' '));
        });
        panel.appendChild(cats);
        var h = el('h2', 'evm-section-title', it.Title);
        h.id = titleId;
        panel.appendChild(h);
        if (row) {
            line('fa-clock').appendChild(document.createTextNode(' ' + dateShort(row.start.day) + ' · ' + row.span));
        }
        if (it.Location) {
            var at = line('fa-location-dot');
            at.appendChild(document.createTextNode(' ' + it.Location));
            if (it.Place && siteMap()) {
                at.appendChild(document.createTextNode(' '));
                at.appendChild(btn('evm-inline-link evm-map-link', 'Show on map', 'map-place', { place: it.Place, id: it.EventScheduleId }));
            }
        }
        if ((it.Leads || []).length) {
            var ld = line('fa-user');
            ld.appendChild(document.createTextNode(' Led by '));
            it.Leads.forEach(function (l, i) {
                if (i) ld.appendChild(document.createTextNode(', '));
                ld.appendChild(link('evm-inline-link', l.Persona, profileUrl(l.MundaneId)));
            });
        }
        if (it.Description) { var d = el('div', 'evm-meal-row'); appendLinked(d, it.Description); panel.appendChild(d); }
        if (Core.meals([it]).length) {
            var mb = el('div', 'evm-meal-menu');
            [['Menu', it.Menu], ['Cost', costText(it)], ['Dietary', it.Dietary]].forEach(function (r) {
                if (!r[1]) return;
                var rr = el('div', 'evm-meal-row');
                rr.appendChild(el('strong', '', r[0] + ' '));
                r[1].split('\n').forEach(function (ln, i) { if (i) rr.appendChild(document.createElement('br')); rr.appendChild(document.createTextNode(ln)); });
                mb.appendChild(rr);
            });
            if (it.Allergens) {
                var al = el('div', 'evm-meal-allergens');
                al.appendChild(icon('fa-triangle-exclamation'));
                al.appendChild(el('strong', '', ' Allergens '));
                al.appendChild(document.createTextNode(it.Allergens));
                mb.appendChild(al);
            }
            panel.appendChild(mb);
        }
        // Equal thirds, icon over label (>= 56px tall).
        var acts = actGrid(3);
        acts.appendChild(pinAct(it));
        acts.appendChild(actBtn('fa-calendar-plus', 'Add to calendar', 'ics-item', { id: it.EventScheduleId }));
        acts.appendChild(actBtn('fa-share-nodes', 'Share', 'share', { id: it.EventScheduleId }));
        panel.appendChild(acts);
    }

    function openSheet(id, opener) {
        var it = findItem(id);
        if (!it) return;
        S.openerId = id;
        if (opener) S.pendingOpener = opener;
        var h = '#' + S.tab + '/item-' + id;
        if (root.location.hash.toLowerCase() === h) { buildItemSheet(it); return; }
        S.sheetPushed = true;
        try { root.history.pushState(null, '', h); } catch (e) { root.location.hash = h; }
        route({ pushed: true });
    }


    // ---- appearance (Day | Night | Auto) ---------------------------------------------------------
    // Same preference the regular ORK uses (localStorage 'ork_theme': 'dark' | 'light' | unset = Auto),
    // so a choice made here carries back to the rest of the site and vice versa.
    function themePref() {
        var v = null;
        try { v = root.localStorage.getItem('ork_theme'); } catch (e) { /* treat as unset */ }
        return v === 'dark' ? 'dark' : v === 'light' ? 'light' : 'auto';
    }
    function osDark() { return !!(root.matchMedia && root.matchMedia('(prefers-color-scheme: dark)').matches); }
    function applyTheme(pref) {
        var h = document.documentElement;
        try {
            if (pref === 'auto') root.localStorage.removeItem('ork_theme');
            else root.localStorage.setItem('ork_theme', pref);
        } catch (e) { /* preference is not persisted */ }
        if (pref === 'dark' || (pref === 'auto' && osDark())) h.setAttribute('data-theme', 'dark');
        else if (pref === 'light') h.setAttribute('data-theme', 'light');
        else h.removeAttribute('data-theme');
    }
    function themeCard() {
        var list = el('div', 'evm-tgroup-list evm-ilist evm-theme-card');
        var row = el('div', 'evm-theme-row');
        var lbl = el('div', 'evm-theme-label', 'Appearance');
        lbl.id = 'evm-theme-label';
        row.appendChild(lbl);
        var seg = el('div', 'evm-seg evm-themeseg');
        seg.setAttribute('role', 'group');
        seg.setAttribute('aria-labelledby', 'evm-theme-label');
        var cur = themePref();
        var opts = [['light', 'Day', 'fa-sun'], ['dark', 'Night', 'fa-moon'], ['auto', 'Auto', 'fa-circle-half-stroke']];
        opts.forEach(function (o) {
            var b = btn('evm-seg-opt evm-theme-opt', '', 'theme', { theme: o[0] });
            b.appendChild(icon(o[2], 'evm-theme-icon'));
            b.appendChild(document.createTextNode(o[1]));
            b.setAttribute('aria-pressed', cur === o[0] ? 'true' : 'false');
            b.addEventListener('click', function () {
                applyTheme(o[0]);
                Array.prototype.forEach.call(seg.querySelectorAll('.evm-seg-opt'), function (x) {
                    x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
                });
                var ink = seg.querySelector('.evm-seg-ink');
                if (ink) { // slide the pill in place: the menu itself is not re-rendered
                    if (!reducedMotion()) ink.classList.add('evm-ink-anim');
                    ink.style.width = b.offsetWidth + 'px';
                    ink.style.height = b.offsetHeight + 'px';
                    ink.style.transform = 'translate(' + b.offsetLeft + 'px,' + b.offsetTop + 'px)';
                }
                announce('Appearance: ' + o[1]);
            });
            seg.appendChild(b);
        });
        row.appendChild(seg);
        list.appendChild(row);
        inkSeg(seg, 'theme');
        return list;
    }

    function menuSheet() {
        var e = ev();
        var exitUrl = S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId;
        var acts = {
            share: function () { closeSheet(function () { share(); }); },
            ics: function () { closeSheet(downloadEventIcs); },
            'switch': function () { switchSheet(); },
            refresh: function () { closeSheet(function () { poll(true); }); },
            clear: function () { closeSheet(clearSavedData); }
        };
        var reopen = S.sheet && S.sheet.kind === 'menu' && S.menuPushed;
        openShell('menu', 0, 'evm-menu-title', function (panel) {
            var h = el('h2', 'evm-section-title evm-sheet-heading', 'Menu');
            h.id = 'evm-menu-title';
            panel.appendChild(h);
            menuModel((S.payload.Others || []).length > 0).forEach(function (grp, gi) {
                var list = el('div', 'evm-tgroup-list evm-ilist');
                grp.forEach(function (m) {
                    var node = m.key === 'exit'
                        ? irow(m.icon, m.label, { href: exitUrl, tone: m.tone, trail: 'chevron' })
                        : irow(m.icon, m.label, { sub: m.sub, tone: m.tone, trail: m.nav ? 'chevron' : '' });
                    node.setAttribute('data-menu', m.key);
                    if (acts[m.key]) node.addEventListener('click', acts[m.key]);
                    list.appendChild(node);
                });
                panel.appendChild(list);
                if (gi === 0) panel.appendChild(themeCard());
            });
        });
        // Android Back closes the menu instead of leaving Event Mode.
        if (!reopen && S.sheet) {
            try { root.history.pushState({ evmMenu: 1 }, '', root.location.href); S.menuPushed = true; } catch (x) { S.menuPushed = false; }
        }
        setBackground(true);
    }

    function switchSheet() {
        openShell('menu', 0, 'evm-switch-title', function (panel) {
            var h = el('h2', 'evm-section-title evm-sheet-heading', 'Switch event');
            h.id = 'evm-switch-title';
            panel.appendChild(h);
            var list = el('div', 'evm-tgroup-list evm-ilist');
            (S.payload.Others || []).forEach(function (o) {
                list.appendChild(irow('fa-calendar-days', o.Name, {
                    href: S.uir + 'EventMode/index/' + o.EventId + '/' + o.DetailId,
                    sub: rangeShort(o.Start, o.End) +' \u00b7 ' + (o.Reason === 'signed_in' ? 'signed in' : 'RSVP\u2019d')
                }));
            });
            panel.appendChild(list);
        });
    }

    function trapKeys(e) {
        if (!S.sheet) return;
        if (e.key === 'Escape') { e.preventDefault(); closeSheet(); return; }
        if (e.key !== 'Tab') return;
        var f = S.sheet.panel.querySelectorAll('a[href], button:not([disabled]), input, [tabindex="-1"]');
        var list = Array.prototype.filter.call(f, function (n) { return !n.hidden; });
        if (!list.length) return;
        var first = list[0], last = list[list.length - 1];
        if (e.shiftKey && (document.activeElement === first || !S.sheet.panel.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }

    // ---- pins

    function togglePin(id) {
        id = +id;
        var i = S.pins.indexOf(id);
        var first = !S.pins.length && i < 0;
        if (i >= 0) S.pins.splice(i, 1); else S.pins.push(id);
        if (!S.auth) sset('l', ukey('pins', detailKey()), S.pins);
        if (first) toast('Pinned on this phone.');
        document.querySelectorAll('[data-act="pin"][data-id="' + id + '"]').forEach(function (b) {
            var on = S.pins.indexOf(id) >= 0;
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            var ic = b.querySelector('i');
            if (ic) ic.className = (on ? 'fa-solid' : 'fa-regular') + ' fa-star';
            var lb = b.querySelector('.evm-act-label');
            if (lb) lb.textContent = on ? 'Pinned' : 'Pin';
        });
        render(['today']);
        if (S.pinned) {
            var at = agendaPins().indexOf(document.activeElement);
            renderAgendaList();
            if (at >= 0) focusAgendaPin(id, at);
        }
        pinFx(id, S.pins.indexOf(id) >= 0);
    }

    function agendaPins() { return Array.prototype.slice.call(document.querySelectorAll('#evm-ag-list .evm-item-pin')); }

    // The Pinned list was rebuilt under a focused star: stay on it if it is still there, else
    // take the row that moved into its place, else the (now empty) list.
    function focusAgendaPin(id, at) {
        var pins = agendaPins();
        var to = pins.filter(function (b) { return +b.getAttribute('data-id') === id; })[0] || pins[Math.min(at, pins.length - 1)] || $('evm-ag-list');
        if (!to) return;
        try { to.focus({ preventScroll: true }); } catch (e) { to.focus(); }
    }

    // Confirmation motion on the star (every copy of it: Agenda row, Today row, item sheet).
    // Runs after the re-renders above so it lands on the stars that are actually on screen.
    function pinFx(id, on) {
        if (reducedMotion()) return;
        var cls = on ? 'evm-pin-pop' : 'evm-pin-drop';
        document.querySelectorAll('[data-act="pin"][data-id="' + id + '"] i').forEach(function (ic) {
            ic.classList.remove('evm-pin-pop', 'evm-pin-drop');
            void ic.offsetWidth; // restart the animation if it is tapped again quickly
            ic.classList.add(cls);
            ic.addEventListener('animationend', function done(e) {
                if (e.target !== ic) return; // the ring pseudo-element ends too
                ic.classList.remove(cls);
                ic.removeEventListener('animationend', done);
            });
        });
    }

    // ---- RSVP

    function setRsvp(status) {
        var me = S.payload.Me;
        if (!me || S.offline || S.auth) return;
        status = status || '';
        var prev = me.Rsvp || '', prevCounts = { g: S.payload.Counts.Going, i: S.payload.Counts.Interested };
        if (prev === status) { if (!status) toast('You haven\u2019t RSVP\u2019d, so there\u2019s nothing to withdraw.'); return; }
        var seq = ++S.rsvpSeq;
        S.rsvpPending = true;
        me.Rsvp = status;
        render(['today']);
        var fd = new root.FormData();
        fd.append('EventCalendarDetailId', String(ev().DetailId));
        if (status) fd.append('Status', status);
        var url = S.uir + 'EventRsvpAjax/' + (status ? 'set' : 'withdraw');
        // Handlers re-read S.payload (a poll may have replaced it) and only the newest save wins.
        function revert() {
            if (seq !== S.rsvpSeq) return;
            S.rsvpPending = false;
            var p = S.payload;
            if (p.Me) p.Me.Rsvp = prev;
            p.Counts = Object.assign({}, p.Counts, { Going: prevCounts.g, Interested: prevCounts.i });
            render(['today']);
            toast('Couldn\u2019t save your RSVP. Try again.');
        }
        root.fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.text().then(function (t) { return readReply(r.ok, t); }); })
            .then(function (reply) {
                if (reply.kind === 'auth') { S.rsvpPending = false; goAuth(); return; }
                if (reply.kind !== 'ok') { revert(); return; }
                if (seq !== S.rsvpSeq) return;
                var j = reply.data;
                S.rsvpPending = false;
                var p = S.payload, c = Object.assign({}, p.Counts);
                if (typeof j.going_count === 'number') c.Going = j.going_count;
                if (typeof j.interested_count === 'number') c.Interested = j.interested_count;
                p.Counts = c;
                if (p.Me) p.Me.Rsvp = j.my_status || '';
                render(['today']);
                var saved = RSVP_OPTS.filter(function (o) { return o[0] && o[0] === j.my_status; })[0];
                if (saved) announce('RSVP saved: ' + saved[1]); else toast('RSVP withdrawn.');
                saveSnapshot();
                pollNow(); // an RSVP opens the People list, withdrawing can close it
            })
            .catch(revert);
    }

    // The server said logged out (status 5): nothing of this player stays on the phone, in
    // storage or on screen.
    function goAuth() {
        S.auth = true;
        clearTimeout(S.pollTimer);
        purgeStorage();
        S.noPersist = true;
        S.pins = [];
        resetFilters();
        S.payload = Core.signedOut(S.payload);
        var dataEl = $('evm-data');
        if (dataEl) dataEl.textContent = '';
        render('all');
    }

    // ---- polling

    function schedulePoll() {
        clearTimeout(S.pollTimer);
        if (S.auth || S.gone) return;
        var d = jitter(pollDelay(state(), S.failures), Math.random());
        if (d === null) return;
        S.pollTimer = setTimeout(function () { poll(false); }, d);
    }

    // Ask now, whatever the timer says. A poll already under way may predate what just changed,
    // so it is followed by another.
    function pollNow() { if (S.inflight) S.pollAgain = true; else poll(false); }
    function afterPoll() {
        if (S.pollAgain) { S.pollAgain = false; poll(false); } else schedulePoll();
    }

    // opts.visible: a visibility-triggered poll, skipped within VIS_GAP of the last success.
    function poll(manual, opts) {
        opts = opts || {};
        if (S.auth || S.gone) return;
        if (S.inflight) { if (manual) { S.refreshing = true; refreshStatusLine(); } return; }
        if (opts.visible && S.lastOk && Date.now() - S.lastOk < VIS_GAP) { schedulePoll(); return; }
        clearTimeout(S.pollTimer);
        if (!manual && !shouldPoll(state(), document.visibilityState === 'visible')) { schedulePoll(); return; }
        if (root.navigator && root.navigator.onLine === false) { S.offline = true; refreshStatusLine(); render(['today', 'people']); schedulePoll(); return; }
        if (manual) { S.refreshing = true; S.errored = false; refreshStatusLine(); }
        var e = ev();
        var url = S.uir + 'EventModeAjax/snapshot/' + e.EventId + '/' + e.DetailId + '&rev=' + encodeURIComponent(S.payload.Rev || '') +
            '&rrev=' + encodeURIComponent(Core.rosterRevOf(S.payload));
        var ctl = root.AbortController ? new root.AbortController() : null;
        var timer = setTimeout(function () { if (ctl) ctl.abort(); }, POLL_TIMEOUT);
        var seqAtStart = S.rsvpSeq;
        S.inflight = true;
        function done() { clearTimeout(timer); S.inflight = false; S.refreshing = false; }
        root.fetch(url, ctl ? { credentials: 'same-origin', signal: ctl.signal } : { credentials: 'same-origin' })
            .then(function (r) { return r.text().then(function (t) { return readReply(r.ok, t); }); })
            .then(function (reply) {
                done();
                if (reply.kind === 'auth') { goAuth(); return; }
                if (reply.kind === 'gone') { S.gone = true; clearTimeout(S.pollTimer); refreshStatusLine(); return; }
                if (reply.kind !== 'ok') throw new Error('snapshot failed');
                var j = reply.data;
                var wasOffline = S.offline || S.errored;
                S.failures = 0; S.errored = false; S.offline = false; S.lastOk = Date.now();
                var merged = Core.mergeSnapshot(S.payload, j);
                if (!merged) { afterPoll(); return; }
                // A different player is now signed in on this browser: wipe and reload.
                if (merged.Me && S.uid && +merged.Me.MundaneId !== +S.uid) { purgeStorage(); S.noPersist = true; root.location.reload(); return; }
                // Keep the optimistic RSVP while a save is pending or finished after this poll began.
                if ((S.rsvpPending || seqAtStart !== S.rsvpSeq) && S.payload.Me && merged.Me) {
                    merged.Me = Object.assign({}, merged.Me, { Rsvp: S.payload.Me.Rsvp });
                    merged.Counts = Object.assign({}, merged.Counts, { Going: S.payload.Counts.Going, Interested: S.payload.Counts.Interested });
                }
                var structural = j.Full && merged.Rev !== S.payload.Rev;
                var prev = S.payload;
                var rosterChanged = merged.Roster !== prev.Roster || !!merged.RosterHidden !== !!prev.RosterHidden;
                var personal = personalSig(merged) !== personalSig(prev);
                var meChanged = personal && JSON.stringify(merged.Me || null) !== JSON.stringify(prev.Me || null);
                S.payload = merged;
                var changedIds = structural ? changedItemIds(prev, merged) : [];
                if (structural || wasOffline || manual) render('all');
                else if (personal || rosterChanged) render(meChanged ? ['today', 'feast', 'people'] : ['today', 'people']);
                else refreshStatusLine();
                if (changedIds.length) { S.pendingFlash = { ids: changedIds, at: Date.now() }; flashPending(); }
                saveSnapshot();
                afterPoll();
            })
            .catch(function () {
                done();
                S.pollAgain = false;
                S.failures++;
                if (root.navigator && root.navigator.onLine === false) S.offline = true; else S.errored = true;
                refreshStatusLine();
                render(['today', 'people']);
                schedulePoll();
            });
    }

    // ---- tick

    function tick() {
        if (!S.payload) return;
        var now = nowN();
        renderAppBar();
        refreshStatusLine();
        // Rebuild only when something time-dependent changed; otherwise patch the now rule.
        var key = timeSig(now) + '|' + S.tab;
        if (key !== S.tickKey) {
            var firstTick = !S.tickKey, nowBefore = nowIds();
            S.tickKey = key;
            var fk = focusKey(), y = root.pageYOffset;
            if (S.tab === 'today') renderToday();
            if (S.tab === 'agenda') renderAgendaList();
            if (S.tab === 'feast') renderFeast();
            if (S.tab === 'map') paintMapSelection();
            restoreFocus(fk);
            root.scrollTo(0, y);
            if (!firstTick) popNewNow(nowBefore);
        } else {
            var rule = $('evm-now-rule');
            if (rule) rule.textContent = 'now ' + tlabel(now);
        }
    }

    // Everything the views read from the clock, as one string.
    function timeSig(now) {
        var on = [], past = [], started = 0;
        (S.payload.Schedule || []).forEach(function (it) {
            if (itemOn(it, now)) on.push(it.EventScheduleId);
            else if (itemPast(it, now)) past.push(it.EventScheduleId);
            if (it.StartTime <= now) started++;
        });
        var m = Core.nextMeal(S.payload.Schedule, now);
        return [state(), boardToday(), on.join(','), past.join(','), started, m ? m.EventScheduleId : '', isStale() ? 1 : 0].join('|');
    }

    // ---- calendar, share

    function downloadIcs(items, name) {
        var text = Core.buildIcs({ items: items });
        var blob = new root.Blob([text], { type: 'text/calendar;charset=utf-8' });
        var u = root.URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = u; a.download = name; a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(function () { root.URL.revokeObjectURL(u); }, 1000);
        toast('Calendar file downloaded.');
    }

    function downloadEventIcs() {
        var e = ev();
        downloadIcs([{
            uid: 'evm-' + e.DetailId + '@ork', start: e.Start, end: e.End, title: e.Name,
            location: venueLine() || (S.payload.Venue || {}).AtParkName || '',
            description: 'Event Mode: ' + (e.ModeUrl || ''), url: e.DetailUrl
        }], Core.slug(e.Name) + '.ics');
    }

    function downloadItemIcs(id) {
        var it = findItem(id), e = ev();
        if (!it) return;
        downloadIcs([{
            uid: 'evm-' + e.DetailId + '-' + it.EventScheduleId + '@ork', start: it.StartTime, end: it.EndTime,
            title: it.Title + ' — ' + e.Name, location: it.Location || '', description: it.Description || '', url: e.DetailUrl
        }], Core.slug(it.Title) + '.ics');
    }

    function share(id) {
        var e = ev(), it = id ? findItem(id) : null;
        var data = { title: it ? it.Title + ' at ' + e.Name : e.Name, url: e.DetailUrl };
        if (root.navigator && root.navigator.share) {
            root.navigator.share(data).catch(function () { /* cancelled */ });
        } else if (root.navigator && root.navigator.clipboard && root.navigator.clipboard.writeText) {
            root.navigator.clipboard.writeText(e.DetailUrl).then(function () { toast('Link copied'); }, function () { shareField(e.DetailUrl); });
        } else shareField(e.DetailUrl);
    }

    function shareField(url) {
        openShell('menu', 0, 'evm-share-title', function (panel) {
            var h = el('h2', 'evm-section-title evm-sheet-heading', 'Share event');
            h.id = 'evm-share-title';
            panel.appendChild(h);
            var inp = el('input', 'evm-search-input');
            inp.readOnly = true; inp.value = url;
            inp.setAttribute('aria-label', 'Event link');
            panel.appendChild(inp);
            setTimeout(function () { inp.select(); }, 0);
        });
    }

    // ---- events

    function onClick(ev_) {
        var t = ev_.target.closest ? ev_.target.closest('[data-act]') : null;
        if (!t) return;
        var act = t.getAttribute('data-act'), id = t.getAttribute('data-id');
        switch (act) {
            case 'map-place': case 'map-select': showPlace(t.getAttribute('data-place')); break;
            case 'map-earlier': S.mapEarlier = !S.mapEarlier; repaintMapSelection(); break;
            case 'map-retry': retryMap(); break;
            case 'map-zoom': zoomMap(+t.getAttribute('data-dir')); break;
            case 'open':
                // Wide Agenda: a row selects into the detail pane; elsewhere (and on phones) the sheet.
                if (S.agSplit && isWide() && t.closest('#evm-ag-list')) selectAgItem(id);
                else openSheet(id, t);
                break;
            case 'ag-step': if (t.getAttribute('aria-disabled') !== 'true') stepAgSel(+t.getAttribute('data-dir')); break;
            case 'filters-clear-all': S.cats = []; S.mine = false; S.pinned = false; S.q = ''; saveFilters(); filterAnim(renderAgenda); break;
            case 'sheet-close': closeSheet(); break;
            case 'pin': togglePin(id); break;
            case 'rsvp': setRsvp(t.getAttribute('data-status')); break;
            case 'retry': S.errored = false; poll(true); break;
            case 'goto': root.location.hash = '#' + (t.getAttribute('data-tab') || 'today'); break;
            case 'mine': S.mine = true; S.cats = []; S.pinned = false; saveFilters(); root.location.hash = '#agenda'; renderAgenda(); break;
            case 'day': S.day = t.getAttribute('data-day'); saveFilters(); agDayChanged(); break;
            case 'cat': {
                var c = t.getAttribute('data-cat');
                if (!c) { S.cats = []; S.mine = false; }
                else { var i = S.cats.indexOf(c); if (i >= 0) S.cats.splice(i, 1); else S.cats.push(c); }
                saveFilters(); filterAnim(renderAgenda); break;
            }
            case 'mine-toggle': S.mine = !S.mine; saveFilters(); filterAnim(renderAgenda); break;
            case 'search-toggle':
                S.searchOpen = !S.searchOpen;
                if (!S.searchOpen) S.q = '';
                saveFilters(); renderAgenda();
                if (S.searchOpen && $('evm-search-q')) $('evm-search-q').focus();
                break;
            case 'search-clear': { S.q = ''; saveFilters(); var sq = $('evm-search-q'); if (sq && t.id === 'evm-search-q-clear') { sq.value = ''; t.hidden = true; sq.focus(); filterAnim(renderAgendaList); } else filterAnim(renderAgenda); break; }
            case 'pinned-toggle': S.pinned = !S.pinned; saveFilters(); filterAnim(renderAgenda); break;
            case 'filters-clear': S.cats = []; S.mine = false; S.pinned = false; saveFilters(); filterAnim(renderAgenda); break;
            case 'jump-now': jumpToNow(); break;
            case 'meal-open': S.mealOpen[id] = true; renderFeast(); break;
            case 'menu-more': S.mealOpen['m' + id] = !S.mealOpen['m' + id]; renderFeast(); break;
            case 'people-sub':
                root.location.hash = t.getAttribute('data-sub') === 'staff' ? '#people/staff' : '#people';
                break;
            case 'people-mode': S.peopleMode = t.getAttribute('data-mode'); renderPeople(); break;
            case 'people-clear': S.peopleQ = ''; S.peopleMode = 'all'; renderPeople(); break;
            case 'people-q-clear': { S.peopleQ = ''; var pq = $('evm-people-q'); if (pq) { pq.value = ''; pq.focus(); } var pc = $('evm-people-q-clear'); if (pc) pc.hidden = true; renderPeopleList(); break; }
            case 'about-toggle': S.aboutOpen = !S.aboutOpen; renderInfo(); break;
            case 'ics-event': downloadEventIcs(); break;
            case 'ics-item': downloadItemIcs(id); break;
            case 'share': share(id); break;
            default: break;
        }
    }

    function onInput(e) {
        if (e.target.id === 'evm-search-q') { S.q = e.target.value; var sc = $('evm-search-q-clear'); if (sc) sc.hidden = !S.q; saveFilters(); filterAnim(renderAgendaList); }
        else if (e.target.id === 'evm-people-q') { S.peopleQ = e.target.value; var pcb = $('evm-people-q-clear'); if (pcb) pcb.hidden = !S.peopleQ; renderPeopleList(); }
    }

    function bind() {
        document.addEventListener('click', onClick);
        document.addEventListener('input', onInput);
        document.addEventListener('keydown', trapKeys);
        document.addEventListener('keydown', agArrowKey);
        // iOS Safari only applies :active (the pressed feedback) when a touchstart listener exists.
        document.addEventListener('touchstart', function () {}, { passive: true });
        var arrowRaf = 0;
        root.addEventListener('scroll', function () {
            if (S.tab !== 'agenda' || arrowRaf) return;
            arrowRaf = root.requestAnimationFrame(function () { arrowRaf = 0; jumpArrow(); });
        }, { passive: true });
        // A hash change fires BOTH popstate and hashchange a few ms apart; route once so the
        // sliding indicators finish their slide instead of being rebuilt mid-animation.
        var lastRouted = { hash: null, at: 0 };
        function routeOnce() {
            var now = Date.now();
            if (lastRouted.hash === root.location.hash && now - lastRouted.at < 120) return;
            lastRouted = { hash: root.location.hash, at: now };
            route();
        }
        root.addEventListener('hashchange', routeOnce);
        root.addEventListener('popstate', routeOnce);
        root.addEventListener('online', function () { S.offline = false; poll(true); });
        root.addEventListener('offline', function () { S.offline = true; refreshStatusLine(); render(['today', 'people']); });
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { tick(); poll(false, { visible: true }); } });
        var bar = document.querySelector('.evm-tabbar');
        root.addEventListener('scroll', queueStuck, { passive: true });
        if (root.matchMedia) {
            var mq = root.matchMedia('(prefers-color-scheme: dark)');
            var onOs = function () { if (themePref() === 'auto') applyTheme('auto'); };
            if (mq.addEventListener) mq.addEventListener('change', onOs); else if (mq.addListener) mq.addListener(onOs);
        }
        updateStuck();
        placeTabInk(false);
        root.addEventListener('resize', function () { placeTabInk(false); positionJump(); layoutMap(false); });
        applyWide();
        if (wideMql) {
            if (wideMql.addEventListener) wideMql.addEventListener('change', onWideChange); else if (wideMql.addListener) wideMql.addListener(onWideChange);
        }
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { placeTabInk(false); });
        if (bar) bar.addEventListener('click', function (e) {
            var a = e.target.closest && e.target.closest('.evm-tab');
            if (a && a.getAttribute('aria-current') === 'page') { e.preventDefault(); root.scrollTo(0, 0); }
        });
        var menu = document.querySelector('.evm-appbar-menu');
        if (menu) {
            menu.setAttribute('aria-haspopup', 'dialog');
            menu.setAttribute('aria-expanded', 'false');
            menu.addEventListener('click', function (e) { e.preventDefault(); menuSheet(); });
        }
    }

    // Layout hooks for CSS and later waves: body.evm-is-wide, #evm-sec-agenda.evm-ag-wide.
    function applyWide() {
        var w = isWide();
        document.body.classList.toggle('evm-is-wide', w);
        var ag = section('agenda');
        if (ag) ag.classList.toggle('evm-ag-wide', w);
        placeRailInOrder(w);
    }
    // Keyboard order follows the screen: in wide mode the rail sits between the app bar and the
    // content, so its <nav> moves in front of <main> (it is position: fixed, so nothing moves on
    // screen); on the phone it goes back after the content, as the bottom bar. Focus inside the
    // rail survives the move.
    function placeRailInOrder(w) {
        var nav = document.querySelector('.evm-tabbar'), main = S.main || $('evm-main');
        if (!nav || !main || !main.parentNode) return;
        if (!S.railHome) S.railHome = { parent: nav.parentNode, next: nav.nextSibling };
        var inWide = nav.nextElementSibling === main;
        if (w === inWide) return;
        var had = nav.contains(document.activeElement) ? document.activeElement : null;
        if (w) main.parentNode.insertBefore(nav, main);
        else S.railHome.parent.insertBefore(nav, S.railHome.next && S.railHome.next.parentNode === S.railHome.parent ? S.railHome.next : null);
        if (had) { try { had.focus({ preventScroll: true }); } catch (e) { had.focus(); } }
    }
    // Crossing the wide threshold (unfold, fold, rotate, window resize): rebuild the columns,
    // re-measure the tab indicator, re-aim the Now observer. An open sheet stays open and
    // simply restyles (bottom sheet <-> centred dialog).
    // Agenda keeps S.agSel across the change: unfolding with an Agenda item sheet open turns that
    // item into the selection (the sheet closes); folding opens no sheet and drops the item from
    // the hash (a reload on the phone must not pop one); unfolding again restores row + pane.
    function onWideChange() {
        var wide = isWide(), onAg = S.tab === 'agenda';
        if (wide && onAg && S.sheet && S.sheet.kind === 'item') { setAgSel(S.sheet.id); closeSheetDom(); }
        applyWide();
        if (S.payload) render('all');
        placeTabInk(false);
        if (onAg) {
            var h = wide && S.agSel !== null ? '#agenda/item-' + S.agSel : !wide && !S.sheet && /\/item[-\/]\d+/.test(root.location.hash) ? '#agenda' : '';
            if (h) { try { root.history.replaceState(null, '', h); } catch (e) { /* ignore */ } }
            watchNowRule();
        }
    }

    function init() {
        if (S.inited) return;
        S.inited = true;
        var dataEl = $('evm-data');
        var payload = null;
        try { payload = dataEl ? JSON.parse(dataEl.textContent) : null; } catch (e) { payload = null; }
        S.main = $('evm-main');
        S.uir = (S.main && S.main.getAttribute('data-uir')) || '';
        if (!Core || !EB) return;
        // Storage is scoped to the server-rendered viewer (data-uid when present, else Me).
        S.uid = +((S.main && S.main.getAttribute('data-uid')) || (payload && payload.Me && payload.Me.MundaneId) || 0);
        var snapAt = 0;
        if (!payload && S.uid) {
            // Fall back to this player's last good snapshot, using the id in the URL.
            var m = /EventMode\/index\/\d+\/(\d+)/.exec(root.location.href);
            var snap = m ? loadSnapshot(m[1]) : null;
            payload = snap && snap.payload;
            snapAt = snap ? snap.at : 0;
            S.fromSnap = !!snap;
        }
        if (!payload) return;
        // Older servers send no RosterRev/RosterHidden: treat them as '' and visible.
        payload.RosterRev = Core.rosterRevOf(payload);
        payload.RosterHidden = !!payload.RosterHidden;
        if (payload.RosterHidden) { payload.Roster = []; payload.RosterRev = ''; delete payload.RosterDropped; }
        S.payload = payload;
        pruneStorage();
        S.pins = (sget('l', ukey('pins', detailKey())) || []).map(Number);
        loadFilters();
        S.lastOk = snapAt || Date.now();
        if (!snapAt) saveSnapshot(true);
        S.offline = !!(root.navigator && root.navigator.onLine === false);
        bind();
        var h = root.location.hash;
        if (!h || parseHash(h).tab === 'today' && h !== '#today') {
            try { root.history.replaceState(null, '', '#' + parseHash(h).tab); } catch (e) { /* ignore */ }
        }
        render('all');
        route();
        if (S.payload) S.tickKey = timeSig(nowN()) + '|' + S.tab; // the first tick is not special: a minute that crosses an item start still animates
        S.tickTimer = setInterval(tick, 60000);
        schedulePoll();
        // welcome=1: today's sign-in was recorded; welcome=class: only the class changed.
        var wf = Core.welcomeFlag(root.location.href);
        if (/[?&]welcome=/.test(root.location.href.split('#')[0])) {
            if (wf) toast(Core.welcomeMessage(wf, payload.Me, payload.Event && payload.Event.Name));
            try { root.history.replaceState(null, '', Core.stripParam(root.location.href, 'welcome')); } catch (e) { /* ignore */ }
        }
    }

    var api = { init: init, render: render, isWide: isWide, _state: S, _pure: pure };
    root.EvmApp = api;
    document.addEventListener('DOMContentLoaded', init);
    if (typeof module === 'object' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : this);
