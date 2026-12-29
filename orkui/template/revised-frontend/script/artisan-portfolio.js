/* ===========================================================
 * Artisan Portfolio page (revised-frontend/Playernew_portfolio.tpl): the card grid,
 * the tags waiting for approval, the items kept hidden, "Show more" and the owner's
 * "Add photo". The photo
 * itself (thumbnail, credit, delete / edit / untag controls, dialogs) is
 * award-photos.js; this file only adds the "For X" and award lines, Approve /
 * Remove, Hide / Show, and keeps the lists in step with changes.
 * =========================================================== */
(function() {
    var data = document.getElementById('pn-ap-data');
    var api = window.ornAwardPhotos;
    if (!data || !api) return;
    var state = JSON.parse(data.textContent);
    var uir = api.uir;
    var owner = +state.MundaneId;
    var items = state.Items || [];
    var pending = state.Pending || [];
    var hidden = state.Hidden || [];
    var hiddenCount = +state.HiddenCount || 0;
    var sending = {};   // photo ids with a request in flight: a redraw keeps their buttons off
    var esc = api.esc;
    function gid(id) { return document.getElementById(id); }
    var grid = gid('pn-ap-grid'), more = gid('pn-ap-more');
    var pendingGrid = gid('pn-ap-pending-grid');   // absent when nothing waits for this viewer
    var hiddenGrid = gid('pn-ap-hidden-grid');   // absent unless the viewer acts for the player

    function date(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
        if (!m || !+m[1]) return '';
        return new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    }
    function person(id, name) {
        return +id > 0 ? '<a href="' + uir + 'Player/profile/' + (+id) + '">' + esc(name) + '</a>' : esc(name);
    }
    function meta(it) {
        var c = it.Context || {};
        var h = '';
        if (c.ForPersona) h += '<div>For ' + person(c.ForId, c.ForPersona) + '</div>';
        if (c.AwardName && +c.AwardsId > 0) {
            h += '<div><button type="button" class="pn-ai-link pn-award-info-btn" data-awards-id="' + (+c.AwardsId) + '" data-award-name="' + esc(c.AwardName) + '">'
                + '<i class="fas fa-info-circle" aria-hidden="true"></i> ' + esc(c.AwardName) + '</button></div>';
        }
        if (date(c.Date)) h += '<div class="pn-photo-optional">' + esc(date(c.Date)) + '</div>';
        if (it.TaggedBy) h += '<div>Tagged by ' + person(it.TaggedBy.MundaneId, it.TaggedBy.Persona) + '</div>';
        return h ? '<div class="pn-ai-work-meta">' + h + '</div>' : '';
    }
    // What the page's player did: the credit above leaves them out.
    function ownNote(it) {
        var mine = (it.Artisans || []).concat(it.PendingArtisans || []).filter(function(a) { return +a.MundaneId === owner; })[0];
        var note = it.Note || (mine && mine.Note) || '';
        return note ? '<div class="pn-ai-work-part">' + esc(state.IsOwn ? 'You' : state.Persona) + ': ' + esc(note) + '</div>' : '';
    }
    function button(act, it, i, text, primary, label) {
        var what = it.Caption || 'photo ' + (i + 1);
        return '<button type="button" class="pn-btn pn-btn-' + (primary ? 'primary' : 'secondary') + ' pn-btn-sm" data-act="' + act + '" data-id="' + (+it.PhotoId) + '"' + (sending[+it.PhotoId] ? ' disabled' : '')
            + ' aria-label="' + esc(label + ' ' + what) + '">' + text + '</button>';
    }
    function workCard(it, i, total, group, plain, buttons) {
        return '<li class="pn-card pn-ai-work">'
            + api.figure(it, i, total, group, { label: 'With', exclude: owner, legend: owner, plain: plain, large: true })
            + ownNote(it) + meta(it)
            + (buttons ? '<div class="pn-ai-work-actions">' + buttons + '</div>' : '')
            + '</li>';
    }
    function card(it, i) {
        return workCard(it, i, state.Total, 'portfolio', false, it.ViewerCanHide ? button('hide', it, i, 'Hide', false, 'Hide') : '');
    }
    function pendingCard(it, i) {
        return workCard(it, i, pending.length, 'pending', true,
            button('approve', it, i, '<i class="fas fa-check" aria-hidden="true"></i> Approve', true, 'Approve')
            + button('remove', it, i, 'Remove', false, 'Remove tag from'));
    }
    function hiddenCard(it, i) {
        return workCard(it, i, hidden.length, 'hidden', true, button('show', it, i, 'Show', false, 'Show'));
    }
    function renderHidden() {
        if (!hiddenGrid) return;
        hiddenGrid.innerHTML = hidden.map(hiddenCard).join('');
        gid('pn-ap-hidden-h').textContent = 'Hidden (' + hiddenCount + ')';
        gid('pn-ap-hidden').hidden = !hiddenCount;
    }
    // One POST from a card's button. A Legend's manager acts for the Legend.
    function send(list, id, action, fields, done) {
        // The list may be redrawn while we wait, so the card is looked up each time.
        function cardNow() {
            var b = list.querySelector('button[data-act][data-id="' + id + '"]');
            return b && b.closest('li');
        }
        function place(li) { return Array.prototype.indexOf.call(list.children, li); }
        function busy(li, on) {
            if (li) Array.prototype.forEach.call(li.querySelectorAll('button[data-act]'), function(b) { b.disabled = on; });
        }
        var li = cardNow();
        var was = Math.max(0, place(li));
        if (api.viewer !== owner) fields.push(['MundaneId', owner]);
        sending[id] = true;
        busy(li, true);
        api.post(action, fields, function(err) {
            delete sending[id];   // before done(), which redraws
            var li = cardNow();
            if (err) {
                if (li) { busy(li, false); api.showError(li, err); } else say(err);
                return;
            }
            done(li ? place(li) : was);
        });
    }
    function say(text) { gid('pn-ap-status').textContent = text; }
    // Hide from, or show in, the player's own portfolio. The credit stays.
    function hideOrShow(btn) {
        var id = +btn.getAttribute('data-id');
        var hide = btn.getAttribute('data-act') === 'hide';
        var list = btn.closest('ul');
        send(list, id, 'award_photo_hide', [['PhotoId', id], ['Hide', hide ? 1 : 0]], function(at) {
            api.changed(hide ? 'hide' : 'show', id, null, { mundaneId: owner });
            say(hide
                ? 'Hidden from ' + (state.IsOwn ? 'your' : state.Persona + '\u2019s') + ' portfolio. ' + (state.IsOwn ? 'Your' : 'Their') + ' credit elsewhere stays.'
                : 'Shown in ' + (state.IsOwn ? 'your' : state.Persona + '\u2019s') + ' portfolio again.');
            // The server lists only the newest few hidden items: fetch the rest.
            if (!hide && !hidden.length && hiddenCount) { window.location.reload(); return; }
            var next = list.children[Math.min(at, list.children.length - 1)];
            var to = next ? next.querySelector('button[data-act]') : gid('pn-ap-hidden-h');
            if (to && to.disabled) to = next.querySelector('a');   // that card is still waiting
            if (!to || to.closest('[hidden]')) to = grid.querySelector('a');
            if (to) to.focus();
        });
    }
    function renderPending() {
        if (!pendingGrid) return;
        pendingGrid.innerHTML = pending.map(pendingCard).join('');
        gid('pn-ap-pending').hidden = !pending.length;
    }
    // Approve / Remove on a waiting photo.
    function answer(btn) {
        var id = +btn.getAttribute('data-id');
        var approve = btn.getAttribute('data-act') === 'approve';
        function post() {
            var fields = [['PhotoId', id]];
            // Which wording was on screen: the server refuses if it has changed since.
            if (approve) fields.push(['Seen', (byId(pending, id) || {}).Seen || '']);
            send(pendingGrid, id, approve ? 'award_photo_approve_tag' : 'award_photo_untag_me', fields, function(at) {
                api.changed(approve ? 'approve' : 'untag', id, null, { mundaneId: owner });
                say(approve ? 'Approved. It is now in the portfolio.' : 'Tag removed.');
                var next = pendingGrid.children[Math.min(at, pendingGrid.children.length - 1)];
                var to = next ? next.querySelector('button[data-act="approve"]') : grid.querySelector('a');
                if (to && to.disabled) to = next.querySelector('a');
                if (to) to.focus();
            });
        }
        if (approve) { post(); return; }
        api.confirm(btn, {
            title: 'Remove tag',
            action: 'Remove',
            question: state.IsOwn
                ? 'Remove your tag from this photo? Nobody else will be able to tag you on it again.'
                : 'Remove ' + state.Persona + '\u2019s tag from this photo? It will stay removed.',
            run: post
        });
    }
    // An approved item takes its place in the grid (newest first).
    function addApproved(it) {
        delete it.TaggedBy;
        delete it.Seen;
        var mine = (it.PendingArtisans || []).filter(function(a) { return +a.MundaneId === owner; })[0];
        it.Artisans = (it.Artisans || []).concat({ MundaneId: owner, Persona: state.Persona, Note: it.Note || (mine && mine.Note) || '' });
        it.PendingArtisans = (it.PendingArtisans || []).filter(function(a) { return +a.MundaneId !== owner; });
        it.ViewerIsArtisan = it.ViewerIsArtisan || api.viewer === owner;
        it.ViewerCanUntagLegend = !state.IsOwn;
        it.ViewerCanHide = true;
        insert(it);
    }
    // The server's order: newest first, the higher id first within one second.
    function before(a, b) {
        var x = String(a.CreatedAt), y = String(b.CreatedAt);
        return x > y || (x === y && +a.PhotoId > +b.PhotoId);
    }
    function insert(it) {
        var at = 0;
        while (at < items.length && before(items[at], it)) at++;
        // Older than everything loaded while more remain: "Show more" still has to
        // fetch from the same place (and skips this one when it meets it).
        if (at < items.length || !state.HasMore) state.NextOffset = +state.NextOffset + 1;
        items.splice(at, 0, it);
        state.Total++;
    }
    function render() {
        grid.innerHTML = items.map(card).join('');
        gid('pn-ap-count').textContent = state.Total + (state.Total === 1 ? ' item' : ' items');
        gid('pn-ap-empty').hidden = state.Total > 0;
        more.hidden = !state.HasMore;
        renderPending();
        renderHidden();
    }
    function loadMore() {
        more.disabled = true;
        gid('pn-ap-error').hidden = true;
        fetch(uir + 'PlayerAjax/portfolio_items/' + owner + '&offset=' + (+state.NextOffset), { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (!d || d.status !== 0) throw new Error();
                var seen = {};
                items.forEach(function(it) { seen[it.PhotoId] = true; });
                var fresh = (d.items || []).filter(function(it) { return !seen[it.PhotoId]; });
                var first = items.length;
                items = items.concat(fresh);
                state.HasMore = !!d.hasMore;
                state.NextOffset = d.nextOffset;
                more.disabled = false;
                render();
                var next = grid.children[first];
                if (next) next.querySelector('a').focus();
            })
            .catch(function() {
                more.disabled = false;
                gid('pn-ap-error').textContent = 'Could not load more. Please try again.';
                gid('pn-ap-error').hidden = false;
            });
    }
    function drop(id) {
        var n = items.length;
        items = items.filter(function(it) { return +it.PhotoId !== id; });
        if (items.length === n) return;
        state.Total = Math.max(0, state.Total - 1);
        state.NextOffset = Math.max(0, state.NextOffset - 1);   // the next page shifted up
    }

    more.addEventListener('click', loadMore);
    function onAct(list, run) {
        if (!list) return;
        list.addEventListener('click', function(e) {
            var b = e.target.closest('button[data-act]');
            if (b) run(b);
        });
    }
    onAct(pendingGrid, answer);
    onAct(grid, hideOrShow);
    onAct(hiddenGrid, hideOrShow);
    if (gid('pn-ap-add')) {
        gid('pn-ap-add').addEventListener('click', function() {
            this.focus();
            api.dialog('portfolio', 0, function() { window.location.reload(); }, { owner: { MundaneId: owner, Persona: state.Persona } });
        });
    }
    function byId(list, id) {
        return list.filter(function(x) { return +x.PhotoId === id; })[0];
    }
    function ownerTagged(it) {
        return (it.Artisans || []).some(function(a) { return +a.MundaneId === owner; });
    }
    function unhide(it) {
        hidden = hidden.filter(function(x) { return x !== it; });
        hiddenCount = Math.max(0, hiddenCount - 1);
    }
    // One change to an item, by the list it is in.
    function changePending(it, d) {
        // Approve, Remove (untag) and Delete all end the wait.
        if (d.type !== 'edit') pending = pending.filter(function(x) { return x !== it; });
        if (d.type === 'approve') addApproved(it);
    }
    function changeHidden(it, d) {
        if (d.type === 'edit' && d.photo) {
            Object.assign(it, d.photo);
            if (!ownerTagged(it)) unhide(it);
        } else if (d.type === 'show' || d.type === 'delete' || (d.type === 'untag' && +d.mundaneId === owner)) {
            unhide(it);
            if (d.type === 'show') insert(it);
        }
    }
    function changeItem(it, d) {
        if (d.type === 'delete') {
            drop(d.photoId);
        } else if (d.type === 'hide') {
            drop(d.photoId);
            hidden.push(it);
            hidden.sort(function(a, b) { return before(a, b) ? -1 : 1; });
            hiddenCount++;
        } else if (d.type === 'untag') {
            if (+d.mundaneId === owner) {
                drop(d.photoId);
            } else {
                it.Artisans = (it.Artisans || []).filter(function(a) { return +a.MundaneId !== +d.mundaneId; });
                it.ViewerIsArtisan = false;
            }
        } else if (d.photo) {
            Object.assign(it, d.photo);
            if (d.madeFor !== undefined) {
                it.MadeFor = d.madeFor ? { MundaneId: d.madeFor.MundaneId, Persona: d.madeFor.Persona } : null;
                // "For X" says nothing on X's own page.
                var other = d.madeFor && +d.madeFor.MundaneId !== owner;
                it.Context = it.Context || {};
                it.Context.ForId = other ? d.madeFor.MundaneId : 0;
                it.Context.ForPersona = other ? d.madeFor.Persona : '';
            }
            if (!ownerTagged(it)) drop(d.photoId);
        }
    }
    // Delete / edit / remove tag, from the grid or from the award modal, the answers
    // to waiting tags, and hide / show.
    document.addEventListener('orn:photos-changed', function(e) {
        var d = e.detail, it;
        if (d.type === 'upload') return;
        if ((it = byId(pending, d.photoId))) changePending(it, d);
        else if ((it = byId(hidden, d.photoId))) changeHidden(it, d);
        else if ((it = byId(items, d.photoId))) changeItem(it, d);
        else return;
        render();
    });
    render();
})();
