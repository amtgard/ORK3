/* ===========================================================
 * Artisan Portfolio page (revised-frontend/Playernew_portfolio.tpl): the card grid,
 * "Show more" and the owner's "Add photo". The photo itself (thumbnail, credit,
 * delete / tag / untag controls, dialogs) is award-photos.js; this file only adds
 * the "For X" and award lines and keeps the grid in step with changes.
 * =========================================================== */
(function() {
    var data = document.getElementById('pn-ap-data');
    var api = window.ornAwardPhotos;
    if (!data || !api) return;
    var state = JSON.parse(data.textContent);
    var uir = document.getElementById('pn-award-info-overlay').getAttribute('data-uir') || '/orkui/';
    var owner = +state.MundaneId;
    var items = state.Items || [];
    var esc = api.esc;
    function gid(id) { return document.getElementById(id); }
    var grid = gid('pn-ap-grid'), more = gid('pn-ap-more');

    function date(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
        if (!m || !+m[1]) return '';
        return new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    }
    function card(it, i) {
        var c = it.Context || {};
        var meta = '';
        if (c.ForPersona) {
            meta += '<div>For ' + (+c.ForId > 0 ? '<a href="' + uir + 'Player/profile/' + (+c.ForId) + '">' + esc(c.ForPersona) + '</a>' : esc(c.ForPersona)) + '</div>';
        }
        if (c.AwardName && +c.AwardsId > 0) {
            meta += '<div><button type="button" class="pn-ai-link pn-award-info-btn" data-awards-id="' + (+c.AwardsId) + '" data-award-name="' + esc(c.AwardName) + '">'
                + '<i class="fas fa-info-circle" aria-hidden="true"></i> ' + esc(c.AwardName) + '</button></div>';
        }
        if (date(c.Date)) meta += '<div class="pn-photo-optional">' + esc(date(c.Date)) + '</div>';
        return '<li class="pn-card pn-ai-work">'
            + api.figure(it, i, state.Total, 'portfolio', { label: 'With', exclude: owner, fixed: it.ViewerCanDelete && it.Kind === 'portfolio' ? owner : 0 })
            + (meta ? '<div class="pn-ai-work-meta">' + meta + '</div>' : '')
            + '</li>';
    }
    function render() {
        grid.innerHTML = items.map(card).join('');
        gid('pn-ap-count').textContent = state.Total + (state.Total === 1 ? ' item' : ' items');
        gid('pn-ap-empty').hidden = state.Total > 0;
        more.hidden = !state.HasMore;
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
    if (gid('pn-ap-add')) {
        gid('pn-ap-add').addEventListener('click', function() {
            this.focus();
            api.dialog('portfolio', 0, function() { window.location.reload(); }, { owner: { MundaneId: owner, Persona: state.Persona } });
        });
    }
    // Delete / edit tags / remove my tag, from the grid or from the award modal.
    document.addEventListener('orn:photos-changed', function(e) {
        var d = e.detail;
        if (d.type === 'upload') return;
        var it = items.filter(function(x) { return +x.PhotoId === d.photoId; })[0];
        if (!it) return;
        if (d.type === 'delete') {
            drop(d.photoId);
        } else if (d.type === 'untag') {
            if (api.viewer === owner) {
                drop(d.photoId);
            } else {
                it.Artisans = (it.Artisans || []).filter(function(a) { return +a.MundaneId !== api.viewer; });
                it.ViewerIsArtisan = false;
            }
        } else if (d.photo) {
            Object.keys(d.photo).forEach(function(k) { it[k] = d.photo[k]; });
            if (!(it.Artisans || []).some(function(a) { return +a.MundaneId === owner; })) drop(d.photoId);
        }
        render();
    });
    render();
})();
