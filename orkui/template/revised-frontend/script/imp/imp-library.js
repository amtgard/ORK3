/*
 * IMP photo library page (Imp_index.tpl).
 *
 * Search + filters -> ImpAjax/search, a thumbnail grid paged by "Load more",
 * and an inline detail panel (ImpAjax/photo) that opens under the clicked
 * tile's row. The panel carries Make a post, Make a flyer, Edit, Request share up, Report,
 * the Press block (imp-press-library.js: Press Use and Add to press kit, when loaded),
 * and for managers of one of the photo's placements (and ORK admins) Correct
 * credit and Take down (optionally on behalf of someone outside the ORK), each
 * as an inline form. Officers who only see a photo from below get Report; the uploader of a
 * photo no other group was given can remove it. "My reports" under the filters
 * (a[data-imp-page="reports"]) opens #imp-myreports in place and lists
 * ImpAjax/myreports; the sub-nav's "Browse" closes it.
 *
 * The address keeps the search, filters, album and open photo, so a link can
 * be shared, Back closes a photo or an album, and coming back from a studio
 * finds the same results. Albums show above the grid until something is
 * searched or filtered. Select turns the tiles into checkboxes with a bar of
 * bulk actions (ImpAjax/bulk).
 *
 * Reads window.ImpConfig {uir, csrf, scope, scopeName, role, isAdmin, releaseUrl,
 * uploadUrl, studioUrl, libraryUrl, downloadUrl, reportsOpen}. Needs ImpCore, ImpApi, ImpTags, ImpPeople and
 * revised.js (escHtml, acKeyNav, tnPositionAcFixed).
 */
