/* ===========================================================
 * Award Info modal — the shared (i) "award details" dialog.
 *
 * Markup: revised-frontend/_award_info_modal.tpl (included once per page by the
 * player profile, the Kingdom and Park profiles and the Recommendations Manager).
 * Any element with class .pn-award-info-btn and data-awards-id (plus an optional
 * data-award-name) opens it: the Awards/Titles rows on a profile and the granted
 * rows of the closed-recs panels / Recs Manager. Programmatic:
 *   window.ornAwardInfo.open(awardsId, awardName, triggerEl)
 *
 * Every viewer. Lazily fetches PlayerAjax/award_info/{AwardsId} (filtered for the
 * session user server-side) and caches each answer for the page's life. No jQuery
 * and no page config object: the Recs Manager loads neither revised.js nor a
 * *Config, so the base URL comes from the overlay's data-uir.
 * =========================================================== */
(function() {
    if (window.ornAwardInfo) return;   // guard a double include
    function gid(id) { return document.getElementById(id); }
    var ov = gid('pn-award-info-overlay');
    if (!ov) return;
    var uir = ov.getAttribute('data-uir') || '/orkui/';
    // The Recs Manager renders the overlay in its own modal shell, which is shown and
    // hidden by the [hidden] attribute rather than the .pn-open class.
    var toggleHidden = ov.getAttribute('data-ai-toggle-hidden') === '1';
    var cache = {};
    var lastTrigger = null;
    var currentId = 0;
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function fmtDate(s) {
        if (!s || /^0000/.test(s)) return '';
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s);
        if (!m) return esc(s);
        var d = new Date(+m[1], +m[2] - 1, +m[3]);
        return esc(d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }));
    }
    function person(id, name) {
        if (!name) return '';
        return id > 0
            ? '<a href="' + uir + 'Player/profile/' + (+id) + '">' + esc(name) + '</a>'
            : esc(name);
    }
    function section(icon, title, inner) {
        return '<section class="pn-ai-section"><h4 class="pn-ai-h"><i class="fas ' + icon + '"></i> ' + title + '</h4>' + inner + '</section>';
    }
    function empty(text) { return '<p class="pn-ai-empty">' + text + '</p>'; }

    // ---- Photos (scroll / award photos) -------------------------------------
    // Every user string is esc()'d; URLs come from the server payload but are
    // still attribute-escaped. Controls only render for a logged-in viewer
    // (data-csrf is empty for anonymous).
    var csrf = ov.getAttribute('data-csrf') || '';
    var viewerId = parseInt(ov.getAttribute('data-uid'), 10) || 0;
    var MAX_PHOTOS = 4, UPLOAD_LIMIT = 950 * 1024;
    var fileInput = null;
    function photoThumbs(photos, group, canDelete) {
        if (!photos || !photos.length) return '';
        var h = '<div class="pn-ai-photos">';
        photos.forEach(function(p) {
            var cap = p.Caption || '';
            var del = (viewerId > 0 && p.ViewerCanDelete)
                ? '<button type="button" class="pn-ai-photo-del" data-photo-id="' + (+p.PhotoId) + '" aria-label="Delete photo" title="Delete photo">&times;</button>' : '';
            h += '<figure class="pn-ai-photo">'
                + '<a class="pn-ai-photo-thumb" href="' + esc(p.Url) + '" data-full="' + esc(p.Url) + '" data-caption="' + esc(cap) + '" data-group="' + esc(group) + '" target="_blank" rel="noopener">'
                + '<img src="' + esc(p.SmallUrl || p.Url) + '" alt="' + esc(cap) + '" loading="lazy"></a>'
                + del
                + (cap ? '<figcaption class="pn-ai-photo-cap">' + esc(cap) + '</figcaption>' : '')
                + '</figure>';
        });
        return h + '</div>';
    }
    // The shell's own button look: .rm-btn on the Recommendations Manager (which does
    // not load revised.css), .pn-btn everywhere else.
    var addBtnClass = ov.classList.contains('rm-modal-overlay') ? 'rm-btn rm-btn-ghost' : 'pn-btn pn-btn-secondary pn-btn-sm';
    function addBtn(kind, id) {
        return '<button type="button" class="pn-ai-photo-add ' + addBtnClass + '" data-kind="' + kind + '" data-id="' + (+id) + '"><i class="fas fa-camera"></i> Add photo</button>';
    }
    function renderAwardPhotos(info) {
        var photos = info.Photos || [];
        var canAdd = !!info.CanAddPhoto && csrf && photos.length < MAX_PHOTOS;
        if (!photos.length && !canAdd) return '';
        return section('fa-camera', 'Photos',
            photoThumbs(photos, 'award-' + (+info.AwardsId), !!info.CanDeletePhotos)
            + (canAdd ? '<div class="pn-ai-photo-actions">' + addBtn('award', info.AwardsId) + '</div>' : ''));
    }
    function photoError(host, msg) {
        var el = host.querySelector('.pn-ai-photo-error');
        if (!el) { el = document.createElement('p'); el.className = 'pn-ai-empty pn-ai-error pn-ai-photo-error'; host.appendChild(el); }
        el.textContent = msg;
    }
    function post(url, fd, cb) {
        fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (!d || d.status !== 0) throw new Error((d && d.error) || 'Request failed');
                cb(null, d);
            })
            .catch(function(err) { cb(err.message || 'Request failed'); });
    }
    function sendPhoto(kind, id, blob, name, caption, cb) {
        var fd = new FormData();
        fd.append('Kind', kind);
        fd.append('Id', id);
        fd.append('Caption', caption || '');
        fd.append('Photo', blob, name || 'photo.jpg');
        post(uir + 'PlayerAjax/award_photo_upload', fd, cb);
    }
    // Pick a file, shrink it under the proxy's 1MB body limit, upload it.
    // cb(err, data) runs after the upload; err is a string.
    function pickAndUpload(kind, id, cb) {
        if (!fileInput) {
            fileInput = document.createElement('input');
            fileInput.type = 'file';
            fileInput.accept = 'image/jpeg,image/png';
            fileInput.style.display = 'none';
            document.body.appendChild(fileInput);
        }
        fileInput.value = '';
        fileInput.onchange = function() {
            var f = fileInput.files && fileInput.files[0];
            if (!f) return;
            var caption = window.prompt('Caption (optional, up to 140 characters):', '');
            if (caption === null) return;
            caption = caption.substring(0, 140);
            var go = function(blob) { sendPhoto(kind, id, blob, f.name, caption, cb); };
            if (f.size > UPLOAD_LIMIT && typeof window.resizeImageToLimit === 'function') {
                window.resizeImageToLimit(f, UPLOAD_LIMIT, go, function(m) { cb(m || 'Could not resize image.'); });
            } else if (f.size > UPLOAD_LIMIT) {
                cb('That image is too large (limit about 1 MB).');
            } else {
                go(f);
            }
        };
        fileInput.click();
    }
    function deletePhoto(photoId, cb) {
        var fd = new FormData();
        fd.append('PhotoId', photoId);
        post(uir + 'PlayerAjax/award_photo_delete', fd, cb);
    }

    function renderRecs(info) {
        if (!info.RecsShown) {
            return section('fa-thumbs-up', 'Recommendations', empty(info.RecsWithheld === 'login'
                ? 'Sign in to see the recommendations behind this award.'
                : 'This kingdom keeps its recommendations private.'));
        }
        var recs = info.Recommendations || [];
        if (!recs.length) return section('fa-thumbs-up', 'Recommendations', empty('No recommendations on record for this award.'));
        var html = '<ul class="pn-ai-recs">';
        recs.forEach(function(r) {
            var who = r.IsAnonymous ? '<span class="pn-ai-anon">Anonymous</span>' : (person(r.RecommendedById, r.RecommendedBy) || '<span class="pn-ai-anon">Unknown</span>');
            var seconds = r.Seconds > 0
                ? '<span class="pn-ai-seconds" data-tip="Players who seconded this recommendation"><i class="fas fa-user-plus"></i> ' + (+r.Seconds) + '</span>'
                : '';
            html += '<li class="pn-ai-rec">'
                + '<div class="pn-ai-rec-head"><span class="pn-ai-rec-who">' + who + '</span>'
                + '<span class="pn-ai-rec-meta">' + fmtDate(r.DateRecommended) + seconds + '</span></div>'
                + (r.Reason ? '<div class="pn-ai-rec-reason">' + esc(r.Reason) + '</div>' : '')
                + photoThumbs(r.Photos, 'rec-' + (+r.RecommendationsId), false)
                + (r.ViewerCanAddPhoto && csrf ? '<div class="pn-ai-photo-actions">' + addBtn('rec', r.RecommendationsId) + '</div>' : '')
                + '</li>';
        });
        return section('fa-thumbs-up', 'Recommendations', html + '</ul>');
    }

    function row(label, value) {
        return value ? '<div class="pn-ai-row"><span class="pn-ai-label">' + label + '</span><span class="pn-ai-value">' + value + '</span></div>' : '';
    }
    function renderCourt(info) {
        var c = info.Court;
        if (!c) return section('fa-gavel', 'Court', empty('No court record for this award.'));
        var where = c.EventName || c.ParkName || c.KingdomName || '';
        var courtLink = '<a href="' + uir + 'Reports/court&CourtId=' + (+c.CourtId) + '">' + esc(c.CourtName || 'Court') + '</a>';
        var html = '<div class="pn-ai-rows">'
            + row('Court', courtLink)
            + row('Date', fmtDate(c.CourtDate))
            + row('Where', esc(where))
            + row('Given by', person(c.GivenById, c.GivenBy));
        if (c.Scroll && c.Scroll.Maker) html += row('Scroll', person(c.Scroll.MakerId, c.Scroll.Maker));
        if (c.Regalia && c.Regalia.Maker) html += row('Regalia', person(c.Regalia.MakerId, c.Regalia.Maker));
        (c.Artisans || []).forEach(function(a) {
            html += row(esc(a.Contribution || 'Artisan'), person(a.MundaneId, a.Persona));
        });
        html += '</div>';
        if (c.Citation) {
            html += '<blockquote class="pn-ai-citation">' + esc(c.Citation) + '</blockquote>';
        }
        return section('fa-gavel', 'Court', html);
    }
    // The court line's private notes. The server sends InternalNote only to a
    // viewer who manages the conferring court (the Court Planner's gate), so its
    // absence is the whole check here; nobody else gets the key.
    function renderInternalNote(info) {
        var c = info.Court;
        if (!c || !c.InternalNote) return '';
        var d = /^(\d{4})-(\d{2})-(\d{2})/.exec(c.CourtDate || '');
        var date = d && +d[1] ? (+d[2]) + '/' + (+d[3]) + '/' + d[1] : '';
        var source = '<span class="pn-ai-internal-court">' + esc(c.CourtName || 'Court') + '</span>' + (date ? ' - ' + date : '');
        return section('fa-eye-slash', 'Officer Only',
            '<div class="pn-ai-internal-h">Internal Notes from Court Plan</div>'
            + '<div class="pn-ai-internal-note">'
            + '<div class="pn-ai-internal-source">' + source + '</div>'
            + '<div class="pn-ai-internal-text">' + esc(c.InternalNote) + '</div>'
            + '</div>'
            + '<p class="pn-ai-note">Court managers only. Not shown on the court report or to the recipient.</p>');
    }
    // Print state for EVERY award (not only finalized-court ones). "Not printed
    // yet" is only news to someone who could print it, so others see nothing.
    function renderScroll(info) {
        if (info.PrintedWithScrollery) {
            var when = fmtDate(info.LastPrintedAt);
            return section('fa-scroll', 'Scroll', '<p class="pn-ai-scroll-state"><i class="fas fa-print"></i> Printed with Scrollery'
                + (when ? ' on ' + when : '') + '</p>');
        }
        return info.CanPrint ? section('fa-scroll', 'Scroll', empty('Not printed yet.')) : '';
    }
    // The footer's View/Print links, for viewers the render route will serve.
    function setScrollLinks(info) {
        var view = gid('pn-award-info-view'), print = gid('pn-award-info-print');
        if (!view || !print) return;
        var id = info ? parseInt(info.AwardsId, 10) : 0;
        var show = !!(info && info.CanPrint && id > 0);
        if (show) {
            var base = uir + 'Scrollery/render&awards=' + id;
            view.href = base;
            print.href = base + '&print=1';
        } else {
            view.removeAttribute('href');
            print.removeAttribute('href');
        }
        view.style.display = show ? '' : 'none';
        print.style.display = show ? '' : 'none';
    }

    function render(info, name) {
        // Title here, not only on fetch, so a reopen from cache keeps its rank.
        if (info.IsLadder && info.Rank > 0) {
            gid('pn-award-info-name').textContent = (name || info.AwardName) + ' · Rank ' + info.Rank;
        }
        gid('pn-award-info-body').innerHTML = renderRecs(info) + renderAwardPhotos(info) + renderCourt(info) + renderInternalNote(info) + renderScroll(info);
        setScrollLinks(info);
    }
    function isOpen() { return ov.classList.contains('pn-open'); }
    function open(awardsId, name, trigger) {
        var id = parseInt(awardsId, 10);
        if (!id) return;
        lastTrigger = trigger || null;
        name = name || '';
        gid('pn-award-info-name').textContent = name || 'Award Details';
        var body = gid('pn-award-info-body');
        ov.classList.add('pn-open');
        if (toggleHidden) ov.hidden = false;
        ov.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        gid('pn-award-info-close-btn').focus();
        currentId = id;
        if (cache[id]) { render(cache[id], name); return; }
        setScrollLinks(null);
        body.innerHTML = '<p class="pn-ai-empty"><i class="fas fa-spinner fa-spin"></i> Loading…</p>';
        fetch(uir + 'PlayerAjax/award_info/' + id, { credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (!d || d.status !== 0 || !d.info) throw new Error((d && d.error) || 'Could not load details');
                cache[id] = d.info;
                // A slow answer for a row the user has since moved off must not
                // land in (and point the print links of) another award's modal.
                if (currentId !== id) return;
                if (isOpen()) render(d.info, name);
            })
            .catch(function(err) {
                if (currentId !== id) return;
                body.innerHTML = '<p class="pn-ai-empty pn-ai-error">' + esc(err.message || 'Could not load details') + '</p>';
            });
    }
    function close() {
        if (!isOpen()) return;
        ov.classList.remove('pn-open');
        if (toggleHidden) ov.hidden = true;
        ov.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        if (lastTrigger && document.body.contains(lastTrigger)) lastTrigger.focus();
    }
    // Delegated, so rows rendered later (lazy panels, infinite scroll) need no wiring.
    document.addEventListener('click', function(e) {
        var btn = e.target.closest ? e.target.closest('.pn-award-info-btn') : null;
        if (!btn) return;
        e.preventDefault();
        open(btn.getAttribute('data-awards-id'), btn.getAttribute('data-award-name'), btn);
    });
    // Photo add / delete, delegated on the body (it is re-rendered). A success drops
    // the cached answer and refetches so every list reflects the server.
    function refresh() {
        var id = currentId, nm = gid('pn-award-info-name').textContent;
        delete cache[id];
        open(id, nm, lastTrigger);
    }
    gid('pn-award-info-body').addEventListener('click', function(e) {
        var add = e.target.closest ? e.target.closest('.pn-ai-photo-add') : null;
        var del = e.target.closest ? e.target.closest('.pn-ai-photo-del') : null;
        if (add) {
            var host = add.parentNode;
            add.disabled = true;
            pickAndUpload(add.getAttribute('data-kind'), add.getAttribute('data-id'), function(err) {
                if (err) { add.disabled = false; photoError(host, err); return; }
                refresh();
            });
            // A cancelled file dialog fires no event; re-enable on focus return.
            window.addEventListener('focus', function f() { window.removeEventListener('focus', f); setTimeout(function() { add.disabled = false; }, 600); });
        } else if (del) {
            if (!window.confirm('Delete this photo?')) return;
            del.disabled = true;
            deletePhoto(del.getAttribute('data-photo-id'), function(err) {
                if (err) { del.disabled = false; photoError(del.closest('.pn-ai-section') || gid('pn-award-info-body'), err); return; }
                refresh();
            });
        }
    });
    gid('pn-award-info-close-btn').addEventListener('click', close);
    gid('pn-award-info-done').addEventListener('click', close);
    // Printing logs the scroll, so the cached "Not printed yet" goes stale:
    // the next open refetches.
    if (gid('pn-award-info-print')) {
        gid('pn-award-info-print').addEventListener('click', function() { delete cache[currentId]; });
    }
    var downOnSelf = false;
    ov.addEventListener('mousedown', function(e) { downOnSelf = (e.target === this); });
    ov.addEventListener('click', function(e) { if (downOnSelf && e.target === this) close(); });
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' || e.keyCode === 27) close();
    });

    window.ornAwardInfo = { open: open, close: close };
    // Shared with the player profile's Recommendations tab.
    window.ornAwardPhotos = { thumbs: photoThumbs, addButton: addBtn, pickAndUpload: pickAndUpload, remove: deletePhoto, esc: esc };
})();
