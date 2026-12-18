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

    var TABS = ['today', 'agenda', 'feast', 'people', 'info'];
    var TAB_TITLES = { today: 'Today', agenda: 'Agenda', feast: 'Feast', people: 'People', info: 'Info' };

    // ------------------------------------------------------------------ pure helpers

    function parseHash(hash) {
        var h = String(hash == null ? '' : hash).replace(/^#/, '').trim().toLowerCase();
        if (h === 'me') h = 'today';
        var parts = h.split('/');
        var tab = parts[0] === 'me' ? 'today' : parts[0];
        if (TABS.indexOf(tab) < 0) return { tab: 'today' };
        var out = { tab: tab };
        var m = /^item-(\d+)$/.exec(parts[1] || '');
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

    var pure = { parseHash: parseHash, pollDelay: pollDelay, shouldPoll: shouldPoll };

    if (typeof document === 'undefined') {
        if (typeof module === 'object' && module.exports) module.exports = { _pure: pure };
        return;
    }

    // ------------------------------------------------------------------ app

    var EB = root.EvBoardCore, Core = root.EvmCore;
    var S = {
        payload: null, tab: 'today', sub: 'all', item: null, uir: '', main: null,
        pins: [], day: '', cats: [], pinned: false, mine: false, q: '', searchOpen: false,
        peopleQ: '', peopleMode: 'all',
        failures: 0, lastOk: 0, offline: false, auth: false, errored: false, refreshing: false,
        pollTimer: null, tickTimer: null, tickKey: '',
        sheet: null, sheetPushed: false, toastTimer: null,
        scroll: {}, lastTab: null, mealOpen: {}, aboutOpen: false, menuOpen: false
    };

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
        try { if (s) s.setItem(key, JSON.stringify(val)); } catch (e) { /* quota / private mode */ }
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

    function dateRange() {
        var s = EB.parseNaive(ev().Start), e = EB.parseNaive(ev().End);
        if (!s) return '';
        if (!e || e.day === s.day) return dateShort(s.day);
        return dateShort(s.day) + ' – ' + dateShort(e.day);
    }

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

    function itemOn(item, now) {
        return item.EndTime > item.StartTime && item.StartTime <= now && now < item.EndTime;
    }
    function itemPast(item, now) {
        return item.EndTime > item.StartTime && item.EndTime <= now;
    }

    function findItem(id) {
        var list = S.payload.Schedule || [];
        for (var i = 0; i < list.length; i++) if (+list[i].EventScheduleId === +id) return list[i];
        return null;
    }

    function catStyle(node, name) {
        var c = (S.payload.Categories || {})[name];
        if (!c) return;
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

    function toast(msg) {
        var t = $('evm-toast');
        if (!t) return;
        t.textContent = msg;
        t.hidden = false;
        clearTimeout(S.toastTimer);
        S.toastTimer = setTimeout(function () { t.hidden = true; }, 3000);
    }

    function setStatus(kind, time) {
        var n = $('evm-status');
        if (!n) return;
        var draft = S.payload && S.payload.Event.Status && S.payload.Event.Status !== 'published';
        clear(n);
        n.className = 'evm-status';
        n.setAttribute('aria-live', 'polite');
        var text = '', cls = '';
        if (kind === 'offline') { text = 'Offline · showing info from ' + time; cls = 'evm-is-offline'; }
        else if (kind === 'error') { cls = 'evm-is-error'; }
        else if (kind === 'auth') { cls = 'evm-is-auth'; }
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
        } else if (text) {
            n.appendChild(document.createTextNode(text));
        }
        if (cls) n.classList.add(cls);
    }

    function refreshStatusLine() {
        var p = EB.parseNaive(nowN());
        var t = S.lastOk ? EB.fmtTime(EB.parseNaive(Core.nowNaive(new Date(S.lastOk))).min) : tlabel(nowN());
        if (S.auth) return setStatus('auth');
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
        var subEl = document.querySelector('.evm-appbar-sub');
        if (subEl) subEl.textContent = sub;
        var pill = document.querySelector('.evm-pill');
        if (pill) {
            clear(pill);
            pill.className = 'evm-pill evm-pill-' + st;
            if (st === 'live') { var d = el('span', 'evm-live-dot'); d.setAttribute('aria-hidden', 'true'); pill.appendChild(d); pill.appendChild(document.createTextNode('LIVE')); }
            else if (st === 'upcoming') pill.textContent = Core.upcomingLabel(e.Start, now);
            else pill.textContent = 'ENDED';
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

    function emptyState(iconName, title, text, actionLabel, act) {
        var d = el('div', 'evm-empty');
        var i = icon(iconName, 'evm-empty-icon');
        d.appendChild(i);
        d.appendChild(el('div', 'evm-empty-title', title));
        if (text) d.appendChild(el('div', 'evm-empty-text', text));
        if (actionLabel) d.appendChild(btn('evm-btn', actionLabel, act));
        return d;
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
        title.appendChild(icon(catIcon(it.Category)));
        title.appendChild(document.createTextNode(' ' + it.Title + ' '));
        if (isNow) title.appendChild(el('span', 'evm-badge evm-badge-now', 'NOW'));
        open.appendChild(title);
        var meta = el('span', 'evm-item-meta');
        var time = row.span;
        if (opts.day) time = EB.dayLabel(row.start.day).slice(0, 3) + ' ' + time;
        meta.appendChild(sr('from ' + longTime(row.start.min) + ' to ' + longTime(row.end.min)));
        var vis = el('span', '', time);
        vis.setAttribute('aria-hidden', 'true');
        meta.appendChild(vis);
        var bits = [];
        if (it.Location) bits.push(it.Location);
        var leads = leadNames(it, 2);
        if (leads) bits.push('\u{1F464} ' + leads);
        if (bits.length) meta.appendChild(document.createTextNode(' · ' + bits.join(' · ')));
        open.appendChild(meta);
        d.appendChild(open);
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
        // hero: only when there is no masthead (banner or heraldry) already at the top
        if (!e.BannerUrl && !e.HeraldryUrl) {
        var hero = el('div', 'evm-hero');
        if (e.BannerUrl) {
            var img = el('img', 'evm-hero-img');
            img.src = e.BannerUrl; img.alt = ''; img.decoding = 'async';
            img.style.objectPosition = (e.BannerOffsetX || 50) + '% ' + (e.BannerOffsetY || 50) + '%';
            hero.appendChild(img);
        }
        if (e.HeraldryUrl) {
            var h = el('img', 'evm-hero-heraldry');
            h.src = e.HeraldryUrl; h.alt = ''; h.decoding = 'async';
            hero.appendChild(h);
        }
        hero.appendChild(el('div', 'evm-hero-name', e.Name));
        hero.appendChild(el('div', 'evm-hero-meta', dateRange() + (e.EventType ? ' · ' + e.EventType : '')));
        b.appendChild(hero);
        }

        if (st === 'ended') {
            var endC = card('This event has ended.');
            endC.appendChild(el('p', '', 'Thanks for coming!'));
            if (me && me.SignedIn && me.ClassName) endC.appendChild(el('p', 'evm-item-meta', 'You were signed in as ' + me.ClassName));
            endC.appendChild(link('evm-card-more', 'See the event page ›', S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId));
            b.appendChild(endC);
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
            b.appendChild(cd);
        }

        if (me) b.appendChild(statusCard(me, st));
        if (st === 'live') nowNextCards(b, now);
        if (st === 'upcoming') firstUp(b);
        leadingCard(b, me, st, now);
        pinnedCard(b, st, now);
        mealCard(b, now);
        countsStrip(b);
    }

    function statusCard(me, st) {
        var c = el('div', 'evm-status-card');
        c.appendChild(el('h3', 'evm-card-title', 'Your status'));
        var today = boardToday();
        var signedToday = (me.SignedInDates || []).indexOf(today) >= 0;
        function row(text, sub, extra) {
            var r = el('div', 'evm-status-row' + (extra ? ' ' + extra : ''));
            var t = el('div', '');
            t.appendChild(document.createTextNode(text));
            if (sub) t.appendChild(el('div', 'evm-item-meta', sub));
            r.appendChild(t);
            return r;
        }
        if (signedToday) c.appendChild(row('✓ Signed in today as ' + (me.ClassName || 'a player')));
        else if (me.SignedIn) {
            var last = (me.SignedInDates || []).slice().sort().pop();
            c.appendChild(row('Signed in earlier (' + (last ? EB.dayLabel(last) : '') + ') — not yet today', 'Find a gate staffer to sign in for today.'));
        } else if (st === 'live') c.appendChild(row('Not signed in yet', 'Scan the sign-in code at gate, or ask a staffer.'));
        else if (st === 'upcoming') c.appendChild(row('Sign-in opens at the event'));
        if (me.Waivered === false) c.appendChild(row('No waiver on file — ask at gate', '', 'evm-is-warn'));
        if (me.IsStaff) {
            var sr_ = row('You\u2019re staff: ' + (me.StaffRole || 'Staff'));
            c.appendChild(sr_);
        }
        // RSVP
        var r = el('div', 'evm-status-row');
        if (st === 'ended') {
            var txt = me.Rsvp === 'going' ? 'You were going' : me.Rsvp === 'interested' ? 'You were interested' : 'No RSVP';
            r.appendChild(el('span', '', txt));
        } else {
            var wrap = el('div', '');
            wrap.style.width = '100%';
            wrap.appendChild(el('div', 'evm-item-meta', 'RSVP'));
            var g = el('div', 'evm-rsvp');
            g.setAttribute('role', 'radiogroup');
            g.setAttribute('aria-label', 'Your RSVP');
            [['going', 'Going'], ['interested', 'Interested'], ['', 'Not going']].forEach(function (o) {
                var on = (me.Rsvp || '') === o[0];
                var b = btn('evm-rsvp-opt', o[1], 'rsvp', { status: o[0] });
                b.setAttribute('role', 'radio');
                b.setAttribute('aria-checked', on ? 'true' : 'false');
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
                if (S.offline || S.auth) b.disabled = true;
                g.appendChild(b);
            });
            wrap.appendChild(g);
            if (S.offline) wrap.appendChild(el('div', 'evm-item-meta', 'RSVP needs a connection.'));
            r.appendChild(wrap);
        }
        c.appendChild(r);
        if (me.CanManage) {
            var m = el('div', 'evm-status-row');
            m.appendChild(link('evm-card-more', 'Manage this event ›', S.uir + 'Event/detail/' + ev().EventId + '/' + ev().DetailId));
            c.appendChild(m);
        }
        return c;
    }

    function listCard(title, rows, moreLabel, moreAct, opts) {
        var c = card(title);
        rows.forEach(function (r) { c.appendChild(itemRow(r, opts)); });
        if (moreLabel) c.appendChild(btn('evm-card-more', moreLabel, moreAct));
        return c;
    }

    function nowNextCards(b, now) {
        var nn = EB.nowNext(S.payload.Schedule || [], now, ev().Start, ev().End);
        var nowRows = nn ? nn.now.map(rowFromNow) : [];
        var nextRows = nn ? nn.next.slice(0, 3).map(rowFromNow) : [];
        if (!nowRows.length && !nextRows.length) {
            var c = card('');
            c.appendChild(el('p', '', 'Nothing scheduled right now.'));
            c.appendChild(btn('evm-card-more', 'See full agenda ›', 'goto', { tab: 'agenda' }));
            b.appendChild(c);
            return;
        }
        if (nowRows.length) b.appendChild(listCard('Happening now', nowRows,
            nn.more > 0 ? '+ ' + nn.more + ' more' : '', 'goto', null));
        if (nn && nn.more > 0) b.lastChild.lastChild.setAttribute('data-tab', 'agenda');
        if (nextRows.length) b.appendChild(listCard('Up next', nextRows));
    }

    function firstUp(b) {
        var days = Core.days(S.payload);
        if (!days.length) return;
        var d = Core.agendaDay(S.payload.Schedule, days[0], {});
        var rows = d.allDay.concat([].concat.apply([], d.groups.map(function (g) { return g.rows; }))).slice(0, 3);
        if (rows.length) b.appendChild(listCard('First up', rows, 'See full agenda ›', 'goto'));
        if (rows.length) b.lastChild.lastChild.setAttribute('data-tab', 'agenda');
    }

    function leadingCard(b, me, st, now) {
        if (!me) return;
        var items = Core.myDuties(S.payload.Schedule, me.MundaneId);
        if (st === 'live') items = items.filter(function (it) { return it.EndTime > now || it.EndTime <= it.StartTime; });
        if (!items.length) return;
        var rows = items.slice(0, 5).map(rowOf).filter(Boolean);
        var c = listCard('You\u2019re leading (' + items.length + ')', rows, items.length > 5 ? 'See all in Agenda ›' : '', 'mine');
        b.appendChild(c);
    }

    function pinnedCard(b, st, now) {
        var items = Core.pinned(S.payload.Schedule, S.pins);
        if (st === 'live') items = items.filter(function (it) { return it.EndTime > now; });
        if (!items.length) return;
        var c = card('Pinned (' + items.length + ')');
        items.slice(0, 5).map(rowOf).filter(Boolean).forEach(function (r) { c.appendChild(itemRow(r, { day: true })); });
        c.appendChild(el('p', 'evm-item-meta', 'Pins are saved on this phone only.'));
        b.appendChild(c);
    }

    function costText(it) {
        var m = Core.money(it.Cost);
        return m;
    }

    function mealCard(b, now) {
        var m = Core.nextMeal(S.payload.Schedule, now);
        if (!m) return;
        var c = card('Next meal');
        var row = rowOf(m);
        var bits = [row ? row.span : '', m.Location, costText(m)].filter(Boolean);
        var t = el('div', '');
        t.appendChild(icon('fa-utensils'));
        t.appendChild(document.createTextNode(' ' + m.Title + '  ' + bits.join(' · ')));
        c.appendChild(t);
        var menu = (m.Menu || '').split('\n').filter(function (x) { return x.trim(); }).slice(0, 2).join(', ');
        if (menu) c.appendChild(el('div', 'evm-item-meta', menu));
        c.appendChild(btn('evm-card-more', 'Feast tab ›', 'goto', { tab: 'feast' }));
        b.appendChild(c);
    }

    function countsStrip(b) {
        var cn = S.payload.Counts || {};
        var multi = Core.days(S.payload).length > 1;
        var today = Core.hereToday(S.payload.Roster, boardToday());
        var parts = [[cn.Here || 0, 'here']];
        if (multi && today) parts.push([today, 'today']);
        if (cn.Going) parts.push([cn.Going, 'going']);
        var c = btn('evm-counts', '', 'goto', { tab: 'people' });
        c.style.width = '100%'; c.style.border = '0'; c.style.background = 'none'; c.style.padding = '0';
        parts.forEach(function (x) {
            var s = el('span', '');
            s.appendChild(el('strong', '', String(x[0])));
            s.appendChild(document.createTextNode(' ' + x[1]));
            c.appendChild(s);
        });
        b.appendChild(c);
    }

    // ---- Agenda

    function loadFilters() {
        var f = sget('s', 'evm:filters:' + detailKey());
        if (f) {
            S.day = f.day || ''; S.cats = Array.isArray(f.cats) ? f.cats : [];
            S.pinned = !!f.pinned; S.mine = !!f.mine; S.q = f.q || '';
            S.searchOpen = !!S.q;
        }
    }
    function saveFilters() {
        sset('s', 'evm:filters:' + detailKey(), { day: S.day, cats: S.cats, pinned: S.pinned, mine: S.mine, q: S.q });
    }

    function defaultDay() {
        var days = Core.days(S.payload), st = state();
        if (!days.length) return '';
        if (st === 'live') { var t = boardToday(); return days.indexOf(t) >= 0 ? t : days[0]; }
        return st === 'ended' ? days[days.length - 1] : days[0];
    }

    function renderAgenda() {
        var b = bodyOf('agenda');
        if (!b) return;
        var p = S.payload, days = Core.days(p);
        if (!p.Schedule || !p.Schedule.length) {
            b.appendChild(emptyState('fa-calendar-xmark', 'The schedule hasn\u2019t been posted yet.', 'Organisers add it on the event page. Check back soon.'));
            return;
        }
        if (!S.day || days.indexOf(S.day) < 0) S.day = defaultDay();
        var tools = el('div', 'evm-status-row');
        tools.style.justifyContent = 'flex-end';
        var sb = btn('evm-btn evm-btn-ghost', '', 'search-toggle');
        sb.setAttribute('aria-label', 'Search the agenda');
        sb.setAttribute('aria-pressed', S.searchOpen ? 'true' : 'false');
        sb.appendChild(icon('fa-magnifying-glass'));
        var pb = btn('evm-btn evm-btn-ghost', '', 'pinned-toggle');
        pb.setAttribute('aria-label', 'Show pinned only');
        pb.setAttribute('aria-pressed', S.pinned ? 'true' : 'false');
        pb.appendChild(icon(S.pinned ? 'fa-star' : 'fa-regular fa-star'));
        tools.appendChild(sb); tools.appendChild(pb);
        b.appendChild(tools);
        if (S.searchOpen) {
            var sw = el('div', 'evm-search');
            var inp = el('input', 'evm-search-input');
            inp.type = 'search'; inp.id = 'evm-search-q'; inp.value = S.q;
            inp.placeholder = 'Search titles, places, people';
            inp.setAttribute('aria-label', 'Search the agenda');
            sw.appendChild(inp);
            b.appendChild(sw);
        }
        if (days.length > 1) {
            var dg = el('div', 'evm-days');
            dg.setAttribute('role', 'group'); dg.setAttribute('aria-label', 'Day');
            var today = boardToday();
            days.forEach(function (d) {
                var l = EB.dayLabel(d).slice(0, 3) + ' ' + (+d.slice(8));
                var x = btn('evm-day', l + (d === today && state() === 'live' ? ' •' : ''), 'day', { day: d });
                x.setAttribute('aria-pressed', d === S.day ? 'true' : 'false');
                if (d === today && state() === 'live') x.setAttribute('aria-current', 'date');
                dg.appendChild(x);
            });
            b.appendChild(dg);
        }
        var chips = el('div', 'evm-chips');
        chips.setAttribute('role', 'group'); chips.setAttribute('aria-label', 'Category');
        var all = btn('evm-chip', 'All', 'cat', { cat: '' });
        all.setAttribute('aria-pressed', (!S.cats.length && !S.mine) ? 'true' : 'false');
        chips.appendChild(all);
        if (p.Me && Core.myDuties(p.Schedule, p.Me.MundaneId).length) {
            var mine = btn('evm-chip evm-chip-mine', 'Mine', 'mine-toggle');
            mine.setAttribute('aria-pressed', S.mine ? 'true' : 'false');
            chips.appendChild(mine);
        }
        Core.categoriesPresent(p.Schedule, p.Categories || {}).forEach(function (n) {
            var c = btn('evm-chip', '', 'cat', { cat: n });
            catStyle(c, n);
            c.appendChild(icon(catIcon(n), 'evm-chip-icon'));
            c.appendChild(document.createTextNode(n));
            c.setAttribute('aria-pressed', S.cats.indexOf(n) >= 0 ? 'true' : 'false');
            chips.appendChild(c);
        });
        b.appendChild(chips);
        var list = el('div', 'evm-agenda-list');
        list.id = 'evm-ag-list';
        b.appendChild(list);
        var jump = btn('evm-jump-now', 'Jump to now', 'jump-now');
        jump.id = 'evm-jump-now'; jump.hidden = true;
        b.appendChild(jump);
        renderAgendaList();
    }

    function renderAgendaList() {
        var list = $('evm-ag-list');
        if (!list) return;
        clear(list);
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
                return;
            }
            rows.forEach(function (r) { list.appendChild(itemRow(r, { day: true })); });
            return;
        }
        var d = Core.agendaDay(p.Schedule, S.day, opts);
        if (!d.allDay.length && !d.groups.length) {
            if (S.pinned && !S.pins.length) {
                list.appendChild(emptyState('fa-star', 'No pins yet.', 'Tap ☆ on any item to add it to your agenda. Pins are saved on this phone only.'));
            } else if (S.cats.length || S.mine || S.pinned) {
                list.appendChild(emptyState('fa-filter', 'No ' + (S.cats.join(', ') || (S.mine ? 'led' : 'pinned')) + ' items on ' + dayName + '.', '', 'Clear filters', 'filters-clear'));
            } else {
                list.appendChild(emptyState('fa-calendar', 'Nothing scheduled on ' + dayName + '.'));
            }
            return;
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
        watchNowRule();
    }

    function nowRule(now) {
        var r = el('div', 'evm-now-rule', 'now ' + tlabel(now));
        r.id = 'evm-now-rule';
        return r;
    }

    function watchNowRule() {
        var rule = $('evm-now-rule'), jump = $('evm-jump-now');
        if (!jump) return;
        if (!rule) { jump.hidden = true; return; }
        if (root.IntersectionObserver) {
            if (S.io) S.io.disconnect();
            S.io = new root.IntersectionObserver(function (es) { jump.hidden = es[0].isIntersecting || S.tab !== 'agenda'; });
            S.io.observe(rule);
        } else jump.hidden = false;
    }

    function jumpToNow() {
        var rule = $('evm-now-rule');
        if (!rule) return;
        var reduce = root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var y = rule.getBoundingClientRect().top + root.pageYOffset - root.innerHeight / 3;
        root.scrollTo({ top: Math.max(0, y), behavior: reduce ? 'auto' : 'smooth' });
    }

    // ---- Feast

    function renderFeast() {
        var b = bodyOf('feast');
        if (!b) return;
        var p = S.payload, meals = Core.meals(p.Schedule), now = nowN();
        if (!meals.length) {
            b.appendChild(emptyState('fa-utensils', 'No meals posted for this event.', 'If there\u2019s a feast, its details will appear here once feast staff add it.'));
        } else {
            var byDay = {}, order = [];
            meals.forEach(function (m) {
                var sg = EB.segments(m)[0];
                if (!sg) return;
                if (!byDay[sg.day]) { byDay[sg.day] = []; order.push(sg.day); }
                byDay[sg.day].push(m);
            });
            order.forEach(function (day) {
                b.appendChild(el('div', 'evm-staff-role', EB.dayDateLabel(day)));
                byDay[day].forEach(function (m) { b.appendChild(mealCardFull(m, now)); });
            });
        }
        if (p.Me) b.appendChild(dietCard(p.Me));
        var note = el('p', 'evm-item-meta', 'Allergen notes come from the feast staff. If in doubt, ask them before you eat.');
        b.appendChild(note);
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
            var one = btn('evm-item-open', m.Title + ' · ' + (row ? row.span : '') + ' · done', 'meal-open', { id: m.EventScheduleId });
            one.style.minHeight = '44px';
            c.appendChild(one);
            return c;
        }
        var t = el('h3', 'evm-card-title');
        t.appendChild(icon('fa-utensils'));
        t.appendChild(document.createTextNode(' ' + m.Title + ' '));
        if (isNow) t.appendChild(el('span', 'evm-badge evm-badge-now', 'NOW'));
        c.appendChild(t);
        var bits = [row ? row.span : '', m.Location, costText(m)].filter(Boolean);
        c.appendChild(el('div', 'evm-item-meta', bits.join(' · ')));
        var menu = el('div', 'evm-meal-menu');
        if (m.Menu && m.Menu.trim()) {
            menu.appendChild(el('div', 'evm-card-title', 'Menu'));
            var lines = m.Menu.split('\n');
            var mt = el('div', 'evm-meal-row', '');
            lines.slice(0, S.mealOpen['m' + m.EventScheduleId] ? lines.length : 6).forEach(function (ln) { mt.appendChild(el('div', '', ln)); });
            menu.appendChild(mt);
            if (lines.length > 6) menu.appendChild(btn('evm-card-more', S.mealOpen['m' + m.EventScheduleId] ? 'Show less' : 'Show full menu', 'menu-more', { id: m.EventScheduleId }));
        } else menu.appendChild(el('div', 'evm-item-meta', 'Menu not posted yet.'));
        c.appendChild(menu);
        if (m.Dietary) {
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
        var staff = (m.Leads || []).map(function (l) { return { id: l.MundaneId, name: l.Persona }; });
        if (!staff.length) {
            staff = (S.payload.Staff || []).filter(function (s) { return (s.LeadCategories || []).indexOf('Feast and Food') >= 0; })
                .map(function (s) { return { id: s.MundaneId, name: s.Persona }; });
        }
        if (staff.length) {
            var sf = el('div', 'evm-meal-row');
            sf.appendChild(document.createTextNode('Feast staff: '));
            staff.forEach(function (s, i) {
                if (i) sf.appendChild(document.createTextNode(', '));
                sf.appendChild(link('evm-person-name', s.name, profileUrl(s.id)));
                sf.lastChild.style.display = 'inline';
            });
            c.appendChild(sf);
        }
        var acts = el('div', 'evm-sheet-actions');
        var pinned = S.pins.indexOf(+m.EventScheduleId) >= 0;
        var pb = btn('evm-btn', pinned ? ' Pinned' : ' Pin', 'pin', { id: m.EventScheduleId });
        pb.insertBefore(icon(pinned ? 'fa-star' : 'fa-regular fa-star'), pb.firstChild);
        pb.setAttribute('aria-pressed', pinned ? 'true' : 'false');
        pb.setAttribute('aria-label', 'Pin ' + m.Title);
        acts.appendChild(pb);
        var cb = btn('evm-btn', ' Calendar', 'ics-item', { id: m.EventScheduleId });
        cb.insertBefore(icon('fa-calendar-plus'), cb.firstChild);
        acts.appendChild(cb);
        c.appendChild(acts);
        return c;
    }

    function dietCard(me) {
        var c = el('div', 'evm-diet');
        c.appendChild(el('h3', 'evm-card-title', 'Your dietary profile'));
        var d = me.Dietary;
        var txt;
        if (!d) txt = 'You haven\u2019t set dietary preferences.';
        else if (d.NoRestrictions) txt = 'No dietary restrictions';
        else txt = (d.Labels || []).join(' · ') || 'You haven\u2019t set dietary preferences.';
        c.appendChild(el('p', '', txt));
        if (d) c.appendChild(el('p', 'evm-item-meta', d.IsAnonymous ? 'Feast staff see your needs without your name.' : 'Feast staff see this when planning.'));
        c.appendChild(link('evm-card-more', 'Edit on your profile ›', profileUrl(me.MundaneId)));
        return c;
    }

    function appendLinked(node, text) {
        Core.linkify(text).forEach(function (seg) {
            if (seg.t === 'link') node.appendChild(link('', seg.v, seg.v, true));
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
        var seg = el('div', 'evm-seg');
        seg.setAttribute('role', 'group'); seg.setAttribute('aria-label', 'People');
        [['all', 'Who\u2019s here (' + (cn.Here || 0) + ')'], ['staff', 'Staff (' + staff.length + ')']].forEach(function (o) {
            var s = btn('evm-seg-opt', o[1], 'people-sub', { sub: o[0] });
            s.setAttribute('aria-pressed', S.sub === o[0] ? 'true' : 'false');
            seg.appendChild(s);
        });
        b.appendChild(seg);
        var c = el('div', 'evm-people-body');
        c.id = 'evm-people-body';
        b.appendChild(c);
        if (S.sub === 'staff') renderStaff(c); else renderHere(b, c);
    }

    function renderHere(b, c) {
        var p = S.payload, cn = p.Counts || {}, st = state(), me = p.Me;
        var controls = el('div', 'evm-people-controls');
        controls.setAttribute('data-evm-controls', '1');
        var sw = el('div', 'evm-search');
        var inp = el('input', 'evm-search-input');
        inp.type = 'search'; inp.id = 'evm-people-q'; inp.value = S.peopleQ;
        inp.placeholder = 'Search by persona or park';
        inp.setAttribute('aria-label', 'Search players');
        sw.appendChild(inp);
        controls.appendChild(sw);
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
        var cl = (cn.Here || 0) + ' signed in' + (Core.days(p).length > 1 ? ' · ' + today + ' today' : '') + ' · ' + (cn.Going || 0) + ' going';
        controls.appendChild(el('div', 'evm-item-meta', cl));
        b.insertBefore(controls, c);
        var f = el('p', 'evm-item-meta', 'Only players signed in to this event are listed. Visible to logged-in ORK players.');
        f.id = 'evm-people-foot';
        b.appendChild(f);
        renderPeopleList();
    }

    function renderPeopleList() {
        var c = $('evm-people-body');
        if (!c) return;
        clear(c);
        var p = S.payload, st = state(), me = p.Me;
        if (st === 'upcoming') {
            c.appendChild(emptyState('fa-clock', 'Sign-in opens at the event.', (p.Counts.Going || 0) + ' going · ' + (p.Counts.Interested || 0) + ' interested.'));
            return;
        }
        if (!(p.Roster || []).length) {
            c.appendChild(emptyState('fa-users', 'No one\u2019s signed in yet.', 'Players appear here once they\u2019re signed in at gate. ' + (p.Counts.Going || 0) + ' going · ' + (p.Counts.Interested || 0) + ' interested.'));
            return;
        }
        var rows = Core.rosterFilter(p.Roster, { q: S.peopleQ, mode: S.peopleMode, today: boardToday(), park: me ? { ParkAbbr: me.ParkAbbr, KingdomAbbr: me.KingdomAbbr } : null });
        if (!rows.length) {
            c.appendChild(emptyState('fa-magnifying-glass', 'No one matches \u201C' + S.peopleQ + '\u201D.', '', 'Clear', 'people-clear'));
            return;
        }
        var last = '';
        rows.forEach(function (r) {
            var l = Core.letterOf(r.Persona);
            if (l !== last) {
                var lh = el('div', 'evm-letter', l); lh.id = 'evm-letter-' + (l === '#' ? 'hash' : l);
                c.appendChild(lh); last = l;
            }
            c.appendChild(personRow(r, me));
        });
        if (rows.length > 60) {
            var az = el('nav', 'evm-az');
            az.setAttribute('aria-label', 'Jump to letter');
            var seen = {};
            rows.forEach(function (r) { seen[Core.letterOf(r.Persona)] = true; });
            Object.keys(seen).sort().forEach(function (l) {
                var a = btn('', l, 'letter', { letter: l === '#' ? 'hash' : l });
                a.style.minHeight = '24px'; a.style.background = 'none'; a.style.border = '0'; a.style.color = 'var(--evm-link)';
                az.appendChild(a);
            });
            c.appendChild(az);
        }
    }

    function personRow(r, me) {
        var a = el('a', 'evm-person');
        a.href = profileUrl(r.MundaneId);
        var av = el('span', 'evm-avatar', Core.initials(r.Persona));
        av.setAttribute('data-c', String(((+r.MundaneId % 12) + 12) % 12));
        av.setAttribute('aria-hidden', 'true');
        a.appendChild(av);
        var t = el('span', '');
        t.style.minWidth = '0'; t.style.flex = '1 1 auto';
        var n = el('span', 'evm-person-name', r.Persona + ' ');
        if (r.IsStaff) n.appendChild(el('span', 'evm-badge evm-badge-staff', 'STAFF'));
        if (me && +me.MundaneId === +r.MundaneId) n.appendChild(el('span', 'evm-badge evm-badge-you', 'YOU'));
        if (r.Online) n.appendChild(el('span', 'evm-badge evm-badge-online', 'ONLINE'));
        t.appendChild(n);
        t.appendChild(el('span', 'evm-person-meta', [r.ParkName, r.KingdomAbbr, r.ClassName].filter(Boolean).join(' · ')));
        a.appendChild(t);
        return a;
    }

    function renderStaff(c) {
        var staff = S.payload.Staff || [];
        if (!staff.length) {
            c.appendChild(emptyState('fa-user-shield', 'No staff listed.', 'The organisers haven\u2019t added staff for this event.'));
            return;
        }
        var last = null;
        staff.forEach(function (s) {
            var role = s.RoleName || 'Staff';
            if (role !== last) { c.appendChild(el('div', 'evm-staff-role', role)); last = role; }
            var a = el('a', 'evm-person');
            a.href = profileUrl(s.MundaneId);
            var av = el('span', 'evm-avatar', Core.initials(s.Persona));
            av.setAttribute('data-c', String(((+s.MundaneId % 12) + 12) % 12));
            av.setAttribute('aria-hidden', 'true');
            a.appendChild(av);
            var t = el('span', '');
            t.style.flex = '1 1 auto';
            t.appendChild(el('span', 'evm-person-name', s.Persona));
            (s.LeadCategories || []).forEach(function (cat) {
                var bd = el('span', 'evm-badge');
                catStyle(bd, cat);
                bd.appendChild(icon(catIcon(cat)));
                bd.appendChild(document.createTextNode(' ' + cat));
                t.appendChild(document.createTextNode(' '));
                t.appendChild(bd);
            });
            a.appendChild(t);
            c.appendChild(a);
        });
        c.appendChild(el('p', 'evm-item-meta', 'Need help? Look for staff at gate or ask any staffer listed here.'));
    }

    // ---- Info

    function venueLine() {
        var v = S.payload.Venue || {};
        var city = [v.City, [v.Province, v.PostalCode].filter(Boolean).join(' ')].filter(Boolean).join(', ');
        return [v.Address, city].filter(Boolean).join(', ');
    }

    function renderInfo() {
        var b = bodyOf('info');
        if (!b) return;
        var p = S.payload, e = p.Event, v = p.Venue || {};
        if (e.DescriptionHtml) {
            var ab = el('div', 'evm-info-about');
            ab.appendChild(el('h3', 'evm-card-title', 'About'));
            var body = el('div', 'evm-info-about-body');
            body.innerHTML = e.DescriptionHtml; // server-sanitised (ork_markdown_safe)
            body.style.overflow = 'hidden';
            if (!S.aboutOpen) body.style.maxHeight = '12em';
            ab.appendChild(body);
            var more = btn('evm-card-more', S.aboutOpen ? 'Show less ▴' : 'Read more ▾', 'about-toggle');
            more.setAttribute('aria-expanded', S.aboutOpen ? 'true' : 'false');
            more.hidden = true;
            ab.appendChild(more);
            b.appendChild(ab);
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
        b.appendChild(w);

        var wh = el('div', 'evm-info-where');
        wh.appendChild(el('h3', 'evm-card-title', 'Where'));
        var line = venueLine();
        if (!v.AtParkName && !line) wh.appendChild(el('p', '', 'Location not posted.'));
        else {
            if (v.AtParkName) { var ap = el('p', '', v.AtParkName); ap.style.fontWeight = '700'; wh.appendChild(ap); }
            if (line) wh.appendChild(el('p', '', line));
            var map = v.MapLink || (line ? 'https://maps.google.com/maps?q=' + encodeURIComponent(line) : '');
            var acts = el('div', 'evm-sheet-actions');
            if (map) acts.appendChild(link('evm-btn', 'Open in Maps', map, true));
            if (v.MapUrl) acts.appendChild(link('evm-btn', (v.MapUrlName || 'Site map') + ' ↗', v.MapUrl, true));
            if (acts.firstChild) wh.appendChild(acts);
        }
        b.appendChild(wh);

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
            b.appendChild(fc);
        }

        var links = (p.Links || []).slice();
        if (e.Url) links.unshift({ Title: e.UrlName || 'Event website', Url: e.Url, Icon: 'fa-globe' });
        if (links.length) {
            var lc = el('div', 'evm-info-links');
            lc.appendChild(el('h3', 'evm-card-title', 'Links'));
            links.forEach(function (l) {
                var a = el('a', 'evm-status-row');
                a.href = l.Url; a.target = '_blank'; a.rel = 'noopener noreferrer';
                a.style.color = 'inherit'; a.style.textDecoration = 'none';
                a.setAttribute('aria-label', l.Title + ' (opens in a new tab)');
                var t = el('span', '');
                t.appendChild(icon(l.Icon || 'fa-link'));
                t.appendChild(document.createTextNode(' ' + l.Title));
                a.appendChild(t);
                a.appendChild(icon('fa-arrow-up-right-from-square'));
                lc.appendChild(a);
            });
            b.appendChild(lc);
        }

        var hc = el('div', 'evm-info-host');
        hc.appendChild(el('h3', 'evm-card-title', 'Hosted by'));
        var hp = el('p', '');
        if (e.Kingdom && e.Kingdom.Name) { hp.appendChild(link('', e.Kingdom.Name, S.uir + 'Kingdom/profile/' + e.Kingdom.Id)); hp.appendChild(document.createTextNode(' (kingdom)')); }
        if (e.Park && e.Park.Name) {
            if (hp.firstChild) hp.appendChild(document.createTextNode(' · '));
            hp.appendChild(link('', e.Park.Name, S.uir + 'Park/profile/' + e.Park.Id));
            hp.appendChild(document.createTextNode(' (park)'));
        }
        if (hp.firstChild) { hc.appendChild(hp); b.appendChild(hc); }

        var ac = el('div', 'evm-sheet-actions');
        var sh = btn('evm-btn', ' Share event', 'share');
        sh.insertBefore(icon('fa-share-nodes'), sh.firstChild);
        ac.appendChild(sh);
        ac.appendChild(link('evm-btn', 'Open full event page', S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId));
        b.appendChild(ac);
    }

    // ---- render + route

    var RENDERERS = { today: renderToday, agenda: renderAgenda, feast: renderFeast, people: renderPeople, info: renderInfo };

    function render(which) {
        if (!S.payload) return;
        var list = !which || which === 'all' ? TABS : Array.isArray(which) ? which : [which];
        var y = root.pageYOffset;
        var active = document.activeElement, activeId = active && active.id;
        var caret = active && active.selectionStart;
        renderAppBar();
        list.forEach(function (t) { RENDERERS[t](); });
        if (activeId) {
            var again = $(activeId);
            if (again && again !== active) { again.focus(); try { again.setSelectionRange(caret, caret); } catch (e) { /* not text */ } }
        }
        if (list.length) root.scrollTo(0, y);
        refreshStatusLine();
        if (S.sheet && S.sheet.kind === 'item') refreshSheet();
    }

    function route(opts) {
        opts = opts || {};
        var h = parseHash(root.location.hash);
        var raw = root.location.hash.replace(/^#/, '').toLowerCase();
        if (raw === '' || raw === 'me' || TABS.indexOf(raw.split('/')[0]) < 0) {
            try { root.history.replaceState(null, '', '#' + h.tab + (h.sub ? '/' + h.sub : '')); } catch (e) { /* ignore */ }
        }
        var changed = S.tab !== h.tab || S.lastTab === null;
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
        if (changed || h.tab === 'people') RENDERERS[h.tab]();
        if (changed) {
            var heading = $('evm-h-' + h.tab);
            if (S.lastTab !== null && heading) { try { heading.focus({ preventScroll: true }); } catch (e) { heading.focus(); } }
            root.scrollTo(0, S.scroll[h.tab] || 0);
        }
        S.lastTab = h.tab;
        var jump = $('evm-jump-now');
        if (jump && h.tab !== 'agenda') jump.hidden = true;
        else if (h.tab === 'agenda') watchNowRule();
        if (h.item) {
            var it = findItem(h.item);
            if (it) { S.sheetPushed = S.sheetPushed || !!opts.pushed; showItemSheet(it); }
            else { try { root.history.replaceState(null, '', '#' + h.tab); } catch (e) { /* ignore */ } closeSheetDom(); }
        } else if (S.sheet && S.sheet.kind === 'item') closeSheetDom();
    }

    // ---- sheet

    function sheetRoot() { return $('evm-sheet'); }

    function closeSheetDom() {
        var s = sheetRoot();
        if (!s || !S.sheet) return;
        var opener = S.sheet.opener;
        S.sheet = null;
        S.sheetPushed = false;
        clear(s);
        s.hidden = true;
        if (opener && document.contains(opener)) { try { opener.focus(); } catch (e) { /* ignore */ } }
        else if (S.openerId) {
            var again = document.querySelector('.evm-item[data-id="' + S.openerId + '"] .evm-item-open');
            if (again) again.focus();
        }
    }

    function closeSheet() {
        if (!S.sheet) return;
        if (S.sheet.kind === 'item' && /\/item-\d+/.test(root.location.hash)) {
            if (S.sheetPushed) { root.history.back(); return; }
            try { root.history.replaceState(null, '', '#' + S.tab); } catch (e) { /* ignore */ }
        }
        closeSheetDom();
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
        var close = btn('evm-sheet-close', '', 'sheet-close');
        close.setAttribute('aria-label', 'Close');
        close.appendChild(icon('fa-xmark'));
        panel.appendChild(close);
        build(panel);
        s.appendChild(bd);
        s.appendChild(panel);
        S.sheet = { kind: kind, id: id, opener: opener, panel: panel };
        var t = $(labelId);
        if (t) { t.tabIndex = -1; t.focus(); }
        return panel;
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
        var row = rowOf(it);
        var p = openShell('item', +it.EventScheduleId, 'evm-sheet-title', function (panel) {
            var cats = el('div', '');
            [it.Category, it.SecondaryCategory].filter(Boolean).forEach(function (c) {
                var bd = el('span', 'evm-badge');
                catStyle(bd, c);
                bd.appendChild(icon(catIcon(c)));
                bd.appendChild(document.createTextNode(' ' + c));
                cats.appendChild(bd); cats.appendChild(document.createTextNode(' '));
            });
            panel.appendChild(cats);
            var h = el('h2', 'evm-section-title', it.Title);
            h.id = 'evm-sheet-title';
            panel.appendChild(h);
            if (row) {
                var when = el('p', '');
                when.appendChild(icon('fa-clock'));
                when.appendChild(document.createTextNode(' ' + dateShort(row.start.day) + ' · ' + row.span));
                panel.appendChild(when);
            }
            if (it.Location) {
                var lp = el('p', '');
                lp.appendChild(icon('fa-location-dot'));
                lp.appendChild(document.createTextNode(' ' + it.Location));
                panel.appendChild(lp);
            }
            if ((it.Leads || []).length) {
                var ld = el('p', '');
                ld.appendChild(icon('fa-user'));
                ld.appendChild(document.createTextNode(' Led by '));
                it.Leads.forEach(function (l, i) {
                    if (i) ld.appendChild(document.createTextNode(', '));
                    ld.appendChild(link('', l.Persona, profileUrl(l.MundaneId)));
                });
                panel.appendChild(ld);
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
            var acts = el('div', 'evm-sheet-actions');
            var pinned = S.pins.indexOf(+it.EventScheduleId) >= 0;
            var pb = btn('evm-btn', pinned ? ' Pinned' : ' Pin', 'pin', { id: it.EventScheduleId });
            pb.insertBefore(icon(pinned ? 'fa-star' : 'fa-regular fa-star'), pb.firstChild);
            pb.setAttribute('aria-pressed', pinned ? 'true' : 'false');
            pb.setAttribute('aria-label', 'Pin ' + it.Title);
            acts.appendChild(pb);
            var cb = btn('evm-btn', ' Add to calendar', 'ics-item', { id: it.EventScheduleId });
            cb.insertBefore(icon('fa-calendar-plus'), cb.firstChild);
            acts.appendChild(cb);
            var sh = btn('evm-btn', ' Share', 'share', { id: it.EventScheduleId });
            sh.insertBefore(icon('fa-share-nodes'), sh.firstChild);
            acts.appendChild(sh);
            panel.appendChild(acts);
        });
        if (p && keepOpener) S.sheet.opener = keepOpener;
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

    function menuSheet() {
        var e = ev(), me = S.payload.Me;
        var items = [
            ['fa-share-nodes', 'Share event', function () { closeSheetDom(); share(); }],
            ['fa-calendar-plus', 'Add event to calendar', function () { closeSheetDom(); downloadEventIcs(); }],
            ['fa-rotate', 'Refresh', function () { closeSheetDom(); poll(true); }]
        ];
        var others = S.payload.Others || [];
        if (others.length) items.splice(2, 0, ['fa-right-left', 'Switch event', function () { switchSheet(); }]);
        items.push(['fa-arrow-up-right-from-square', 'Open full event page', S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId]);
        if (me && me.CanManage) items.push(['fa-gear', 'Manage event', S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId]);
        items.push(['fa-xmark', 'Exit Event Mode', S.uir + 'Event/detail/' + e.EventId + '/' + e.DetailId]);
        openShell('menu', 0, 'evm-menu-title', function (panel) {
            var h = el('h2', 'evm-section-title', 'Menu');
            h.id = 'evm-menu-title';
            panel.appendChild(h);
            items.forEach(function (m) {
                var node;
                if (typeof m[2] === 'string') node = link('evm-btn', ' ' + m[1], m[2]);
                else { node = btn('evm-btn', ' ' + m[1]); node.addEventListener('click', m[2]); }
                node.insertBefore(icon(m[0]), node.firstChild);
                node.style.display = 'flex'; node.style.marginBottom = '8px'; node.style.justifyContent = 'flex-start';
                panel.appendChild(node);
            });
        });
    }

    function switchSheet() {
        openShell('menu', 0, 'evm-switch-title', function (panel) {
            var h = el('h2', 'evm-section-title', 'Switch event');
            h.id = 'evm-switch-title';
            panel.appendChild(h);
            (S.payload.Others || []).forEach(function (o) {
                var a = el('a', 'evm-person');
                a.href = S.uir + 'EventMode/index/' + o.EventId + '/' + o.DetailId;
                var t = el('span', '');
                t.style.flex = '1 1 auto';
                t.appendChild(el('span', 'evm-person-name', o.Name));
                var s = EB.parseNaive(o.Start);
                t.appendChild(el('span', 'evm-person-meta', (s ? dateShort(s.day) : '') + ' · ' + (o.Reason === 'signed_in' ? 'signed in' : 'RSVP\u2019d')));
                a.appendChild(t);
                panel.appendChild(a);
            });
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
        sset('l', 'evm:pins:' + detailKey(), S.pins);
        if (first) toast('Pinned on this phone.');
        document.querySelectorAll('[data-act="pin"][data-id="' + id + '"]').forEach(function (b) {
            var on = S.pins.indexOf(id) >= 0;
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            var ic = b.querySelector('i');
            if (ic) ic.className = (on ? 'fa-solid' : 'fa-regular') + ' fa-star';
        });
        render(['today']);
        if (S.pinned) renderAgendaList();
    }

    // ---- RSVP

    function setRsvp(status) {
        var me = S.payload.Me;
        if (!me || S.offline || S.auth) return;
        var prev = me.Rsvp || '', prevCounts = { g: S.payload.Counts.Going, i: S.payload.Counts.Interested };
        if (prev === status) return;
        me.Rsvp = status;
        render(['today']);
        var fd = new root.FormData();
        fd.append('EventCalendarDetailId', String(ev().DetailId));
        if (status) fd.append('Status', status);
        var url = S.uir + 'EventRsvpAjax/' + (status ? 'set' : 'withdraw');
        function revert() {
            me.Rsvp = prev;
            S.payload.Counts.Going = prevCounts.g; S.payload.Counts.Interested = prevCounts.i;
            render(['today']);
            toast('Couldn\u2019t save your RSVP. Try again.');
        }
        root.fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (t) {
                var j;
                try { j = JSON.parse(t); } catch (e) { j = null; }
                if (!j) { goAuth(); revert(); return; }
                if (j.status === 5) { goAuth(); revert(); return; }
                if (j.status !== 0) { revert(); return; }
                if (typeof j.going_count === 'number') S.payload.Counts.Going = j.going_count;
                if (typeof j.interested_count === 'number') S.payload.Counts.Interested = j.interested_count;
                me.Rsvp = j.my_status || '';
                render(['today']);
            })
            .catch(revert);
    }

    function goAuth() {
        S.auth = true;
        clearTimeout(S.pollTimer);
        refreshStatusLine();
    }

    // ---- polling

    function schedulePoll() {
        clearTimeout(S.pollTimer);
        if (S.auth) return;
        var d = pollDelay(state(), S.failures);
        if (d === null) return;
        S.pollTimer = setTimeout(function () { poll(false); }, d);
    }

    function poll(manual) {
        clearTimeout(S.pollTimer);
        if (S.auth) return;
        if (!manual && !shouldPoll(state(), document.visibilityState === 'visible')) { schedulePoll(); return; }
        if (root.navigator && root.navigator.onLine === false) { S.offline = true; refreshStatusLine(); render(['today']); schedulePoll(); return; }
        if (manual) { S.refreshing = true; S.errored = false; refreshStatusLine(); }
        var e = ev();
        var url = S.uir + 'EventModeAjax/snapshot/' + e.EventId + '/' + e.DetailId + '&rev=' + encodeURIComponent(S.payload.Rev || '');
        root.fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (t) {
                var j;
                try { j = JSON.parse(t); } catch (x) { j = null; }
                S.refreshing = false;
                if (!j || j.status === 5) { goAuth(); return; }
                if (j.status !== 0) throw new Error('status ' + j.status);
                var wasOffline = S.offline;
                S.failures = 0; S.errored = false; S.offline = false; S.lastOk = Date.now();
                var changed = j.Full || j.Rev !== S.payload.Rev || wasOffline || manual;
                var merged = Core.mergeSnapshot(S.payload, j);
                if (j.Rev && merged) merged.Rev = j.Rev;
                if (changed) { S.payload = merged; render('all'); } else refreshStatusLine();
                sset('l', 'evm:snap:' + detailKey(), { at: S.lastOk, payload: S.payload });
                schedulePoll();
            })
            .catch(function () {
                S.refreshing = false;
                S.failures++;
                if (root.navigator && root.navigator.onLine === false) S.offline = true; else S.errored = true;
                refreshStatusLine();
                render(['today']);
                schedulePoll();
            });
    }

    // ---- tick

    function tick() {
        if (!S.payload) return;
        var key = nowN() + state();
        renderAppBar();
        refreshStatusLine();
        if (key !== S.tickKey) {
            S.tickKey = key;
            if (S.tab === 'today') renderToday();
            if (S.tab === 'agenda') renderAgendaList();
        }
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
            var h = el('h2', 'evm-section-title', 'Share event');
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
            case 'open': openSheet(id, t); break;
            case 'sheet-close': closeSheet(); break;
            case 'pin': togglePin(id); break;
            case 'rsvp': setRsvp(t.getAttribute('data-status')); break;
            case 'retry': S.errored = false; poll(true); break;
            case 'goto': root.location.hash = '#' + (t.getAttribute('data-tab') || 'today'); break;
            case 'mine': S.mine = true; S.cats = []; S.pinned = false; saveFilters(); root.location.hash = '#agenda'; renderAgenda(); break;
            case 'day': S.day = t.getAttribute('data-day'); saveFilters(); renderAgenda(); break;
            case 'cat': {
                var c = t.getAttribute('data-cat');
                if (!c) { S.cats = []; S.mine = false; }
                else { var i = S.cats.indexOf(c); if (i >= 0) S.cats.splice(i, 1); else S.cats.push(c); }
                saveFilters(); renderAgenda(); break;
            }
            case 'mine-toggle': S.mine = !S.mine; saveFilters(); renderAgenda(); break;
            case 'search-toggle':
                S.searchOpen = !S.searchOpen;
                if (!S.searchOpen) S.q = '';
                saveFilters(); renderAgenda();
                if (S.searchOpen && $('evm-search-q')) $('evm-search-q').focus();
                break;
            case 'search-clear': S.q = ''; saveFilters(); renderAgenda(); break;
            case 'pinned-toggle': S.pinned = !S.pinned; saveFilters(); renderAgenda(); break;
            case 'filters-clear': S.cats = []; S.mine = false; S.pinned = false; saveFilters(); renderAgenda(); break;
            case 'jump-now': jumpToNow(); break;
            case 'meal-open': S.mealOpen[id] = true; renderFeast(); break;
            case 'menu-more': S.mealOpen['m' + id] = !S.mealOpen['m' + id]; renderFeast(); break;
            case 'people-sub':
                root.location.hash = t.getAttribute('data-sub') === 'staff' ? '#people/staff' : '#people';
                break;
            case 'people-mode': S.peopleMode = t.getAttribute('data-mode'); renderPeople(); break;
            case 'people-clear': S.peopleQ = ''; S.peopleMode = 'all'; renderPeople(); break;
            case 'letter': { var ln = $('evm-letter-' + t.getAttribute('data-letter')); if (ln) ln.scrollIntoView(); break; }
            case 'about-toggle': S.aboutOpen = !S.aboutOpen; renderInfo(); break;
            case 'ics-event': downloadEventIcs(); break;
            case 'ics-item': downloadItemIcs(id); break;
            case 'share': share(id); break;
            default: break;
        }
    }

    function onInput(e) {
        if (e.target.id === 'evm-search-q') { S.q = e.target.value; saveFilters(); renderAgendaList(); }
        else if (e.target.id === 'evm-people-q') { S.peopleQ = e.target.value; renderPeopleList(); }
    }

    function bind() {
        document.addEventListener('click', onClick);
        document.addEventListener('input', onInput);
        document.addEventListener('keydown', trapKeys);
        root.addEventListener('hashchange', function () { route(); });
        root.addEventListener('popstate', function () { route(); });
        root.addEventListener('online', function () { S.offline = false; poll(true); });
        root.addEventListener('offline', function () { S.offline = true; refreshStatusLine(); render(['today']); });
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { tick(); poll(false); } });
        var bar = document.querySelector('.evm-tabbar');
        if (bar) bar.addEventListener('click', function (e) {
            var a = e.target.closest && e.target.closest('.evm-tab');
            if (a && a.getAttribute('aria-current') === 'page') { e.preventDefault(); root.scrollTo(0, 0); }
        });
        var menu = document.querySelector('.evm-appbar-menu');
        if (menu) {
            menu.setAttribute('aria-haspopup', 'menu');
            menu.addEventListener('click', function (e) { e.preventDefault(); menuSheet(); });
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
        if (!payload) {
            // Fall back to the last good snapshot, if any, using the id in the URL.
            var m = /EventMode\/index\/\d+\/(\d+)/.exec(root.location.href);
            var snap = m ? sget('l', 'evm:snap:' + m[1]) : null;
            payload = snap && snap.payload;
        }
        if (!payload || !Core || !EB) return;
        S.payload = payload;
        S.pins = (sget('l', 'evm:pins:' + detailKey()) || []).map(Number);
        loadFilters();
        S.lastOk = Date.now();
        sset('l', 'evm:snap:' + detailKey(), { at: S.lastOk, payload: payload });
        S.offline = !!(root.navigator && root.navigator.onLine === false);
        bind();
        var h = root.location.hash;
        if (!h || parseHash(h).tab === 'today' && h !== '#today') {
            try { root.history.replaceState(null, '', '#' + parseHash(h).tab); } catch (e) { /* ignore */ }
        }
        render('all');
        route();
        S.tickTimer = setInterval(tick, 60000);
        schedulePoll();
        if (/[?&]welcome=1/.test(root.location.search + root.location.href)) {
            var me = payload.Me;
            toast('You\u2019re signed in as ' + ((me && me.ClassName) || 'a player') + '. Welcome to ' + payload.Event.Name + '!');
            try { root.history.replaceState(null, '', root.location.href.replace(/([?&])welcome=1(&|$)/, function (x, a, b) { return b ? a : ''; }).replace(/[?&]$/, '')); } catch (e) { /* ignore */ }
        }
    }

    var api = { init: init, render: render, _state: S, _pure: pure };
    root.EvmApp = api;
    document.addEventListener('DOMContentLoaded', init);
    if (typeof module === 'object' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : this);