(function () {
    'use strict';

    var C = window.ImpConfig;
    var grid = document.getElementById('imp-grid');
    if (!C || !grid || !window.ImpApi || !window.ImpTags || !window.ImpPeople) return;
    window.ImpApi.configure(C);
    var Api = window.ImpApi;

    var PER = 48;
    var NO_MINORS = 'Photos may never show anyone under 18.';
    var EMPTY = 'No photos yet. Upload the first one, or ask another group to share theirs up.';
    var TAKEDOWN_WARNING = "This removes the photo for every group. Downloads already made can't be recalled.";
    // [value, label, hides the photo at once]
    var REASONS = [
        ['no_consent', "A person in it didn't agree to its use", true],
        ['photographer', "The photographer didn't give permission", true],
        ['minor', 'Someone in it is under 18', true],
        ['inappropriate', "It's inappropriate", false],
        ['other', 'Something else', false]
    ];

    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function reasonLabel(v) {
        for (var i = 0; i < REASONS.length; i++) if (REASONS[i][0] === v) return REASONS[i][1];
        return v;
    }
    /** 'YYYY-MM-DD hh:mm:ss' -> 'Dec 7, 2026' */
    function niceDate(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(s || ''));
        if (!m) return '';
        var d = new Date(+m[1], +m[2] - 1, +m[3]);
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }
    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }

    var els = {
        q: $('imp-q'),
        tags: $('imp-filter-tags'),
        people: $('imp-filter-people'),
        mine: $('imp-filter-mine'),
        press: $('imp-filter-press'),
        count: $('imp-count'),
        clear: $('imp-clear'),
        error: $('imp-lib-error'),
        status: $('imp-lib-status'),
        empty: $('imp-empty'),
        more: $('imp-more'),
        moreBtn: $('imp-more-btn'),
        reports: $('imp-myreports'),
        lib: document.querySelector('.imp-lib'),
        reportsBody: $('imp-myreports-body'),
        filtersBtn: $('imp-filters-toggle'),
        filtersN: $('imp-filters-n'),
        sort: $('imp-sort'),
        albums: $('imp-albums'),
        albumsAll: $('imp-albums-all'),
        albumsList: $('imp-albums-list'),
        albumHead: $('imp-album-head'),
        select: $('imp-select'),
        selbar: $('imp-selbar')
    };

    if (els.filtersBtn) {
        els.filtersBtn.addEventListener('click', function () {
            var open = els.filtersBtn.getAttribute('aria-expanded') !== 'true';
            els.filtersBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    var state = { q: '', tags: [], players: [], credit: '', level: '', shape: '', sort: '', mine: false, press: false, album: 0, event: 0, page: 1, total: 0 };
    var searchSeq = 0;

    function show(el, html) {
        if (!el) return;
        if (html) { el.innerHTML = html; el.hidden = false; } else { el.innerHTML = ''; el.hidden = true; }
    }
    function say(el, icon, text) {
        show(el, text ? '<i class="fas ' + icon + '" aria-hidden="true"></i><span>' + esc(text) + '</span>' : '');
    }

    // -------------------------------------------------------------------
    // Search
    // -------------------------------------------------------------------

    function filtersActive() {
        return !!(state.q || state.tags.length || state.players.length || state.credit || state.level || state.shape || state.mine || state.press);
    }

    // -------------------------------------------------------------------
    // The address: search, filters, album and open photo
    // -------------------------------------------------------------------

    var WORDS = { credit: ['required', 'optional'], level: ['amtgard', 'kingdom', 'park'], shape: ['landscape', 'portrait', 'square'], sort: ['oldest', 'title'] };

    function readUrl() {
        var u = new URLSearchParams(window.location.search);
        var out = {
            q: (u.get('q') || '').trim(),
            tags: (u.get('tags') || '').split(',').filter(Boolean),
            // Names come back with the first search.
            players: (u.get('players') || '').split(',').filter(function (x) { return /^[1-9]\d*$/.test(x); }).map(function (x) { return { Id: +x, Name: '…' }; }),
            mine: u.get('mine') === '1',
            press: u.get('press') === '1',
            album: parseInt(u.get('album') || '0', 10) || 0,
            event: parseInt(u.get('event') || '0', 10) || 0,
            photo: parseInt(u.get('photo') || '0', 10) || 0
        };
        Object.keys(WORDS).forEach(function (k) {
            var v = u.get(k) || '';
            out[k] = WORDS[k].indexOf(v) === -1 ? '' : v;
        });
        return out;
    }

    function urlFor(photoId) {
        var url = C.libraryUrl;
        ['q', 'credit', 'level', 'shape', 'sort'].forEach(function (k) { if (state[k]) url += '&' + k + '=' + encodeURIComponent(state[k]); });
        if (state.tags.length) url += '&tags=' + encodeURIComponent(state.tags.join(','));
        if (state.players.length) url += '&players=' + state.players.map(function (x) { return x.Id; }).join(',');
        ['mine', 'press'].forEach(function (k) { if (state[k]) url += '&' + k + '=1'; });
        ['album', 'event'].forEach(function (k) { if (state[k]) url += '&' + k + '=' + state[k]; });
        return url + (photoId ? '&photo=' + photoId : '');
    }

    /** push: a step Back should undo (an album, a photo); else the current entry is rewritten. */
    function setUrl(photoId, push) {
        try {
            window.history[push ? 'pushState' : 'replaceState']({ imp: push ? 'pushed' : (window.history.state || {}).imp || '' }, '', urlFor(photoId));
        } catch (e) { /* the page works without it */ }
    }

    /** Copy an address into the state and every control on the page. */
    function applyUrl(u) {
        Object.keys(u).forEach(function (k) { if (k !== 'photo') state[k] = u[k]; });
        els.q.value = u.q;
        tagFilter.set(u.tags);
        state.tags = tagFilter.get();
        peopleFilter.set(u.players);
        els.mine.checked = u.mine;
        if (els.press) els.press.checked = u.press;
        els.sort.value = u.sort;
        ['credit', 'level', 'shape'].forEach(function (k) {
            document.querySelectorAll('input[name="imp-' + k + '"]').forEach(function (r) { r.checked = r.value === u[k]; });
        });
    }

    window.addEventListener('popstate', function () {
        var u = readUrl();
        var was = urlFor(0);
        applyUrl(u);
        if (urlFor(0) !== was) {
            search(false, true).then(function () { if (u.photo) openPanel(tileFor(u.photo), u.photo, true); });
        } else if (!u.photo) {
            closePanel(true);
        } else if (u.photo !== panelId) {
            openPanel(tileFor(u.photo), u.photo, true);
        }
    });

    function tileFor(id) { return grid.querySelector('.imp-tile[data-id="' + id + '"]'); }

    function radioValue(name) {
        var r = document.querySelector('input[name="' + name + '"]:checked');
        return r ? r.value : '';
    }

    function tileCount() { return grid.querySelectorAll('.imp-tile').length; }

    function renderMeta() {
        var n = tileCount();
        els.count.textContent = state.total === 0 ? ''
            : (n < state.total ? 'Showing ' + n + ' of ' + plural(state.total, 'photo', 'photos') : plural(state.total, 'photo', 'photos'));
        els.clear.hidden = !filtersActive();
        var nf = state.tags.length + state.players.length + (state.credit ? 1 : 0) + (state.level ? 1 : 0) + (state.shape ? 1 : 0) + (state.mine ? 1 : 0) + (state.press ? 1 : 0);
        if (els.filtersN) els.filtersN.textContent = nf ? String(nf) : '';
        els.more.hidden = n >= state.total;
        if (state.total === 0) {
            if (filtersActive()) {
                show(els.empty, '<i class="fas fa-filter" aria-hidden="true"></i><p>No photos match' + (state.q ? ' “' + esc(state.q) + '”.' : ' these filters.') + '</p>'
                    + '<button type="button" class="imp-btn imp-btn-secondary" data-act="clear">Clear filters</button>');
            } else if (state.album || state.event) {
                show(els.empty, '<i class="fas fa-images" aria-hidden="true"></i><p>There are no photos here that ' + esc(C.scopeName) + ' can see.</p>');
            } else {
                show(els.empty, '<i class="fas fa-images" aria-hidden="true"></i><p>' + esc(EMPTY) + '</p>'
                    + '<a class="imp-btn imp-btn-primary" href="' + esc(C.uploadUrl) + '"><i class="fas fa-upload" aria-hidden="true"></i>Upload a photo</a>');
            }
        } else {
            show(els.empty, '');
        }
    }

    function tile(p) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'imp-tile';
        b.setAttribute('data-id', p.id);
        b.setAttribute('aria-expanded', 'false');
        b.setAttribute('aria-controls', 'imp-panel');
        b.innerHTML = '<img class="imp-tile-img" loading="lazy" decoding="async" alt="" src="' + esc(p.thumb) + '">'
            + '<span class="imp-tile-cap"><span class="imp-tile-title">' + esc(p.title) + '</span>'
            + '<span class="imp-tile-credit">Photo: ' + esc(p.credit) + '</span></span>';
        dressTile(b);
        return b;
    }

    function skeleton() {
        var html = '';
        for (var i = 0; i < 8; i++) html += '<div class="imp-skel" aria-hidden="true"></div>';
        grid.innerHTML = html;
    }

    /** keepUrl: the address is already right (first load, Back). */
    function search(append, keepUrl) {
        var mine = ++searchSeq;
        var page = append ? state.page + 1 : 1;
        say(els.error, '', '');
        if (append) {
            els.moreBtn.disabled = true;
            els.moreBtn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i>Loading&hellip;';
        } else {
            closePanel(false);
            if (!keepUrl) setUrl(0, false);
            renderAlbums();
            if (!tileCount()) skeleton();
            grid.setAttribute('aria-busy', 'true');
        }
        return Api.post('search', {
            scope: C.scope,
            q: state.q,
            tags: state.tags,
            players: state.players.map(function (x) { return x.Id; }),
            credit: state.credit,
            level: state.level,
            mine: state.mine,
            press: state.press,
            shape: state.shape,
            sort: state.sort,
            album: state.album,
            event: state.event,
            page: page,
            per: PER
        }).then(function (d) {
            if (mine !== searchSeq) return;
            if (state.players.length) { peopleFilter.set(d.players); state.players = peopleFilter.get(); }
            state.page = d.page;
            state.total = d.total;
            if (!append) grid.innerHTML = '';
            var frag = document.createDocumentFragment();
            (d.photos || []).forEach(function (p) { frag.appendChild(tile(p)); });
            grid.appendChild(frag);
            renderMeta();
            keepPicked();
        }, function (e) {
            if (mine !== searchSeq) return;
            if (!append) grid.innerHTML = '';
            say(els.error, 'fa-circle-exclamation', e.message);
            els.more.hidden = true;
        }).then(function () {
            if (mine !== searchSeq) return;
            grid.removeAttribute('aria-busy');
            els.moreBtn.disabled = false;
            els.moreBtn.textContent = 'Load more';
        });
    }

    var qTimer = null;
    els.q.addEventListener('input', function () {
        clearTimeout(qTimer);
        qTimer = setTimeout(function () {
            var v = els.q.value.trim();
            if (v === state.q) return;
            state.q = v;
            search(false);
        }, 300);
    });
    els.q.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(qTimer);
            state.q = els.q.value.trim();
            search(false);
        }
    });

    var tagFilter = window.ImpTags.attach(els.tags, {
        allowCreate: false,
        onChange: function (list) { state.tags = list; search(false); }
    });

    var peopleFilter = window.ImpPeople.attach(els.people, {
        scope: C.scope,
        onChange: function (list) { state.players = list; search(false); }
    });

    els.sort.addEventListener('change', function () { state.sort = els.sort.value; search(false); });
    document.querySelectorAll('input[name="imp-credit"], input[name="imp-level"], input[name="imp-shape"]').forEach(function (r) {
        r.addEventListener('change', function () {
            state.credit = radioValue('imp-credit');
            state.level = radioValue('imp-level');
            state.shape = radioValue('imp-shape');
            search(false);
        });
    });
    els.mine.addEventListener('change', function () { state.mine = els.mine.checked; search(false); });
    if (els.press) {
        els.press.addEventListener('change', function () { state.press = els.press.checked; search(false); });
    }

    function clearFilters() {
        var keep = { album: state.album, event: state.event, sort: state.sort };
        applyUrl({ q: '', tags: [], players: [], credit: '', level: '', shape: '', mine: false, press: false, album: keep.album, event: keep.event, sort: keep.sort });
        search(false);
    }
    els.clear.addEventListener('click', clearFilters);
    els.empty.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('[data-act="clear"]')) clearFilters();
    });
    els.moreBtn.addEventListener('click', function () { search(true); });

    // -------------------------------------------------------------------
    // Albums: a strip above the unfiltered library, a heading inside one
    // -------------------------------------------------------------------

    var ALBUMS_SHOWN = 6;
    var albums = null;        // ImpAjax/albums rows; null until loaded

    function loadAlbums() {
        return Api.post('albums', { scope: C.scope }).then(function (d) {
            albums = d.albums || [];
            renderAlbums();
        }, function () { /* the library works without the strip */ });
    }

    /** What the open album or event is: {name, date, one: the album row or null}. */
    function openSet() {
        var in_ = (albums || []).filter(function (a) { return state.album ? a.AlbumId === state.album : a.EventId === state.event; });
        if (!in_.length) return { name: state.album ? 'Album' : 'Event photos', date: '', one: null };
        return { name: in_[0].Name, date: in_[0].Date, one: state.album || in_.length === 1 ? in_[0] : null };
    }

    function renderAlbums() {
        var inside = !!(state.album || state.event);
        els.albums.hidden = inside || filtersActive() || !albums || !albums.length;
        if (!els.albums.hidden) {
            var all = els.albumsAll.getAttribute('aria-expanded') === 'true';
            els.albumsAll.hidden = albums.length <= ALBUMS_SHOWN;
            els.albumsAll.textContent = all ? 'Show fewer' : 'Show all ' + albums.length;
            els.albumsList.innerHTML = (all ? albums : albums.slice(0, ALBUMS_SHOWN)).map(function (a) {
                return '<li><a class="imp-album" data-album="' + a.AlbumId + '" href="' + esc(C.libraryUrl + '&album=' + a.AlbumId) + '">'
                    + '<img alt="" loading="lazy" decoding="async" src="' + esc(a.Cover) + '">'
                    + '<span class="imp-album-text"><span class="imp-album-name">' + esc(a.Name) + '</span>'
                    + '<span class="imp-album-sub">' + (a.Date ? esc(niceDate(a.Date)) + ' &middot; ' : '') + plural(a.Count, 'photo', 'photos') + '</span></span></a></li>';
            }).join('');
        }
        els.albumHead.hidden = !inside;
        if (!inside) { els.albumHead.innerHTML = ''; return; }
        var set = openSet();
        els.albumHead.innerHTML = '<button type="button" class="imp-btn imp-btn-secondary" data-act="all"><i class="fas fa-arrow-left" aria-hidden="true"></i>All photos</button>'
            + '<h2 tabindex="-1">' + esc(set.name) + (set.date ? ' <span>' + esc(niceDate(set.date)) + '</span>' : '') + '</h2>'
            + (set.one && set.one.CanRename ? '<button type="button" class="imp-btn imp-btn-quiet" data-act="rename"><i class="fas fa-pen" aria-hidden="true"></i>Rename</button>' : '')
            + (set.one && set.one.OwnerToken === C.scope
                ? '<a class="imp-btn imp-btn-secondary" href="' + esc(C.uploadUrl + '&album=' + set.one.AlbumId) + '"><i class="fas fa-upload" aria-hidden="true"></i>Add photos</a>' : '');
    }

    /** Go into an album (0 = back to all photos); Back undoes it. */
    function openAlbum(id) {
        state.album = id;
        state.event = 0;
        setUrl(0, true);
        search(false, true);
        if (id) els.albumHead.querySelector('h2').focus({ preventScroll: true });
        else els.q.focus({ preventScroll: true });
    }

    els.albumsAll.addEventListener('click', function () {
        els.albumsAll.setAttribute('aria-expanded', els.albumsAll.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
        renderAlbums();
    });
    els.albumsList.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest('a[data-album]') : null;
        if (!a || !plainClick(e)) return;
        e.preventDefault();
        openAlbum(+a.getAttribute('data-album'));
    });
    els.albumHead.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-act]') : null;
        if (!b) return;
        var act = b.getAttribute('data-act');
        if (act === 'all') openAlbum(0);
        else if (act === 'cancel') renderAlbums();
        else if (act === 'rename') {
            var a = openSet().one;
            els.albumHead.innerHTML = '<form class="imp-album-rename"><label class="rp-sr-only" for="imp-album-newname">Album name</label>'
                + '<input class="imp-input" id="imp-album-newname" maxlength="120" value="' + esc(a.Name) + '">'
                + '<button type="submit" class="imp-btn imp-btn-save">Save</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button></form>';
            var input = $('imp-album-newname');
            window.ImpSave.watch(els.albumHead.querySelector('form'), els.albumHead.querySelector('[type="submit"]'));
            input.focus();
            input.select();
        }
    });
    els.albumHead.addEventListener('submit', function (e) {
        e.preventDefault();
        var a = openSet().one;
        var submit = els.albumHead.querySelector('[type="submit"]');
        window.ImpSave.saving(submit, true);
        Api.post('albumrename', { album_id: a.AlbumId, name: $('imp-album-newname').value }).then(function (d) {
            a.Name = d.name;
            say(els.error, '', '');
            return window.ImpSave.done(submit, 'Album name saved').then(function () { renderAlbums(); backTo(els.albumHead, 'rename'); });
        }, function (err) {
            window.ImpSave.saving(submit, false);
            say(els.error, 'fa-circle-exclamation', err.message);
        });
    });

    // -------------------------------------------------------------------
    // Select mode and its bar
    // -------------------------------------------------------------------

    var BULK_MAX = 100;       // Controller_ImpAjax::BULK_MAX
    var selecting = false;
    var picked = {};          // photo id -> true
    var lastPick = null;      // for shift-click ranges
    var barTags = null;       // ImpTags control in the bar's form

    function pickedIds() { return Object.keys(picked).map(Number); }

    function dressTile(t) {
        if (selecting) {
            t.removeAttribute('aria-expanded');
            t.setAttribute('aria-pressed', picked[t.getAttribute('data-id')] ? 'true' : 'false');
        } else {
            t.removeAttribute('aria-pressed');
            if (!t.hasAttribute('aria-expanded')) t.setAttribute('aria-expanded', 'false');
        }
    }

    /** After a new search, a photo no longer on screen is no longer selected. */
    function keepPicked() {
        if (!selecting) return;
        Object.keys(picked).forEach(function (id) { if (!tileFor(id)) delete picked[id]; });
        drawBar();
    }

    function setSelecting(on) {
        if (on && panel) closePhoto(false);
        selecting = on;
        picked = {};
        lastPick = null;
        els.select.setAttribute('aria-pressed', on ? 'true' : 'false');
        els.select.textContent = on ? 'Done' : 'Select';
        grid.classList.toggle('is-selecting', on);
        grid.querySelectorAll('.imp-tile').forEach(dressTile);
        drawBar();
    }

    function pickTile(t, range) {
        var tiles = Array.prototype.slice.call(grid.querySelectorAll('.imp-tile'));
        var on = !picked[t.getAttribute('data-id')];
        var from = range && lastPick ? tiles.indexOf(lastPick) : -1;
        var at = tiles.indexOf(t);
        (from === -1 ? [t] : tiles.slice(Math.min(from, at), Math.max(from, at) + 1)).forEach(function (x) {
            if (on) picked[x.getAttribute('data-id')] = true; else delete picked[x.getAttribute('data-id')];
            dressTile(x);
        });
        lastPick = t;
        drawBar();
    }

    function dropBarTags() { if (barTags) { barTags.destroy(); barTags = null; } }

    function drawBar(note, isError) {
        dropBarTags();
        els.selbar.hidden = !selecting;
        if (!selecting) { els.selbar.innerHTML = ''; return; }
        var n = pickedIds().length;
        var off = n === 0 || n > BULK_MAX ? ' disabled' : '';
        els.selbar.innerHTML = '<div class="imp-selbar-row"><strong role="status">' + (n ? n + ' selected' : 'Tap photos to select them') + '</strong>'
            + '<button type="button" class="imp-btn imp-btn-link" data-bulk="' + (n ? 'none' : 'every') + '">' + (n ? 'Clear' : 'Select all shown') + '</button>'
            + '<span class="imp-selbar-acts">'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-bulk="tags"' + off + '><i class="fas fa-tags" aria-hidden="true"></i>Add tags</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-bulk="album"' + off + '><i class="fas fa-images" aria-hidden="true"></i>Move to album</button>'
            + (C.scope === 'a' ? '' : '<button type="button" class="imp-btn imp-btn-secondary" data-bulk="share"' + off + '><i class="fas fa-arrow-up" aria-hidden="true"></i>Request share up</button>')
            + '<button type="button" class="imp-btn imp-btn-danger-quiet" data-bulk="remove"' + off + '><i class="fas fa-ban" aria-hidden="true"></i>Take down</button>'
            + '</span></div>'
            + (n > BULK_MAX ? '<p class="imp-hint">Pick ' + BULK_MAX + ' or fewer at a time.</p>' : '')
            + '<div class="imp-msg ' + (isError ? 'imp-msg-error' : 'imp-msg-ok') + '" data-bar-msg role="' + (isError ? 'alert' : 'status') + '" hidden></div><div data-bar-form></div>';
        if (note) say(els.selbar.querySelector('[data-bar-msg]'), isError ? 'fa-circle-exclamation' : 'fa-circle-check', note);
    }

    function barForm(title, body, button, danger) {
        dropBarTags();
        var slot = els.selbar.querySelector('[data-bar-form]');
        slot.innerHTML = '<form class="imp-inline-form" novalidate><h3>' + esc(title) + '</h3>' + body
            + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
            + '<div class="imp-form-actions"><button type="submit" class="imp-btn ' + (danger ? 'imp-btn-danger' : 'imp-btn-primary') + '">' + esc(button) + '</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-bulk="cancel">Cancel</button></div></form>';
        return slot.querySelector('form');
    }

    /** Send one bulk action, then say how many worked and why the rest did not. */
    function runBulk(form, fields, doneText) {
        var ids = pickedIds();
        fields.photo_ids = ids;
        busy(form.querySelector('[type="submit"]'), true, 'Working…');
        return Api.post('bulk', fields).then(function (d) {
            var left = d.failed || [];
            var why = [];
            left.forEach(function (f) { if (why.indexOf(f.error) === -1) why.push(f.error); });
            picked = {};
            left.forEach(function (f) { picked[f.id] = true; });
            loadAlbums();
            return search(false).then(function () {
                drawBar((d.done.length ? plural(d.done.length, 'photo', 'photos') + ' ' + doneText + '. ' : '')
                    + (left.length ? left.length + ' not changed and still selected: ' + why.slice(0, 3).join(' ') : ''), !!left.length);
            });
        }, function (err) {
            busy(form.querySelector('[type="submit"]'), false);
            formError(form, err.message);
        });
    }

    var bulkForms = {
        tags: function (n) {
            var form = barForm('Add tags to ' + n, '<label class="rp-sr-only" for="imp-bulk-tags">Tags to add</label><input type="text" id="imp-bulk-tags" placeholder="Type a tag, then Enter">', 'Add tags');
            barTags = window.ImpTags.attach($('imp-bulk-tags'), { allowCreate: true, max: window.ImpTags.MAX_PER_PHOTO });
            $('imp-bulk-tags').focus();
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var list = barTags.get();
                if (!list.length) { formError(form, 'Add at least one tag.'); return; }
                runBulk(form, { op: 'tags', Tags: list }, 'tagged');
            });
        },
        album: function (n) {
            var form = barForm('Move ' + n + ' to an album', '<div class="imp-field"><label class="rp-sr-only" for="imp-bulk-album">Album</label>'
                + '<select class="imp-input" id="imp-bulk-album"><option value="">Loading albums…</option></select></div>'
                + '<div class="imp-field" id="imp-bulk-new" hidden><label class="imp-label" for="imp-bulk-name">Album name</label><input class="imp-input" id="imp-bulk-name" maxlength="120"></div>', 'Move');
            var sel = $('imp-bulk-album');
            var events = [];
            Api.post('albumchoices', { scope: C.scope }).then(function (d) {
                events = d.events || [];
                function opt(v, name, date) { return '<option value="' + v + '">' + esc(name + (date ? ', ' + niceDate(date) : '')) + '</option>'; }
                sel.innerHTML = '<option value="">Choose an album</option>'
                    + (d.albums.length ? '<optgroup label="Albums">' + d.albums.map(function (a) { return opt('a' + a.AlbumId, a.Name, a.Date); }).join('') + '</optgroup>' : '')
                    + (events.length ? '<optgroup label="Recent events">' + events.map(function (x, i) { return opt('e' + i, x.Name, x.Date); }).join('') + '</optgroup>' : '')
                    + '<option value="new">New album…</option><option value="none">No album</option>';
            }, function (err) { formError(form, err.message); });
            sel.focus();
            sel.addEventListener('change', function () {
                $('imp-bulk-new').hidden = sel.value !== 'new';
                if (sel.value === 'new') $('imp-bulk-name').focus();
            });
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var v = sel.value;
                if (!v) { formError(form, 'Choose an album.'); return; }
                var find = v === 'none' ? Promise.resolve({ album_id: 0 }) : v.charAt(0) === 'a' ? Promise.resolve({ album_id: +v.slice(1) })
                    : Api.post('albumensure', v === 'new' ? { scope: C.scope, name: $('imp-bulk-name').value }
                        : { scope: C.scope, event_id: events[+v.slice(1)].EventId, detail_id: events[+v.slice(1)].DetailId });
                find.then(function (d) { return runBulk(form, { op: 'album', AlbumId: d.album_id }, d.album_id ? 'moved' : 'taken out of their album'); },
                    function (err) { formError(form, err.message); });
            });
        },
        share: function (n) {
            var form = barForm('Ask to share ' + n + '?', '<p class="imp-hint">An officer of the next group up reviews each one. The credit rule goes with every photo.</p>', 'Send requests');
            form.querySelector('[type="submit"]').focus();
            form.addEventListener('submit', function (e) { e.preventDefault(); runBulk(form, { op: 'share' }, 'sent for review'); });
        },
        remove: function (n) {
            var form = barForm('Take down ' + n + '?', '<fieldset><legend class="imp-label">Reason</legend>' + reasonRadios('imp-bulk-reason') + '</fieldset>'
                + '<div class="imp-field"><label class="imp-label" for="imp-bulk-note">Note <span class="imp-label-opt">(required for “Something else”)</span></label>'
                + '<textarea class="imp-textarea" id="imp-bulk-note" maxlength="500"></textarea></div>'
                + '<p class="imp-hint">This removes each photo for every group and can’t be undone. Downloads already made can’t be recalled.</p>', 'Take down ' + n, true);
            form.querySelector('input[type="radio"]').focus();
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var r = form.querySelector('input[name="imp-bulk-reason"]:checked');
                var note = $('imp-bulk-note').value.trim();
                if (!r) { formError(form, 'Choose a reason.'); return; }
                if (r.value === 'other' && !note) { formError(form, 'Say why the photos are coming down.'); return; }
                runBulk(form, { op: 'remove', reason: r.value, note: note }, 'taken down');
            });
        }
    };

    els.select.addEventListener('click', function () { setSelecting(!selecting); });
    els.selbar.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-bulk]') : null;
        if (!b) return;
        var act = b.getAttribute('data-bulk');
        if (act === 'every' || act === 'none') {
            picked = {};
            grid.querySelectorAll('.imp-tile').forEach(function (t) {
                if (act === 'every') picked[t.getAttribute('data-id')] = true;
                dressTile(t);
            });
            drawBar();
            els.selbar.querySelector('[data-bulk]').focus();
        } else if (act === 'cancel') {
            drawBar();
            els.selbar.querySelector('[data-bulk]').focus();
        } else {
            bulkForms[act](plural(pickedIds().length, 'photo', 'photos'));
        }
    });

    // -------------------------------------------------------------------
    // Detail panel
    // -------------------------------------------------------------------

    var panel = null;       // the panel element, while open
    var panelId = 0;        // photo id shown
    var panelTile = null;   // the tile it belongs to (null: opened by URL, not in the grid)
    var panelData = null;   // last ImpAjax/photo payload
    var editTags = null;    // ImpTags control inside the edit form
    var editPeople = null;  // ImpPeople control inside the edit form

    function dropEditTags() {
        if (editTags) { editTags.destroy(); editTags = null; }
        if (editPeople) { editPeople.destroy(); editPeople = null; }
    }

    /**
     * The last tile on `t`'s row, from the grid's resolved column count, so the
     * panel's own position (it forces a row break) never skews the answer.
     */
    function rowEnd(t) {
        var tiles = grid.querySelectorAll('.imp-tile');
        var cols = window.getComputedStyle(grid).gridTemplateColumns.split(' ').filter(Boolean).length || 1;
        var i = Array.prototype.indexOf.call(tiles, t);
        if (i < 0) return t;
        return tiles[Math.min(tiles.length - 1, Math.floor(i / cols) * cols + cols - 1)];
    }

    /**
     * Put the panel after its tile's row. Moving a node blurs whatever is focused
     * inside it (a phone rotating mid-report would drop the keyboard), so a
     * panel already in place is left alone, and a real move restores focus.
     */
    function place() {
        if (!panel) return;
        var inGrid = !!(panelTile && grid.contains(panelTile));
        var end = inGrid ? rowEnd(panelTile) : null;
        if (panel.parentNode === grid && (inGrid ? end.nextSibling === panel : grid.firstChild === panel)) return;
        var active = document.activeElement;
        var restore = active && panel.contains(active) ? active : null;
        if (panel.parentNode) panel.parentNode.removeChild(panel);
        if (inGrid) {
            end.parentNode.insertBefore(panel, end.nextSibling);
        } else {
            grid.insertBefore(panel, grid.firstChild);
        }
        if (restore && document.contains(restore)) restore.focus({ preventScroll: true });
    }

    function closePanel(restoreFocus) {
        if (!panel) return;
        dropEditTags();
        if (panel.parentNode) panel.parentNode.removeChild(panel);
        if (panelTile) {
            panelTile.setAttribute('aria-expanded', 'false');
            if (restoreFocus && grid.contains(panelTile)) panelTile.focus();
        }
        panel = null; panelId = 0; panelTile = null; panelData = null;
    }

    /** The viewer closed the photo: undo the step its opening added, so Back does not reopen it. */
    function closePhoto(restoreFocus) {
        if (!panel) return;
        var pushed = (window.history.state || {}).imp === 'pushed' && readUrl().photo === panelId;
        closePanel(restoreFocus);
        if (pushed) window.history.back();
        else setUrl(0, false);
    }

    /** keepUrl: the address already names the photo (first load, Back). */
    function openPanel(t, id, keepUrl) {
        if (panel && panelId === id) { closePhoto(true); return; }
        if (!keepUrl) setUrl(id, !panel);
        closePanel(false);
        panelId = id;
        panelTile = t;
        if (t) t.setAttribute('aria-expanded', 'true');
        panel = document.createElement('div');
        panel.className = 'imp-panel';
        panel.id = 'imp-panel';
        panel.setAttribute('role', 'region');
        panel.setAttribute('aria-label', 'Photo details');
        panel.innerHTML = '<p class="imp-muted" role="status">Loading photo&hellip;</p>';
        place();
        loadPanel(true);
    }

    function loadPanel(focusTitle) {
        var id = panelId;
        return Api.post('photo', { scope: C.scope, photo_id: id }).then(function (d) {
            if (!panel || panelId !== id) return;
            panelData = d;
            renderPanel();
            if (focusTitle) {
                var h = panel.querySelector('.imp-panel-title');
                if (h) h.focus({ preventScroll: true });
                panel.scrollIntoView({ block: 'nearest', behavior: reducedMotion() ? 'auto' : 'smooth' });
            }
        }, function (e) {
            if (!panel || panelId !== id) return;
            panel.innerHTML = closeBtn() + '<div class="imp-msg imp-msg-error" role="alert">'
                + '<i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>' + esc(e.message) + '</span></div>';
        });
    }

    function reducedMotion() {
        return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    }

    function closeBtn() {
        return '<button type="button" class="imp-panel-close" data-act="close" aria-label="Close photo details">'
            + '<i class="fas fa-xmark" aria-hidden="true"></i></button>';
    }

    function topReached(p, history) {
        if (p.OwnerToken === 'a') return true;
        return history.some(function (h) { return h.Status === 'approved' && h.Target === 'a'; });
    }

    function historyItem(h) {
        var badge = h.Status === 'approved' ? '<span class="imp-badge imp-badge-ok">Approved</span>'
            : (h.Status === 'rejected' ? '<span class="imp-badge imp-badge-no">Not approved</span>'
                : '<span class="imp-badge imp-badge-wait">Waiting</span>');
        var line = 'Requested' + (h.RequestedBy ? ' by ' + esc(h.RequestedBy) : '') + ' on ' + esc(niceDate(h.RequestedAt));
        if (h.DecidedAt) {
            line += ' &middot; ' + (h.Status === 'approved' ? 'Approved' : 'Decided')
                + (h.DecidedBy ? ' by ' + esc(h.DecidedBy) : '') + ' on ' + esc(niceDate(h.DecidedAt));
        }
        return '<li><strong>' + esc(h.TargetName) + '</strong> ' + badge + '<br>' + line
            + (h.Reason ? '<br>Reason: ' + esc(h.Reason) : '') + '</li>';
    }

    /**
     * "Used in the plan" (ImpAjax/photo plan_uses: only the plan items this
     * viewer may read). Each row links into the Planner through the shell; with
     * no Planner here the row is plain text.
     */
    function planUsesHtml(uses) {
        if (!uses || !uses.length) return '';
        var canLink = window.ImpShell && typeof window.ImpShell.url === 'function';
        return '<dt>Used in the plan</dt><dd><ul class="imp-plan-uses">' + uses.map(function (u) {
            var label = esc(u.Title) + (u.Date ? ', ' + esc(niceDate(u.Date)) : '');
            var href = canLink ? ImpShell.url('planner', { item: u.ItemId }) : '';
            var where = u.ScopeName && u.Token !== C.scope ? ' <span class="imp-muted">(' + esc(u.ScopeName) + ')</span>' : '';
            return '<li>' + (href
                ? '<a class="imp-link" data-imp-guard href="' + esc(href) + '">' + label + '</a>'
                : label) + where + '</li>';
        }).join('') + '</ul></dd>';
    }

    function renderPanel() {
        dropEditTags();
        var d = panelData;
        var p = d.photo;
        var history = d.history || [];
        var hidden = p.Status === 'hidden';
        var pending = history.filter(function (h) { return h.Status === 'pending'; })[0];

        var media = hidden
            ? '<div class="imp-hidden-ph"><i class="fas fa-eye-slash" aria-hidden="true"></i><strong>Hidden pending review</strong>'
                + '<span>Someone reported this photo. It stays hidden everywhere until an officer reviews the report.</span></div>'
            : '<img src="' + esc(d.urls.display) + '" alt="' + esc(p.Title) + '">';

        // Two tiers: what you make with the photo, then what you manage on it.
        var make = '';
        var manage = '';
        if (!hidden) {
            make += '<a class="imp-btn imp-btn-primary" href="' + esc(C.studioUrl + '&photo=' + p.PhotoId) + '">'
                + '<i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i>Make a post</a>';
        }
        // Print Studio, through the Marketing shell only: no link when the shell
        // has no Print Studio here ('') or the photo can't go into a design.
        var flyerUrl = (p.CanPost && window.ImpShell && typeof window.ImpShell.url === 'function')
            ? ImpShell.url('print', { photo: p.PhotoId }) : '';
        if (flyerUrl) {
            make += '<a class="imp-btn imp-btn-secondary" data-imp-guard href="' + esc(flyerUrl) + '">'
                + '<i class="fas fa-print" aria-hidden="true"></i>Make a flyer</a>';
        }
        if (p.CanEdit) {
            manage += '<button type="button" class="imp-btn imp-btn-quiet imp-btn-sm" data-act="edit"><i class="fas fa-pen" aria-hidden="true"></i>Edit</button>';
        }
        if (p.CanEdit && !hidden && !topReached(p, history)) {
            // The button follows the server's rule (uploader, or a manager of the highest placement).
            if (pending) {
                manage += '<span class="imp-pending-note"><i class="fas fa-hourglass-half" aria-hidden="true"></i> Share request waiting at ' + esc(pending.TargetName) + '</span>';
            } else if (p.CanRequestShare) {
                manage += '<button type="button" class="imp-btn imp-btn-quiet imp-btn-sm" data-act="share"><i class="fas fa-arrow-up" aria-hidden="true"></i>Request share up</button>';
            }
        }
        if (p.CanCorrectCredit) {
            manage += '<button type="button" class="imp-btn imp-btn-quiet imp-btn-sm" data-act="credit"><i class="fas fa-signature" aria-hidden="true"></i>Correct credit</button>';
        }
        if (p.CanPost) {
            manage += '<a class="imp-btn imp-btn-quiet imp-btn-sm" href="' + esc(C.downloadUrl + p.PhotoId) + '" download><i class="fas fa-download" aria-hidden="true"></i>Download'
                + (p.CreditRequired ? ' with credit' : '') + '</a>';
        }
        // Report is never in a menu: it is the safety control behind the no-minors rule.
        manage += '<button type="button" class="imp-btn imp-btn-quiet imp-btn-sm" data-act="report"><i class="fas fa-flag" aria-hidden="true"></i>Report</button>';
        // The server's rule (ImpPhoto::canTakeDown): managers of a placement and ORK admins.
        if (p.CanTakeDown) {
            manage += '<button type="button" class="imp-btn imp-btn-danger-quiet imp-btn-sm" data-act="takedown"><i class="fas fa-ban" aria-hidden="true"></i>Take down</button>';
        } else if (p.CanRemove) {
            manage += '<button type="button" class="imp-btn imp-btn-danger-quiet imp-btn-sm" data-act="removeown"><i class="fas fa-trash-can" aria-hidden="true"></i>Remove my photo</button>';
        }
        var actions = (make ? '<div class="imp-actions-make">' + make + '</div>' : '')
            + '<div class="imp-actions-manage">' + manage + '</div>';

        var tagsHtml = (p.Tags || []).length
            ? '<div class="imp-meta-chips">' + p.Tags.map(function (t) {
                return '<button type="button" class="imp-chip imp-chip-static imp-chip-link" data-tag="' + esc(t) + '" aria-label="Show photos tagged ' + esc(t) + '">' + esc(t) + '</button>';
            }).join('') + '</div>'
            : '<span class="imp-muted">No tags yet.</span>';
        var reachHtml = '<ul class="imp-reach">' + (p.Reach || []).map(function (r, i) {
            return '<li>' + esc(r) + (i === 0 ? ' <span class="imp-muted">(uploaded here)</span>' : '') + '</li>';
        }).join('') + '</ul>';

        panel.innerHTML = closeBtn()
            + '<div class="imp-panel-media">' + media + '</div>'
            + '<div class="imp-panel-info">'
            + '<h2 class="imp-panel-title" id="imp-panel-title" tabindex="-1">' + esc(p.Title) + '</h2>'
            + '<p class="imp-credit-line"><span>Photo: <strong>' + (/^https:\/\//.test(p.CreditUrl || '')
                ? '<a class="imp-link" href="' + esc(p.CreditUrl) + '" target="_blank" rel="noopener">' + esc(p.Credit) + '</a>' : esc(p.Credit)) + '</strong></span>'
            + (p.CreditRequired ? '<span class="imp-badge imp-badge-req">Credit required</span>' : '<span class="imp-badge imp-badge-opt">Credit optional</span>')
            + '</p>'
            + '<p class="imp-release-line">Amtgard Media Release (' + esc(p.ReleaseVersion) + ') &middot; '
            + '<a class="imp-link" href="' + esc(C.releaseUrl) + '" target="_blank" rel="noopener">Read the release</a></p>'
            + (p.Description ? '<p class="imp-desc">' + esc(p.Description) + '</p>' : '')
            + '<div class="imp-msg imp-msg-ok" id="imp-panel-status" role="status" hidden></div>'
            + '<div class="imp-actions">' + actions + '</div>'
            + '<div id="imp-panel-form"></div>'
            + '<dl class="imp-meta">'
            + ((p.Players || []).length ? '<dt>People</dt><dd><div class="imp-meta-chips">' + p.Players.map(function (x) {
                return '<button type="button" class="imp-chip imp-chip-static imp-chip-link" data-player="' + x.Id + '" aria-label="Show photos of ' + esc(x.Name) + '">' + esc(x.Name) + '</button>';
            }).join('') + '</div></dd>' : '')
            + '<dt>Tags</dt><dd>' + tagsHtml + '</dd>'
            + (p.AlbumId ? '<dt>Album</dt><dd><button type="button" class="imp-btn imp-btn-link" data-act="album">' + esc(p.Album) + '</button></dd>' : '')
            + '<dt>Can be used by</dt><dd>' + reachHtml + '</dd>'
            + (p.Width ? '<dt>Size</dt><dd>' + p.Width + ' &times; ' + p.Height + ' px</dd>' : '')
            + planUsesHtml(d.plan_uses)
            + (history.length ? '<dt>Share history</dt><dd><ul class="imp-history">' + history.map(historyItem).join('') + '</ul></dd>' : '')
            + '</dl></div>';
        panel.setAttribute('aria-labelledby', 'imp-panel-title');
        panel.removeAttribute('aria-label');
        // The Press block (imp-press-library.js), only when that module's script is on the page.
        if (window.ImpPressLibrary && typeof window.ImpPressLibrary.mount === 'function') {
            ImpPressLibrary.mount(panel, {
                photo: p,
                press: d.press,
                scope: C.scope,
                role: C.role,
                onChange: reloadPanel
            });
        }
    }

    /** The Press block's onChange: redraw the panel from the server (the block keeps its own success line). */
    function reloadPanel() {
        if (!panel) return Promise.resolve();
        return loadPanel(false);
    }

    function formSlot() { return panel ? panel.querySelector('#imp-panel-form') : null; }

    function closeForm() {
        dropEditTags();
        var slot = formSlot();
        if (slot) slot.innerHTML = '';
        panel.querySelectorAll('.imp-actions [data-act]').forEach(function (b) { b.removeAttribute('aria-expanded'); });
    }

    function panelStatus(text) {
        var el = panel && panel.querySelector('#imp-panel-status');
        say(el, 'fa-circle-check', text);
    }

    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            btn.setAttribute('data-label', btn.innerHTML);
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i>' + esc(label);
        } else {
            btn.disabled = false;
            if (btn.hasAttribute('data-label')) btn.innerHTML = btn.getAttribute('data-label');
        }
    }

    function formError(form, msg) {
        say(form.querySelector('.imp-msg-error'), 'fa-circle-exclamation', msg);
    }

    function reasonRadios(name) {
        return REASONS.map(function (r) {
            return '<label class="imp-check"><input type="radio" name="' + name + '" value="' + r[0] + '"><span>' + esc(r[1]) + '</span></label>';
        }).join('');
    }

    /** A saved form closes and takes the focus with it: give it to the button that opened the form. */
    function backTo(el, act) {
        var b = el && el.querySelector('[data-act="' + act + '"]');
        if (b) b.focus({ preventScroll: true });
    }

    /** Removes a photo the viewer can no longer use from the grid, and says why. */
    function dropPhoto(id, message) {
        var t = tileFor(id);
        closePhoto(false);
        if (t) {
            t.parentNode.removeChild(t);
            state.total = Math.max(0, state.total - 1);
            renderMeta();
        }
        say(els.status, 'fa-circle-check', message);
        els.status.setAttribute('tabindex', '-1');
        els.status.focus({ preventScroll: false });
        if (!els.reports.hidden) loadReports();
    }

    // ---- Edit ----
    function openEdit(btn) {
        var p = panelData.photo;
        var slot = formSlot();
        slot.innerHTML = '<form class="imp-inline-form" novalidate>'
            + '<h3>Edit photo</h3>'
            + '<div class="imp-field"><label class="imp-label" for="imp-edit-title">Title</label>'
            + '<input class="imp-input" id="imp-edit-title" maxlength="120" required value="' + esc(p.Title) + '"></div>'
            + '<div class="imp-field"><label class="imp-label" for="imp-edit-desc">Description <span class="imp-label-opt">(optional)</span></label>'
            + '<textarea class="imp-textarea" id="imp-edit-desc" maxlength="2000">' + esc(p.Description) + '</textarea></div>'
            + '<div class="imp-field"><label class="imp-label" for="imp-edit-tags">Tags</label>'
            + '<input type="text" id="imp-edit-tags" placeholder="Type a tag, then Enter"></div>'
            + '<div class="imp-field"><label class="imp-label" for="imp-edit-people">People in it</label>'
            + '<input type="text" id="imp-edit-people" placeholder="Type a player’s persona">'
            + '<p class="imp-hint">Each player is told and can take their name off.</p></div>'
            + '<p class="imp-hint">' + (p.CanCorrectCredit
                ? 'The release choice is fixed at upload. A wrong photographer name can be fixed with Correct credit.'
                : 'The credit and the release choice are fixed at upload. If the photographer’s name is wrong, ask an officer of the group that owns the photo to correct it.') + '</p>'
            + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
            + '<div class="imp-form-actions"><button type="submit" class="imp-btn imp-btn-save">Save changes</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button></div>'
            + '</form>';
        var paint = function () {};   // ImpSave's, once the form is filled in
        editTags = window.ImpTags.attach(slot.querySelector('#imp-edit-tags'), { onChange: function () { paint(); }, allowCreate: true, max: window.ImpTags.MAX_PER_PHOTO });
        editTags.set(p.Tags || []);
        editPeople = window.ImpPeople.attach(slot.querySelector('#imp-edit-people'), { onChange: function () { paint(); }, scope: C.scope, max: window.ImpPeople.MAX_PER_PHOTO });
        editPeople.set(p.Players || []);
        var form = slot.querySelector('form');
        var asEdited = function () {
            return JSON.stringify([form.querySelector('#imp-edit-title').value, form.querySelector('#imp-edit-desc').value, editTags.get(), editPeople.ids()]);
        };
        var asOpened = asEdited();
        paint = window.ImpSave.watch(form, form.querySelector('[type="submit"]'), function () { return asEdited() !== asOpened; });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var title = form.querySelector('#imp-edit-title').value.trim();
            if (!title) { formError(form, 'Add a title.'); form.querySelector('#imp-edit-title').focus(); return; }
            var submit = form.querySelector('[type="submit"]');
            window.ImpSave.saving(submit, true);
            Api.post('update', {
                photo_id: p.PhotoId,
                Title: title,
                Description: form.querySelector('#imp-edit-desc').value,
                Tags: editTags.get(),
                Players: editPeople.ids()
            }).then(function () {
                var t = grid.querySelector('.imp-tile[data-id="' + p.PhotoId + '"] .imp-tile-title');
                if (t) t.textContent = title;
                return window.ImpSave.done(submit, 'Photo saved').then(function () { return loadPanel(false); })
                    .then(function () { backTo(panel, 'edit'); });
            }, function (err) {
                window.ImpSave.saving(submit, false);
                formError(form, err.message);
            });
        });
        btn.setAttribute('aria-expanded', 'true');
        form.querySelector('#imp-edit-title').focus();
    }

    // ---- Share up ----
    function requestShare(btn) {
        busy(btn, true, 'Sending…');
        Api.post('sharerequest', { photo_id: panelData.photo.PhotoId }).then(function () {
            return loadPanel(false).then(function () {
                panelStatus('Share request sent. An officer there will review it.');
            });
        }, function (err) {
            busy(btn, false);
            var slot = formSlot();
            slot.innerHTML = '<div class="imp-msg imp-msg-error" role="alert"><i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>'
                + esc(err.message) + '</span></div>';
        });
    }

    // ---- Report ----
    function openReport(btn) {
        var p = panelData.photo;
        var slot = formSlot();
        slot.innerHTML = '<form class="imp-inline-form" novalidate>'
            + '<h3>Report this photo</h3>'
            + '<p class="imp-form-rule"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i>' + esc(NO_MINORS) + '</p>'
            + '<fieldset><legend class="imp-label">What is wrong with it?</legend>' + reasonRadios('imp-rep-reason') + '</fieldset>'
            + '<p class="imp-hint">The first three hide the photo everywhere right away, until an officer reviews your report.</p>'
            + '<div class="imp-field"><label class="imp-label" for="imp-rep-details">Details <span class="imp-label-opt" data-opt>(optional)</span></label>'
            + '<textarea class="imp-textarea" id="imp-rep-details" maxlength="1000"></textarea></div>'
            + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
            + '<div class="imp-form-actions"><button type="submit" class="imp-btn imp-btn-primary" disabled>Send report</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button></div>'
            + '</form>';
        var form = slot.querySelector('form');
        var submit = form.querySelector('[type="submit"]');
        var details = form.querySelector('#imp-rep-details');
        function reason() { var r = form.querySelector('input[name="imp-rep-reason"]:checked'); return r ? r.value : ''; }
        function sync() {
            var other = reason() === 'other';
            form.querySelector('[data-opt]').textContent = other ? '(required)' : '(optional)';
            details.required = other;
            submit.disabled = !reason() || (other && !details.value.trim());
        }
        form.addEventListener('change', sync);
        details.addEventListener('input', sync);
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (submit.disabled) return;
            busy(submit, true, 'Sending…');
            Api.post('takedownrequest', { photo_id: p.PhotoId, reason: reason(), details: details.value.trim() }).then(function (d) {
                if (d.hidden) {
                    dropPhoto(p.PhotoId, 'Thanks. “' + p.Title + '” is hidden everywhere until an officer reviews your report.');
                } else {
                    closeForm();
                    panelStatus('Thanks. An officer will review your report. You can follow it under My reports.');
                    if (!els.reports.hidden) loadReports();
                }
            }, function (err) {
                busy(submit, false);
                sync();
                formError(form, err.message);
            });
        });
        btn.setAttribute('aria-expanded', 'true');
        var first = form.querySelector('input[type="radio"]');
        if (first) first.focus();
    }

    // ---- Correct credit (placement managers, ORK admins) ----
    function openCredit(btn) {
        var p = panelData.photo;
        var slot = formSlot();
        slot.innerHTML = '<form class="imp-inline-form" novalidate>'
            + '<h3>Correct the photographer’s credit</h3>'
            + '<div class="imp-field"><label class="imp-label" for="imp-cr-credit">Photographer’s name or handle</label>'
            + '<input class="imp-input" id="imp-cr-credit" maxlength="120" required value="' + esc(p.Credit) + '"></div>'
            + '<div class="imp-field"><label class="imp-label" for="imp-cr-reason">Why it’s changing <span class="imp-label-opt">(required)</span></label>'
            + '<textarea class="imp-textarea" id="imp-cr-reason" maxlength="500" required placeholder="For example: the photographer asked to be credited by their persona"></textarea>'
            + '<p class="imp-hint">Every post made from now on shows the new credit. '
            + (p.CreditRequired ? 'Credit stays required: that choice can’t change. ' : '')
            + 'The old and new names are kept with your name and the time.</p></div>'
            + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
            + '<div class="imp-form-actions"><button type="submit" class="imp-btn imp-btn-save" disabled>Save credit</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button></div>'
            + '</form>';
        var form = slot.querySelector('form');
        var submit = form.querySelector('[type="submit"]');
        var credit = form.querySelector('#imp-cr-credit');
        var why = form.querySelector('#imp-cr-reason');
        function sync() {
            submit.disabled = !credit.value.trim() || credit.value.trim() === p.Credit || !why.value.trim();
            window.ImpSave.dirty(submit, !submit.disabled);
        }
        credit.addEventListener('input', sync);
        why.addEventListener('input', sync);
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (submit.disabled) return;
            window.ImpSave.saving(submit, true);
            Api.post('creditcorrect', { photo_id: p.PhotoId, credit: credit.value.trim(), reason: why.value.trim() }).then(function (d) {
                return window.ImpSave.done(submit, false).then(function () { return loadPanel(false); })
                    .then(function () { backTo(panel, 'credit'); panelStatus('Credit corrected: Photo: ' + d.credit); });
            }, function (err) {
                window.ImpSave.saving(submit, false);
                sync();
                formError(form, err.message);
            });
        });
        btn.setAttribute('aria-expanded', 'true');
        credit.focus();
        credit.select();
    }

    /**
     * Flatpickr (human-readable date, ISO value) for the "request arrived" date.
     * The library page doesn't load it, so it loads on first use; until then,
     * or if it can't load, the field takes YYYY-MM-DD and the server checks it.
     */
    var fpLoading = null;
    function withFlatpickr() {
        if (window.flatpickr) return Promise.resolve(window.flatpickr);
        if (!fpLoading) {
            fpLoading = new Promise(function (resolve, reject) {
                var css = document.createElement('link');
                css.rel = 'stylesheet';
                css.href = 'https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css';
                document.head.appendChild(css);
                var js = document.createElement('script');
                js.src = 'https://cdn.jsdelivr.net/npm/flatpickr';
                js.onload = function () { window.flatpickr ? resolve(window.flatpickr) : reject(new Error('flatpickr')); };
                js.onerror = function () { fpLoading = null; reject(new Error('flatpickr')); };
                document.head.appendChild(js);
            });
        }
        return fpLoading;
    }

    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    // ---- Take down (placement managers, ORK admins) ----
    function openTakedown(btn) {
        var p = panelData.photo;
        var slot = formSlot();
        slot.innerHTML = '<form class="imp-inline-form" novalidate>'
            + '<h3>Take down this photo</h3>'
            + '<p class="imp-form-rule"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i>' + esc(NO_MINORS) + '</p>'
            + '<fieldset><legend class="imp-label">Reason</legend>' + reasonRadios('imp-td-reason') + '</fieldset>'
            + '<div class="imp-field"><label class="imp-label" for="imp-td-note">Note <span class="imp-label-opt" data-opt>(optional)</span></label>'
            + '<textarea class="imp-textarea" id="imp-td-note" maxlength="500" placeholder="Who asked, or what you saw"></textarea>'
            + '<p class="imp-hint">Kept with the takedown record, with your name and the time.</p></div>'
            + '<label class="imp-check"><input type="checkbox" id="imp-td-behalf"><span>On behalf of someone outside the ORK '
            + '(the photographer, a person in the photo, a parent)</span></label>'
            + '<fieldset class="imp-td-behalf" hidden><legend class="imp-label">Who asked</legend>'
            + '<div class="imp-field"><label class="imp-label" for="imp-td-rname">Their name <span class="imp-label-opt">(required)</span></label>'
            + '<input class="imp-input" id="imp-td-rname" maxlength="120" autocomplete="off"></div>'
            + '<div class="imp-field"><label class="imp-label" for="imp-td-rcontact">How to reach them <span class="imp-label-opt">(optional)</span></label>'
            + '<input class="imp-input" id="imp-td-rcontact" maxlength="200" autocomplete="off" placeholder="Email or phone"></div>'
            + '<div class="imp-field"><label class="imp-label" for="imp-td-rdate">When the request arrived</label>'
            + '<input class="imp-input" id="imp-td-rdate" inputmode="numeric" placeholder="YYYY-MM-DD" value="' + today() + '"></div>'
            + '<p class="imp-hint">Kept with the takedown record, so the response time can be checked later.</p></fieldset>'
            + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
            + '<div class="imp-form-actions" data-step="ask"><button type="submit" class="imp-btn imp-btn-danger-quiet" disabled>'
            + '<i class="fas fa-ban" aria-hidden="true"></i>Take down</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button></div>'
            + '<div class="imp-confirm" data-step="confirm" hidden><p>' + esc(TAKEDOWN_WARNING) + '</p>'
            + '<div class="imp-form-actions"><button type="button" class="imp-btn imp-btn-danger" data-act="confirm">Take it down</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-act="back">Keep the photo</button></div></div>'
            + '</form>';
        var form = slot.querySelector('form');
        var submit = form.querySelector('[type="submit"]');
        var note = form.querySelector('#imp-td-note');
        var ask = form.querySelector('[data-step="ask"]');
        var confirmBox = form.querySelector('[data-step="confirm"]');
        var behalf = form.querySelector('#imp-td-behalf');
        var behalfBox = form.querySelector('.imp-td-behalf');
        var rName = form.querySelector('#imp-td-rname');
        var rContact = form.querySelector('#imp-td-rcontact');
        var rDate = form.querySelector('#imp-td-rdate');
        var datePicker = null;
        function reason() { var r = form.querySelector('input[name="imp-td-reason"]:checked'); return r ? r.value : ''; }
        function sync() {
            var other = reason() === 'other';
            form.querySelector('[data-opt]').textContent = other ? '(required)' : '(optional)';
            note.required = other;
            rName.required = behalf.checked;
            submit.disabled = !reason() || (other && !note.value.trim()) || (behalf.checked && !rName.value.trim());
        }
        behalf.addEventListener('change', function () {
            behalfBox.hidden = !behalf.checked;
            if (behalf.checked) {
                rName.focus();
                if (!datePicker) {
                    withFlatpickr().then(function (fp) {
                        if (datePicker || !rDate.isConnected) return;
                        datePicker = fp(rDate, {
                            altInput: true, altFormat: 'F j, Y', dateFormat: 'Y-m-d',
                            maxDate: 'today', defaultDate: rDate.value || today(), allowInput: false
                        });
                        if (datePicker.altInput) datePicker.altInput.id = 'imp-td-rdate-alt';
                        var lab = form.querySelector('label[for="imp-td-rdate"]');
                        if (lab && datePicker.altInput) lab.setAttribute('for', 'imp-td-rdate-alt');
                    }, function () { /* the plain YYYY-MM-DD field stays */ });
                }
            }
            sync();
        });
        rName.addEventListener('input', sync);
        function step(confirming) {
            ask.hidden = confirming;
            confirmBox.hidden = !confirming;
            form.querySelectorAll('input, textarea').forEach(function (i) { i.disabled = confirming; });
            (confirming ? confirmBox.querySelector('[data-act="confirm"]') : submit).focus();
        }
        form.addEventListener('change', sync);
        note.addEventListener('input', sync);
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!submit.disabled) step(true);
        });
        form.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-act]') : null;
            if (!b) return;
            if (b.getAttribute('data-act') === 'back') { step(false); return; }
            if (b.getAttribute('data-act') !== 'confirm') return;
            var r = reason();
            var n = note.value.trim();
            var fields = { photo_id: p.PhotoId, reason: r, note: n };
            if (behalf.checked) {
                fields.requester_name = rName.value.trim();
                fields.requester_contact = rContact.value.trim();
                fields.received_at = rDate.value.trim();
            }
            busy(b, true, 'Taking down…');
            Api.post('takedowndirect', fields).then(function () {
                dropPhoto(p.PhotoId, '“' + p.Title + '” was taken down. It is gone from every group’s library.');
            }, function (err) {
                busy(b, false);
                step(false);
                formError(form, err.message);
            });
        });
        btn.setAttribute('aria-expanded', 'true');
        var first = form.querySelector('input[type="radio"]');
        if (first) first.focus();
    }

    // ---- Remove (the uploader, while no other group has been given the photo) ----
    function openRemoveOwn(btn) {
        var p = panelData.photo;
        var slot = formSlot();
        slot.innerHTML = '<div class="imp-confirm"><p>Remove this photo? It leaves the library for everyone who can see it now, and this can’t be undone. Downloads already made can’t be recalled.</p>'
            + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
            + '<div class="imp-form-actions"><button type="button" class="imp-btn imp-btn-danger" data-go>Remove it</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Keep the photo</button></div></div>';
        btn.setAttribute('aria-expanded', 'true');
        var go = slot.querySelector('[data-go]');
        go.focus();
        go.addEventListener('click', function () {
            busy(go, true, 'Removing…');
            Api.post('takedowndirect', { photo_id: p.PhotoId, reason: 'other', note: 'Removed by the uploader' }).then(function () {
                dropPhoto(p.PhotoId, '“' + p.Title + '” was removed.');
            }, function (err) {
                busy(go, false);
                formError(slot, err.message);
            });
        });
    }

    var openers = { edit: openEdit, removeown: openRemoveOwn, report: openReport, credit: openCredit, takedown: openTakedown };

    grid.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button, a') : null;
        if (!b || !grid.contains(b)) return;
        if (b.classList.contains('imp-tile')) {
            if (selecting) { pickTile(b, e.shiftKey); return; }
            openPanel(b, parseInt(b.getAttribute('data-id'), 10));
            return;
        }
        if (!panel || !panel.contains(b)) return;
        var act = b.getAttribute('data-act');
        if (act === 'close') { closePhoto(true); return; }
        if (act === 'album') { openAlbum(panelData.photo.AlbumId); return; }
        if (b.hasAttribute('data-tag') || b.hasAttribute('data-player')) {
            if (b.hasAttribute('data-player')) {
                state.players = window.ImpPeople.merge(state.players, [{ Id: +b.getAttribute('data-player'), Name: b.textContent }], 0);
                peopleFilter.set(state.players);
            } else if (state.tags.indexOf(b.getAttribute('data-tag')) === -1) state.tags = state.tags.concat(b.getAttribute('data-tag'));
            tagFilter.set(state.tags);
            closePanel(false);
            setUrl(0, true);
            search(false, true);
            els.q.focus({ preventScroll: true });
            grid.scrollIntoView({ block: 'nearest', behavior: reducedMotion() ? 'auto' : 'smooth' });
            return;
        }
        if (act === 'cancel') {
            var opener = panel.querySelector('.imp-actions [aria-expanded="true"]');
            closeForm();
            if (opener) opener.focus();
            return;
        }
        if (act === 'share') { closeForm(); requestShare(b); return; }
        if (openers[act]) {
            var wasOpen = b.getAttribute('aria-expanded') === 'true';
            closeForm();
            if (!wasOpen) openers[act](b);
        }
    });

    grid.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape' || !panel || !panel.contains(e.target)) return;
        if (e.target.closest && e.target.closest('form')) {
            var opener = panel.querySelector('.imp-actions [aria-expanded="true"]');
            closeForm();
            if (opener) opener.focus();
            return;
        }
        closePhoto(true);
    });

    // Broken thumbnails (e.g. a photo hidden since the page loaded) fall back to the tile colour.
    grid.addEventListener('error', function (e) {
        if (e.target && e.target.tagName === 'IMG') e.target.style.visibility = 'hidden';
    }, true);

    var rTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(rTimer);
        rTimer = setTimeout(place, 120);
    });

    // -------------------------------------------------------------------
    // My reports
    // -------------------------------------------------------------------

    function reportBadge(s) {
        if (s === 'removed') return '<span class="imp-badge imp-badge-ok">Photo removed</span>';
        if (s === 'reinstated') return '<span class="imp-badge imp-badge-opt">Photo kept</span>';
        return '<span class="imp-badge imp-badge-wait">Waiting for review</span>';
    }

    function loadReports() {
        Api.post('myreports', {}).then(function (d) {
            var list = d.reports || [];
            if (!list.length) {
                els.reportsBody.innerHTML = '<div class="imp-empty"><i class="fas fa-flag" aria-hidden="true"></i>'
                    + '<p>You haven’t reported any photos.</p>'
                    + '<p class="imp-muted">To report one, open a photo and choose Report.</p>'
                    + '<button type="button" class="imp-btn imp-btn-secondary" data-imp-back>Back to Browse</button></div>';
                var back = els.reportsBody.querySelector('[data-imp-back]');
                if (back) back.addEventListener('click', function () {
                    showReports(false);
                    if (subLinks.browse) subLinks.browse.focus();
                });
                return;
            }
            els.reportsBody.innerHTML = '<ul class="imp-report-list">' + list.map(function (r) {
                var sub = esc(reasonLabel(r.Reason)) + ' &middot; Reported ' + esc(niceDate(r.FiledAt));
                if (r.DecidedAt) sub += ' &middot; Decided ' + esc(niceDate(r.DecidedAt));
                if (r.DecisionNote) sub += '<br>Officer’s note: ' + esc(r.DecisionNote);
                return '<li><span class="imp-report-title">' + esc(r.Title || 'Untitled photo') + '</span>'
                    + reportBadge(r.Status) + '<span class="imp-report-sub">' + sub + '</span></li>';
            }).join('') + '</ul>';
        }, function (e) {
            els.reportsBody.innerHTML = '<div class="imp-msg imp-msg-error" role="alert"><i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>'
                + esc(e.message) + '</span></div>';
        });
    }

    // The sub-nav's Browse and the filters' "My reports" switch in place (no reload):
    // My reports opens the section and loads the list, Browse closes it, and
    // aria-current moves to the clicked link. A modified click (new tab) and
    // a page without the section keep the plain link.
    var subLinks = {
        browse: document.querySelector('a.imp-sub-link[data-imp-page="browse"]'),
        reports: document.querySelector('a.imp-reports-link')
    };
    function showReports(open, focus) {
        if (!els.reports) return;
        var was = !els.reports.hidden;
        els.reports.hidden = !open;
        // My reports is a view of its own: the library steps aside while it is open.
        if (els.lib) els.lib.hidden = open;
        ['browse', 'reports'].forEach(function (k) {
            var a = subLinks[k];
            if (!a) return;
            if ((k === 'reports') === open) a.setAttribute('aria-current', 'page');
            else a.removeAttribute('aria-current');
        });
        if (open && !was) loadReports();
        if (open && focus) {
            var h = $('imp-myreports-title');
            if (h) { h.setAttribute('tabindex', '-1'); h.focus({ preventScroll: true }); }
            els.reports.scrollIntoView({ block: 'nearest', behavior: reduceMotionPref() ? 'auto' : 'smooth' });
        }
    }
    function reduceMotionPref() { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); }
    function plainClick(e) { return e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey; }
    if (els.reports) {
        ['browse', 'reports'].forEach(function (k) {
            var a = subLinks[k];
            if (!a) return;
            a.addEventListener('click', function (e) {
                if (!plainClick(e)) return;
                e.preventDefault();
                showReports(k === 'reports', k === 'reports');
                if (k === 'browse') a.focus();
            });
        });
        if (C.reportsOpen) showReports(true, false);
    }

    // -------------------------------------------------------------------
    // Start: first page, then the &photo= panel (the upload page lands here)
    // -------------------------------------------------------------------

    var first = readUrl();
    applyUrl(first);
    loadAlbums();
    search(false, true).then(function () {
        if (first.photo > 0) openPanel(tileFor(first.photo), first.photo, true);
    });
})();
