/* ===========================================================
 * Artisan Portfolio page (revised-frontend/Playernew_portfolio.tpl): the card grid,
 * the tags waiting for approval, "Show more" and the owner's "Add photo". The photo
 * itself (thumbnail, credit, delete / edit / untag controls, dialogs) is
 * award-photos.js; this file only adds the "For X" and award lines, Approve /
 * Remove, and keeps both lists in step with changes.
 * =========================================================== */
(function() {
    var data = document.getElementById('pn-ap-data');
    var api = window.ornAwardPhotos;
    if (!data || !api) return;
    var state = JSON.parse(data.textContent);
    var uir = document.getElementById('pn-award-info-overlay').getAttribute('data-uir') || '/orkui/';
    var owner = +state.MundaneId;
    var items = state.Items || [];
    var pending = state.Pending || [];
    var esc = api.esc;
    function gid(id) { return document.getElementById(id); }
    var grid = gid('pn-ap-grid'), more = gid('pn-ap-more');
    var waiting = gid('pn-ap-pending-grid');   // absent when nothing waits for this viewer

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
    function card(it, i) {
        return '<li class="pn-card pn-ai-work">'
            + api.figure(it, i, state.Total, 'portfolio', { label: 'With', exclude: owner, legend: owner })
            + meta(it) + '</li>';
    }
    function pendingCard(it, i) {
        var id = +it.PhotoId;
        var what = esc(it.Caption || 'photo ' + (i + 1));
        return '<li class="pn-card pn-ai-work" data-pending="' + id + '">'
            + api.figure(it, i, pending.length, 'pending', { label: 'With', exclude: owner, plain: true })
            + meta(it)
            + '<div class="pn-ai-work-actions">'
            + '<button type="button" class="pn-btn pn-btn-primary pn-btn-sm" data-act="approve" data-id="' + id + '" aria-label="Approve ' + what + '"><i class="fas fa-check" aria-hidden="true"></i> Approve</button>'
            + '<button type="button" class="pn-btn pn-btn-secondary pn-btn-sm" data-act="remove" data-id="' + id + '" aria-label="Remove tag from ' + what + '">Remove</button>'
            + '</div></li>';
    }
    function renderPending() {
        if (!waiting) return;
        waiting.innerHTML = pending.map(pendingCard).join('');
        gid('pn-ap-pending').hidden = !pending.length;
    }
    // Approve / Remove on a waiting photo. A Legend's manager acts for the Legend.
    function answer(btn) {
        var id = +btn.getAttribute('data-id');
        var approve = btn.getAttribute('data-act') === 'approve';
        if (!approve && !window.confirm(state.IsOwn
            ? 'Remove your tag from this photo? Nobody else will be able to tag you on it again.'
            : 'Remove ' + state.Persona + '\u2019s tag from this photo? It will stay removed.')) return;
        var li = btn.closest('li');
        var buttons = li.querySelectorAll('button[data-act]');
        var fields = [['PhotoId', id]];
        if (api.viewer !== owner) fields.push(['MundaneId', owner]);
        function busy(on) { Array.prototype.forEach.call(buttons, function(b) { b.disabled = on; }); }
        busy(true);
        api.post(approve ? 'award_photo_approve_tag' : 'award_photo_untag_me', fields, function(err) {
            if (err) { busy(false); api.showError(li, err); return; }
            var at = Array.prototype.indexOf.call(waiting.children, li);
            api.changed(approve ? 'approve' : 'untag', id, null, { mundaneId: owner });
            gid('pn-ap-status').textContent = approve ? 'Approved. It is now in the portfolio.' : 'Tag removed.';
            var next = waiting.children[Math.min(at, waiting.children.length - 1)];
            var to = next ? next.querySelector('button[data-act="approve"]') : grid.querySelector('a');
            if (to) to.focus();
        });
    }
    // An approved item takes its place in the grid (newest first).
    function admit(it) {
        delete it.TaggedBy;
        it.Artisans = (it.Artisans || []).concat({ MundaneId: owner, Persona: state.Persona });
        it.PendingArtisans = (it.PendingArtisans || []).filter(function(a) { return +a.MundaneId !== owner; });
        it.ViewerIsArtisan = it.ViewerIsArtisan || api.viewer === owner;
        it.ViewerCanUntagLegend = !state.IsOwn;
        var at = 0;
        while (at < items.length && String(items[at].CreatedAt) >= String(it.CreatedAt)) at++;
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
    if (waiting) {
        waiting.addEventListener('click', function(e) {
            var b = e.target.closest('button[data-act]');
            if (b) answer(b);
        });
    }
    if (gid('pn-ap-add')) {
        gid('pn-ap-add').addEventListener('click', function() {
            this.focus();
            api.dialog('portfolio', 0, function() { window.location.reload(); }, { owner: { MundaneId: owner, Persona: state.Persona } });
        });
    }
    // Delete / edit / remove tag, from the grid or from the award modal, and the
    // answers to waiting tags.
    document.addEventListener('orn:photos-changed', function(e) {
        var d = e.detail;
        if (d.type === 'upload') return;
        var wait = pending.filter(function(x) { return +x.PhotoId === d.photoId; })[0];
        if (wait) {
            // Approve, Remove (untag) and Delete all end the wait.
            if (d.type !== 'edit') pending = pending.filter(function(x) { return x !== wait; });
            if (d.type === 'approve') admit(wait);
            render();
            return;
        }
        var it = items.filter(function(x) { return +x.PhotoId === d.photoId; })[0];
        if (!it) return;
        if (d.type === 'delete') {
            drop(d.photoId);
        } else if (d.type === 'untag') {
            if (+d.mundaneId === owner) {
                drop(d.photoId);
            } else {
                it.Artisans = (it.Artisans || []).filter(function(a) { return +a.MundaneId !== +d.mundaneId; });
                it.ViewerIsArtisan = false;
            }
        } else if (d.photo) {
            Object.keys(d.photo).forEach(function(k) { it[k] = d.photo[k]; });
            if (d.madeFor !== undefined) {
                it.MadeFor = d.madeFor ? { MundaneId: d.madeFor.MundaneId, Persona: d.madeFor.Persona } : null;
                // "For X" says nothing on X's own page.
                var other = d.madeFor && +d.madeFor.MundaneId !== owner;
                it.Context = it.Context || {};
                it.Context.ForId = other ? d.madeFor.MundaneId : 0;
                it.Context.ForPersona = other ? d.madeFor.Persona : '';
            }
            if (!(it.Artisans || []).some(function(a) { return +a.MundaneId === owner; })) drop(d.photoId);
        }
        render();
    });
    render();
})();
