/* ===========================================================
 * Award photos: ALL of the client code for scroll / award photos.
 *
 * Loaded by revised-frontend/_award_info_modal.tpl before award-info-modal.js, and
 * consumed by that script, revised.js (the recommend modals), the player profile's
 * Recommendations tab, the Recommendations Manager and the Artisan Portfolio page.
 * The base URL, CSRF token, viewer, kingdom and field limits come from the modal
 * overlay's data attributes (an anonymous viewer has an empty token, so no
 * upload/delete/tag control is drawn).
 *
 * The delete, edit-photo and remove-tag buttons are handled HERE for every page.
 * After any change `orn:photos-changed` fires on document with
 * { type: 'upload'|'delete'|'edit'|'untag'|'approve', photoId, photo } (plus
 * madeFor after an edit that changed it, mundaneId after untag / approve) so pages
 * can refresh. The portfolio page adds 'hide' and 'show'.
 *
 * No jQuery. Image lightbox: award-photo-lightbox.js. Styles: style/award-info.css.
 * The server emits the same thumbnail markup as thumbs() in _rec_photos.tpl.
 * =========================================================== */
(function() {
    if (window.ornAwardPhotos) return;   // guard a double include
    function gid(id) { return document.getElementById(id); }
    var ov = gid('pn-award-info-overlay');
    if (!ov) return;
    var uir = ov.getAttribute('data-uir') || '/orkui/';
    var csrf = ov.getAttribute('data-csrf') || '';
    var rmShell = ov.classList.contains('rm-modal-overlay');
    var viewer = parseInt(ov.getAttribute('data-viewer'), 10) || 0;
    var kingdom = parseInt(ov.getAttribute('data-kid'), 10) || 0;
    var MAX_ARTISANS = parseInt(ov.getAttribute('data-max-artisans'), 10);
    var CAPTION_MAX = parseInt(ov.getAttribute('data-caption-max'), 10);
    var NOTE_MAX = parseInt(ov.getAttribute('data-note-max'), 10);
    // nginx caps request bodies near 1 MB, so anything bigger is shrunk first.
    var UPLOAD_LIMIT = 950 * 1024;
    var TYPES = ['image/jpeg', 'image/png'];

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    // The shell's own button: .rm-btn on the Recommendations Manager (which does not
    // load revised.css), .pn-btn everywhere else.
    function btnClass(primary) {
        if (rmShell) return 'rm-btn ' + (primary ? 'rm-btn-primary' : 'rm-btn-ghost');
        return 'pn-btn ' + (primary ? 'pn-btn-primary' : 'pn-btn-secondary');
    }

    // [{MundaneId, Persona, Note}] as links to their Artisan Portfolios, comma
    // separated, each followed by what they made: "Jennifer (surcoat)".
    function people(list) {
        return list.map(function(a) {
            return '<a href="' + uir + 'Player/portfolio/' + (+a.MundaneId) + '">' + esc(a.Persona) + '</a>'
                + (a.Note ? ' (' + esc(a.Note) + ')' : '');
        }).join(', ');
    }
    // One photo: thumbnail, controls, caption and credit. Every user string is esc()'d;
    // URLs come from the server payload but are still attribute-escaped. group ties
    // the thumbnails the lightbox steps through. opts: label (credit prefix),
    // exclude (id left out of the credit), legend (id whose tag ViewerCanUntagLegend removes), plain (no controls).
    function figure(p, i, n, group, opts) {
        opts = opts || {};
        var cap = p.Caption || '';
        var name = 'Photo ' + (i + 1) + ' of ' + n;
        var tags = p.Artisans || [];
        var shown = tags.filter(function(a) { return +a.MundaneId !== opts.exclude; });
        var pending = p.PendingArtisans || [];
        var controls = csrf && !opts.plain;
        var id = +p.PhotoId;
        var h = '<figure class="pn-ai-photo" data-photo-id="' + id + '">'
            + '<a class="pn-ai-photo-thumb" href="' + esc(p.Url) + '" data-full="' + esc(p.Url) + '" data-caption="' + esc(cap) + '" data-group="' + esc(group) + '"'
            + (tags.length ? ' data-artisans="' + esc(JSON.stringify(tags)) + '"' : '')
            + (cap ? '' : ' aria-label="' + name + '"') + ' target="_blank" rel="noopener">'
            + '<img src="' + esc(p.SmallUrl || p.Url) + '" alt="' + esc(cap || name) + '" loading="lazy"></a>';
        if (controls && p.ViewerCanDelete) {
            // No Artisans key (an older cached row) means the set is unknown: saving
            // from it would wipe the tags, so no edit button.
            if (p.Artisans) {
                h += '<button type="button" class="pn-ai-photo-tag" data-photo-id="' + id + '" data-edit="' + esc(JSON.stringify(editData(p))) + '"'
                    + ' aria-label="Edit photo" title="Edit photo"><i class="fas fa-pencil-alt" aria-hidden="true"></i></button>';
            }
            h += '<button type="button" class="pn-ai-photo-del" data-photo-id="' + id + '" aria-label="Delete photo" title="Delete photo">&times;</button>';
        }
        if (cap) h += '<figcaption class="pn-ai-photo-cap">' + esc(cap) + '</figcaption>';
        if (shown.length) h += '<div class="pn-ai-photo-by">' + (opts.label || 'Made by') + ' ' + people(shown) + '</div>';
        if (controls && pending.length) h += '<div class="pn-ai-photo-by">Waiting for approval: ' + people(pending) + '</div>';
        if (controls && p.ViewerCanUntagLegend) {
            h += '<button type="button" class="pn-ai-link pn-ai-photo-untag" data-photo-id="' + id + '" data-mundane-id="' + (+opts.legend) + '">Remove tag</button>';
        } else if (controls && !p.ViewerCanDelete && p.ViewerIsArtisan) {
            h += '<button type="button" class="pn-ai-link pn-ai-photo-untag" data-photo-id="' + id + '">Remove my tag</button>';
        }
        return h + '</figure>';
    }
    // What the "Edit photo" dialog starts from. A key is present only for a field
    // this viewer may change: caption (the uploader), madeFor (a direct upload).
    function editData(p) {
        var d = { artisans: everyone(p) };
        if (p.ViewerCanEditCaption) d.caption = p.Caption || '';
        if (p.OwnerId) {
            d.owner = +p.OwnerId;
            d.madeFor = p.MadeFor || null;
        }
        return d;
    }
    // Every tag of a payload, the waiting ones marked.
    function everyone(p) {
        return (p.Artisans || []).concat((p.PendingArtisans || []).map(function(a) {
            return { MundaneId: a.MundaneId, Persona: a.Persona, Note: a.Note, pending: true };
        }));
    }
    function thumbs(photos, group) {
        if (!photos || !photos.length) return '';
        return '<div class="pn-ai-photos">' + photos.map(function(p, i) {
            return figure(p, i, photos.length, group);
        }).join('') + '</div>';
    }
    function changed(type, photoId, photo, more) {
        var detail = Object.assign({ type: type, photoId: +photoId || 0, photo: photo || null }, more);
        document.dispatchEvent(new CustomEvent('orn:photos-changed', { detail: detail }));
    }

    function typeError(file) {
        return TYPES.indexOf(file.type) === -1 ? 'That file is not a JPEG or PNG image. Please choose a JPEG or PNG.' : '';
    }
    // Make a chosen file uploadable. ok(blob) gets the file untouched when it is
    // already small enough; err(message) otherwise.
    function prepare(file, ok, err) {
        var bad = typeError(file);
        if (bad) { err(bad); return; }
        if (file.size <= UPLOAD_LIMIT) { ok(file); return; }
        if (typeof window.resizeImageToLimit !== 'function') { err('That image is too large (limit about 1 MB).'); return; }
        window.resizeImageToLimit(file, UPLOAD_LIMIT, ok, function(m) { err(m || 'Could not resize image.'); });
    }

    function post(action, fields, cb) {
        var fd = new FormData();
        fields.forEach(function(f) { fd.append.apply(fd, f); });
        fetch(uir + 'PlayerAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } })
            .then(function(r) { return r.json().catch(function() { return null; }); })
            .then(function(d) {
                if (!d || d.status !== 0) { cb((d && d.error) || 'The request failed. Please try again.'); return; }
                cb(null, d);
            }, function() { cb('The request failed. Please check your connection and try again.'); });
    }
    // extra: { artisans: 'id,id' | null, notes: JSON | null, madeForId }. artisans is
    // sent only when the user changed the selection; absent, the server applies its
    // defaults.
    function upload(kind, id, blob, caption, cb, extra) {
        var fields = [
            ['Kind', kind], ['Id', id], ['Caption', caption || ''],
            ['Photo', blob, blob.type === 'image/png' ? 'photo.png' : 'photo.jpg']
        ];
        if (extra && typeof extra.artisans === 'string') fields.push(['Artisans', extra.artisans]);
        if (extra && extra.notes) fields.push(['ArtisanNotes', extra.notes]);
        if (extra && extra.madeForId) fields.push(['MadeForId', extra.madeForId]);
        post('award_photo_upload', fields, function(err, d) {
            cb(err, d);
            if (!err) changed('upload', d.photo && d.photo.PhotoId, d.photo);
        });
    }

    // An inline, announced error at the end of host.
    function showError(host, msg) {
        var el = host.querySelector('.pn-ai-photo-error');
        if (!el) {
            el = document.createElement('p');
            el.className = 'pn-ai-empty pn-ai-error pn-ai-photo-error';
            el.setAttribute('role', 'alert');
            host.appendChild(el);
        }
        el.textContent = msg;
    }
    // The delete and remove-tag buttons: confirm, post, announce. A data-mundane-id
    // names whose tag goes (a Legend's manager acting for them).
    function confirmPost(btn, ask, action, type) {
        var fig = btn.closest('.pn-ai-photo');
        var host = fig.parentNode.classList.contains('pn-ai-photos') ? fig.parentNode.parentNode : fig.parentNode;
        var id = btn.getAttribute('data-photo-id');
        var who = +btn.getAttribute('data-mundane-id') || 0;
        var fields = [['PhotoId', id]];
        if (who) fields.push(['MundaneId', who]);
        ask.run = function() {
            btn.disabled = true;
            post(action, fields, function(err) {
                if (err) { btn.disabled = false; showError(host, err); return; }
                changed(type, id, null, { mundaneId: who || viewer });
            });
        };
        confirmDialog(btn, ask);
    }
    document.addEventListener('click', function(e) {
        var b = e.target.closest ? e.target.closest('.pn-ai-photo-del, .pn-ai-photo-tag, .pn-ai-photo-untag') : null;
        if (!b) return;
        if (b.classList.contains('pn-ai-photo-del')) {
            confirmPost(b, { title: 'Delete photo', action: 'Delete', question: 'Delete this photo?' }, 'award_photo_delete', 'delete');
        } else if (b.classList.contains('pn-ai-photo-untag')) {
            confirmPost(b, { title: 'Remove tag', action: 'Remove', question: b.hasAttribute('data-mundane-id')
                ? 'Remove this Legend\u2019s tag? Their name comes off this photo everywhere and stays off. To only keep it out of their portfolio, use Hide there instead.'
                : 'Remove your tag? Your name comes off this photo everywhere, and nobody else will be able to tag you on it again. To keep the credit but leave it out of your Artisan Portfolio, use Hide there instead.' }, 'award_photo_untag_me', 'untag');
        } else {
            b.focus();   // the dialog returns focus here (Safari does not focus on click)
            editPhoto(b);
        }
    });

    function focusables(root) {
        return Array.prototype.filter.call(
            root.querySelectorAll('button, input:not([type="file"]), [href]'),
            function(el) { return !el.disabled && el.offsetParent !== null; });
    }
    // Keep Tab inside root (used by the dialog here and by the lightbox).
    function trapTab(e, root) {
        var f = focusables(root);
        e.preventDefault();
        if (!f.length) return;
        var i = f.indexOf(document.activeElement);
        var next = i === -1 ? (e.shiftKey ? f.length - 1 : 0) : (i + (e.shiftKey ? -1 : 1) + f.length) % f.length;
        f[next].focus();
    }

    // ---- Artisan picker ("Made by") -----------------------------------------
    // Removable chips, one-tap suggestions and a player search. Unless single, each
    // person has an optional box for what they made. people are
    // {MundaneId, Persona[, Note, fixed, hint, pending]}. opts: label, hint, single
    // (one optional player), selected, suggestions, onChange.
    var pickerSeq = 0;
    function person(p) {
        return { MundaneId: +p.MundaneId, Persona: p.Persona || '', Note: p.Note || '', fixed: !!p.fixed, hint: p.hint || '', pending: !!p.pending };
    }
    function unique(list) {
        var seen = {};
        return (list || []).filter(function(p) {
            if (!p || !(+p.MundaneId > 0) || seen[+p.MundaneId]) return false;
            return (seen[+p.MundaneId] = true);
        }).map(person);
    }
    function picker(host, opts) {
        var max = opts.single ? 1 : MAX_ARTISANS;
        var id = 'pn-ai-pick-' + (++pickerSeq);
        var selected = unique(opts.selected).slice(0, max);
        var suggestions = unique(opts.suggestions);
        var dirty = false, seq = 0, timer = null;
        // initial: each note as it was handed to us (what the server has or will
        // default to). memory: the latest one, so removing and re-adding keeps it.
        var initial = {}, memory = {};
        function remember(list) {
            list.forEach(function(p) { initial[p.MundaneId] = memory[p.MundaneId] = p.Note; });
        }
        remember(suggestions);
        remember(selected);
        host.classList.add('pn-ai-picker');
        host.innerHTML = '<label for="' + id + '">' + esc(opts.label) + (opts.hint ? ' <span class="pn-photo-optional">' + esc(opts.hint) + '</span>' : '') + '</label>'
            + '<ul class="pn-ai-chips' + (opts.single ? '' : ' pn-ai-people') + '"></ul>'
            + '<div class="pn-ai-suggest"></div>'
            + '<input type="text" id="' + id + '" autocomplete="off"' + (rmShell ? ' class="rm-input"' : '')
            + ' placeholder="' + (opts.single ? 'Search for a player' : 'Tag someone else') + '" aria-controls="' + id + '-list">'
            + '<div class="pn-ac-results pn-ai-picker-results" id="' + id + '-list"></div>'
            + '<p class="pn-ai-empty pn-ai-error pn-ai-picker-error" id="' + id + '-error" role="alert" hidden></p>'
            + '<p class="pn-ai-note pn-ai-picker-full" hidden>Up to ' + max + ' people.</p>'
            + '<p class="pn-ai-sr" role="status"></p>';
        var chips = host.querySelector('.pn-ai-chips');
        var sugg = host.querySelector('.pn-ai-suggest');
        var input = host.querySelector('input');   // the search box, before any note box exists
        var results = host.querySelector('.pn-ac-results');
        var status = host.querySelector('[role="status"]');
        var error = host.querySelector('.pn-ai-picker-error');

        function has(pid) { return selected.some(function(p) { return p.MundaneId === pid; }); }
        function render() {
            chips.innerHTML = selected.map(function(p) {
                var chip = '<span>' + esc(p.Persona)
                    + (p.pending ? ' <em class="pn-photo-optional">waiting for approval</em>' : '') + '</span>'
                    + (p.fixed ? '' : '<button type="button" class="pn-ai-chip-x" data-id="' + p.MundaneId + '" aria-label="Remove ' + esc(p.Persona) + '">&times;</button>');
                if (opts.single) return '<li class="pn-ai-chip">' + chip + '</li>';
                return '<li class="pn-ai-person"><span class="pn-ai-chip">' + chip + '</span>'
                    + '<input type="text" class="pn-ai-person-note' + (rmShell ? ' rm-input' : '') + '" data-id="' + p.MundaneId + '" maxlength="' + NOTE_MAX + '" autocomplete="off"'
                    + ' value="' + esc(p.Note) + '" placeholder="What they made, e.g. surcoat" aria-label="What ' + esc(p.Persona) + ' made"></li>';
            }).join('');
            chips.hidden = !selected.length;
            var full = !opts.single && selected.length >= max;
            sugg.innerHTML = full ? '' : suggestions.filter(function(p) { return !has(p.MundaneId); }).map(function(p) {
                return '<button type="button" class="pn-ai-chip pn-ai-chip-add" data-id="' + p.MundaneId + '">+ ' + esc(p.Persona)
                    + (p.hint ? ' (' + esc(p.hint) + ')' : '') + '</button>';
            }).join('');
            sugg.hidden = !sugg.firstChild;
            input.hidden = full;
            host.querySelector('.pn-ai-picker-full').hidden = !full;
        }
        function edited(msg) {
            dirty = true;
            status.textContent = msg;
            render();
            if (opts.onChange) opts.onChange(api);
        }
        function closeList() {
            var was = results.classList.contains('pn-ac-open');
            seq++;
            clearTimeout(timer);
            results.classList.remove('pn-ac-open');
            results.innerHTML = '';
            return was;
        }
        function add(p) {
            if (opts.single) selected = [];
            else if (selected.length >= max) return;
            if (!has(p.MundaneId)) {
                if (memory[p.MundaneId] !== undefined) p.Note = memory[p.MundaneId];
                selected.push(p);
            }
            input.value = '';
            flag('');
            closeList();
            edited('Added ' + p.Persona);
        }
        function flag(msg) {
            error.textContent = msg;
            error.hidden = !msg;
            if (msg) {
                input.setAttribute('aria-invalid', 'true');
                input.setAttribute('aria-describedby', error.id);
            } else {
                input.removeAttribute('aria-invalid');
                input.removeAttribute('aria-describedby');
            }
        }
        // A typed name nobody picked would be silently dropped: say so and stop.
        function check() {
            var text = input.value.trim();
            if (!text || input.hidden) return true;
            flag('Pick ' + text + ' from the list, or clear the box.');
            input.focus();
            input.scrollIntoView({ block: 'nearest' });
            search();
            return false;
        }
        function note(text) {
            results.innerHTML = '<div class="pn-ac-no-results">' + esc(text) + '</div>';
            results.classList.add('pn-ac-open');
        }
        function search() {
            var term = input.value.trim();
            var mine = ++seq;
            if (term.length < 2) { closeList(); return; }
            fetch(uir + 'KingdomAjax/playersearch/' + kingdom + '&scope=all&include_inactive=1&include_legend=1&q=' + encodeURIComponent(term), { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (mine !== seq) return;   // an older or abandoned search
                    var found = (data || []).filter(function(p) { return !has(+p.MundaneId); });
                    if (!found.length) { note('No players found'); return; }
                    results.innerHTML = found.map(function(p) {
                        var where = [p.KAbbr, p.PAbbr].filter(Boolean).join(':');
                        return '<div class="pn-ac-item" role="button" tabindex="-1" data-id="' + (+p.MundaneId) + '" data-name="' + esc(p.Persona) + '">'
                            + esc(p.Persona) + (where ? ' <span class="pn-photo-optional">(' + esc(where) + ')</span>' : '')
                            + (p.Active === 0 ? ' <span class="pn-photo-optional">(Inactive)</span>' : '') + '</div>';
                    }).join('');
                    results.classList.add('pn-ac-open');
                }, function() { if (mine === seq) note('Search failed. Try again.'); });
        }

        input.addEventListener('input', function(e) {
            e.stopPropagation();   // not a change to the surrounding form
            closeList();
            flag('');
            timer = setTimeout(search, 250);
        });
        input.addEventListener('change', function(e) { e.stopPropagation(); });
        // The note boxes: typing changes the person in place (no re-render, so focus
        // stays), and Enter must not submit the page's form.
        chips.addEventListener('input', function(e) {
            e.stopPropagation();
            var pid = +e.target.getAttribute('data-id');
            selected.forEach(function(p) { if (p.MundaneId === pid) p.Note = memory[pid] = e.target.value; });
            if (opts.onChange) opts.onChange(api);
        });
        chips.addEventListener('change', function(e) { e.stopPropagation(); });
        chips.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && e.target.classList.contains('pn-ai-person-note')) e.preventDefault();
        });
        input.addEventListener('keydown', function(e) {
            var first = results.querySelector('.pn-ac-item');
            if (e.key === 'Enter') { e.preventDefault(); if (first) first.click(); }
            else if (e.key === 'ArrowDown' && first) { e.preventDefault(); first.focus(); }
        });
        host.addEventListener('keydown', function(e) {
            // Escape closes only the list, not the modal around it.
            if (e.key === 'Escape' && closeList()) { e.preventDefault(); e.stopPropagation(); input.focus(); return; }
            var item = e.target.closest('.pn-ac-item');
            if (!item) return;
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); item.click(); }
            else if (e.key === 'ArrowDown') { e.preventDefault(); if (item.nextElementSibling) item.nextElementSibling.focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); (item.previousElementSibling || input).focus(); }
        });
        host.addEventListener('focusout', function(e) {
            if (!e.relatedTarget || !host.contains(e.relatedTarget)) {
                // Safari does not focus on click: let a click on a result land first.
                setTimeout(function() { if (!host.contains(document.activeElement)) closeList(); }, 200);
            }
        });
        host.addEventListener('click', function(e) {
            var t = e.target.closest('.pn-ac-item, .pn-ai-chip-x, .pn-ai-chip-add');
            if (!t) return;
            e.preventDefault();
            var pid = +t.getAttribute('data-id');
            if (t.classList.contains('pn-ac-item')) {
                add(person({ MundaneId: pid, Persona: t.getAttribute('data-name') }));
            } else if (t.classList.contains('pn-ai-chip-add')) {
                suggestions.some(function(p) { if (p.MundaneId === pid) { add(p); return true; } return false; });
            } else {
                var gone = selected.filter(function(p) { return p.MundaneId === pid; })[0];
                selected = selected.filter(function(p) { return p.MundaneId !== pid; });
                edited('Removed ' + gone.Persona);
            }
            // The control just used is gone or re-drawn.
            var next = input.hidden ? host.querySelector('.pn-ai-chip-x') : input;
            if (next) next.focus();
        });

        var api = {
            ids: function() { return selected.map(function(p) { return p.MundaneId; }); },
            people: function() { return selected.slice(); },
            changed: function() { return dirty; },
            // {id: note} to post, or null. A note that differs from what was handed
            // in; with all (an upload), also every one that is filled in.
            notes: function(all) {
                var out = {}, any = false;
                selected.forEach(function(p) {
                    var note = p.Note.trim();
                    if (note !== (initial[p.MundaneId] || '') || (all && note)) {
                        out[p.MundaneId] = note;
                        any = true;
                    }
                });
                return any ? JSON.stringify(out) : null;
            },
            check: check,
            closeList: closeList,
            // Programmatic, so it does not count as the user's edit.
            set: function(sel, sug) {
                if (sel) {
                    selected = unique(sel).slice(0, max);
                    dirty = false;
                    selected.forEach(function(p) {
                        initial[p.MundaneId] = p.Note;
                        if (p.Note || memory[p.MundaneId] === undefined) memory[p.MundaneId] = p.Note;
                        else p.Note = memory[p.MundaneId];
                    });
                }
                if (sug) suggestions = unique(sug);
                render();
            }
        };
        render();
        return api;
    }

    // ---- Dialog shell -------------------------------------------------------
    var dlg = null;
    var HELP = '<button type="button" class="orkdoc-help-btn" data-tip="Learn more about Award Photos &amp; Artisan Portfolios in the ORK help library."'
        + ' aria-label="Learn more about Award Photos &amp; Artisan Portfolios in the ORK help library."'
        + " onclick=\"if(window.orkDocOpen)orkDocOpen('artisan-portfolio')\">"
        + '<i class="fa-brands fa-readme" aria-hidden="true"></i></button>';
    // Opens the page's own modal. o: title, body, action (primary label),
    // busyLabel, onAction(ctx), ready() (may the action run?), help (show the help
    // button beside the title).
    function openDialog(o) {
        if (dlg) return null;
        var trigger = document.activeElement;
        var overflow = document.body.style.overflow;
        var busy = false, pickers = [];
        var title = '<span id="pn-ai-dlg-title">' + o.title + '</span>' + (o.help ? HELP : '');
        var body = o.body + '<p class="pn-ai-empty pn-ai-error" data-role="error" role="alert" hidden></p>';
        var actions = '<button type="button" class="' + btnClass(false) + '" data-role="cancel">Cancel</button>'
            + '<button type="button" class="' + btnClass(true) + '" data-role="action">' + o.action + '</button>';

        dlg = document.createElement('div');
        dlg.className = (rmShell ? 'rm-modal-overlay' : 'pn-overlay') + ' pn-ai-upload';
        dlg.setAttribute('role', 'dialog');
        dlg.setAttribute('aria-modal', 'true');
        dlg.setAttribute('aria-labelledby', 'pn-ai-dlg-title');
        dlg.innerHTML = rmShell
            ? '<div class="rm-modal pn-ai-box"><h2 class="rm-modal-title">' + title + '</h2>'
                + '<div class="rm-ai-body">' + body + '</div><div class="rm-modal-actions">' + actions + '</div></div>'
            : '<div class="pn-modal-box pn-ai-box"><div class="pn-modal-header"><h3 class="pn-modal-title">' + title + '</h3>'
                + '<button type="button" class="pn-modal-close-btn" data-role="cancel" aria-label="Close">&times;</button></div>'
                + '<div class="pn-modal-body">' + body + '</div><div class="pn-modal-footer">' + actions + '</div></div>';
        document.body.appendChild(dlg);

        var el = dlg;
        var ctx = {
            role: function(r) { return el.querySelector('[data-role="' + r + '"]'); },
            picker: function(r, popts) { var p = picker(ctx.role(r), popts); pickers.push(p); return p; },
            error: function(msg) { var e = ctx.role('error'); e.textContent = msg; e.hidden = !msg; },
            sync: function() {
                ctx.role('action').disabled = busy || !!(o.ready && !o.ready());
                ctx.role('action').textContent = busy ? o.busyLabel : o.action;
            },
            busy: function(on) {
                busy = on;
                Array.prototype.forEach.call(el.querySelectorAll('button, input'), function(x) { x.disabled = on; });
                ctx.sync();
            },
            fail: function(msg) { ctx.busy(false); ctx.error(msg); ctx.role('action').focus(); },
            onClose: null,
            close: function() {
                document.removeEventListener('keydown', onKey, true);
                if (ctx.onClose) ctx.onClose();
                pickers.forEach(function(p) { p.closeList(); });
                el.remove();
                dlg = null;
                document.body.style.overflow = overflow;
                if (trigger && document.body.contains(trigger)) trigger.focus();
            }
        };
        // Capture phase + stopPropagation: Esc closes only this dialog (or an open
        // search list in it), not the award modal or anything else underneath.
        // While the help library is open over the dialog, both keys are its own.
        function onKey(e) {
            if (document.querySelector('#orkdoc-overlay.orkdoc-open')) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                if (pickers.filter(function(p) { return p.closeList(); }).length) return;
                if (!busy) ctx.close();
            } else if (e.key === 'Tab') { e.stopPropagation(); trapTab(e, el); }
        }
        document.addEventListener('keydown', onKey, true);
        el.addEventListener('click', function(e) {
            if (busy) return;
            if (e.target === el || e.target.closest('[data-role="cancel"]')) { ctx.close(); return; }
            if (e.target.closest('[data-role="action"]')) o.onAction(ctx);
        });

        document.body.style.overflow = 'hidden';
        el.offsetWidth;   // reflow so .pn-overlay's fade-in runs
        el.classList.add('pn-open');
        return ctx;
    }
    // Ask before something destructive. o: title, action (button label), question
    // (plain text, may hold a persona), run(). openDialog rather than orkConfirm:
    // the two orkConfirm versions on these pages take different arguments, and one
    // opens underneath the award modal.
    function confirmDialog(btn, o) {
        btn.focus();   // the dialog returns focus here (Safari does not focus on click)
        var ctx = openDialog({
            title: o.title,
            action: o.action,
            body: '<p>' + esc(o.question) + '</p>',
            onAction: function(ctx) { ctx.close(); o.run(); }
        });
        if (!ctx) return;
        ctx.sync();
        ctx.role('action').focus();
    }

    // Said wherever a direct upload tags somebody who will have to approve it.
    var APPROVAL = '<p class="pn-ai-note" data-role="approval" hidden>People you tag are asked to approve it first.</p>';
    // Editing a direct upload only: new words or a new "made for" ask them again.
    var REAPPROVAL = '<p class="pn-ai-note" data-role="reapproval" hidden>If you change the caption, who it was made for, or what someone made, the people you tagged may be asked to approve it again.</p>';
    function approvalNote(ctx, madeBy, owner) {
        var people = madeBy.people();
        var el = ctx.role('approval');
        if (el) el.hidden = !people.some(function(p) { return p.MundaneId !== owner && p.MundaneId !== viewer; });
        el = ctx.role('reapproval');
        if (el) el.hidden = !people.some(function(p) { return p.MundaneId !== owner; });
    }

    // Said wherever a recommendation's photo is chosen.
    var REC_SHOWS = 'Once the recommendation is granted, anyone can see this photo and its caption in their Artisan Portfolio, even if the recommendation is Monarchy Only. If it isn\u2019t something they made, remove their name above.';
    function captionField(value) {
        return '<div class="pn-rec-field"><label for="pn-ai-caption">Caption (optional)</label>'
            + '<input type="text" id="pn-ai-caption" data-role="caption" maxlength="' + CAPTION_MAX + '" value="' + esc(value) + '"' + (rmShell ? ' class="rm-input"' : '') + '></div>';
    }

    // ---- Upload dialog ------------------------------------------------------
    // kind 'rec' | 'award' | 'portfolio'. opts: defaults [people] (preselected),
    // recipient {MundaneId, Persona} (one-tap, noted recipientNote), owner
    // {MundaneId, Persona} (portfolio: always tagged).
    function dialog(kind, id, onDone, opts) {
        opts = opts || {};
        var file = null, previewUrl = '', madeBy, madeFor = null;
        var portfolio = kind === 'portfolio';
        var ctx = openDialog({
            title: 'Add photo',
            help: true,
            action: 'Upload',
            busyLabel: 'Uploading…',
            ready: function() { return !!file; },
            body: '<input type="file" accept="image/jpeg,image/png" data-role="file" hidden>'
                + '<div><button type="button" class="' + btnClass(false) + '" data-role="pick"><i class="fas fa-image"></i> Choose photo</button></div>'
                + '<p class="pn-ai-note" data-role="hint">JPEG or PNG. Large images are shrunk automatically.</p>'
                + '<img class="pn-ai-upload-preview" data-role="preview" alt="Selected photo preview" hidden>'
                + captionField('')
                + '<div class="pn-rec-field" data-role="madeby"></div>'
                + (portfolio ? APPROVAL + '<div class="pn-rec-field" data-role="madefor"></div>' : '')
                + '<p class="pn-ai-note">' + (kind === 'rec'
                    ? REC_SHOWS
                    : portfolio ? 'Shows in your Artisan Portfolio, and in that of anyone else you tag once they approve it.'
                    : 'Shows in their Artisan Portfolio.') + '</p>',
            onAction: function(ctx) {
                if (!file) return;
                if (!madeBy.check() || (madeFor && !madeFor.check())) return;
                var extra = {
                    artisans: madeBy.changed() ? madeBy.ids().join(',') : null,
                    notes: madeBy.notes(true),
                    madeForId: madeFor ? madeFor.ids()[0] : 0
                };
                ctx.busy(true);
                ctx.error('');
                prepare(file, function(blob) {
                    upload(kind, id, blob, ctx.role('caption').value.trim(), function(err) {
                        if (err) { ctx.fail(err); return; }
                        ctx.close();
                        if (onDone) onDone();
                    }, extra);
                }, ctx.fail);
            }
        });
        if (!ctx) return;
        var recipient = opts.recipient && +opts.recipient.MundaneId > 0
            ? { MundaneId: opts.recipient.MundaneId, Persona: opts.recipient.Persona, hint: opts.recipientNote || 'recipient' } : null;
        var defaults = portfolio && opts.owner
            ? [{ MundaneId: opts.owner.MundaneId, Persona: opts.owner.Persona, fixed: true }] : (opts.defaults || []);
        madeBy = ctx.picker('madeby', {
            label: 'Made by',
            selected: defaults,
            suggestions: (recipient ? [recipient] : []).concat(portfolio ? [] : defaults),
            onChange: function() { approvalNote(ctx, madeBy, portfolio && opts.owner ? +opts.owner.MundaneId : 0); }
        });
        if (portfolio) madeFor = ctx.picker('madefor', { label: 'Made for', hint: '(optional)', single: true });
        ctx.onClose = function() { if (previewUrl) URL.revokeObjectURL(previewUrl); };
        ctx.role('pick').addEventListener('click', function() { ctx.role('file').click(); });
        ctx.role('file').addEventListener('change', function() {
            var f = this.files && this.files[0];
            if (!f) return;   // picker cancelled: keep what was chosen
            var bad = typeError(f);
            file = bad ? null : f;
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            previewUrl = bad ? '' : URL.createObjectURL(f);
            var img = ctx.role('preview');
            img.hidden = !previewUrl;
            if (previewUrl) img.src = previewUrl;
            ctx.error(bad);
            ctx.sync();
        });
        ctx.sync();
        ctx.role('pick').focus();
    }

    // ---- Edit an existing photo ---------------------------------------------
    // Suggestions come from the nearest ancestor's data-suggest (JSON people).
    function json(el, name, empty) {
        try { return JSON.parse((el && el.getAttribute(name)) || empty); } catch (e) { return JSON.parse(empty); }
    }
    function editPhoto(btn) {
        var photoId = btn.getAttribute('data-photo-id');
        var data = json(btn, 'data-edit', '{"artisans":[]}');
        var owner = +data.owner || 0;
        var hasCaption = typeof data.caption === 'string';
        var direct = data.madeFor !== undefined;
        function chips(list) {
            return list.map(function(a) {
                return { MundaneId: a.MundaneId, Persona: a.Persona, Note: a.Note, pending: a.pending, fixed: +a.MundaneId === owner };
            });
        }
        var current = chips(data.artisans);
        var suggest = json(btn.closest('[data-suggest]'), 'data-suggest', '[]');
        var madeBy, madeFor = null;
        var ctx = openDialog({
            title: 'Edit photo',
            help: true,
            action: 'Save',
            busyLabel: 'Saving…',
            body: (hasCaption ? captionField(data.caption) : '')
                + '<div class="pn-rec-field" data-role="madeby"></div>'
                + (direct ? APPROVAL + '<div class="pn-rec-field" data-role="madefor"></div>' + REAPPROVAL : ''),
            onAction: function(ctx) {
                if (!madeBy.check() || (madeFor && !madeFor.check())) return;
                var fields = [['PhotoId', photoId]], more = {};
                var ids = madeBy.changed() ? madeBy.ids() : null;
                if (ids) fields.push(['Artisans', ids.join(',')]);
                var notes = madeBy.notes();
                if (notes) fields.push(['ArtisanNotes', notes]);
                var caption = hasCaption ? ctx.role('caption').value.trim() : null;
                if (hasCaption && caption !== data.caption) fields.push(['Caption', caption]);
                if (madeFor && madeFor.changed()) {
                    more.madeFor = madeFor.people()[0] || null;
                    fields.push(['MadeForId', more.madeFor ? more.madeFor.MundaneId : 0]);
                }
                if (fields.length === 1) { ctx.close(); return; }
                ctx.busy(true);
                ctx.error('');
                post('award_photo_edit', fields, function(err, d) {
                    if (err) { ctx.fail(err); return; }
                    var photo = d.photo || {};
                    var saved = everyone(photo);
                    var kept = saved.map(function(a) { return +a.MundaneId; });
                    // What was saved is the new starting point if the dialog stays open.
                    if (hasCaption) data.caption = caption;
                    if (madeFor && more.madeFor !== undefined) madeFor.set(more.madeFor ? [more.madeFor] : []);
                    if (ids && ids.some(function(i) { return kept.indexOf(i) === -1; })) {
                        // Someone who removed their own tag is silently skipped.
                        madeBy.set(chips(saved));
                        approvalNote(ctx, madeBy, owner);
                        ctx.fail('Saved, except people who removed their own tag from this photo: only they can add it back.');
                    } else {
                        ctx.close();
                    }
                    changed('edit', photoId, d.photo, more);
                });
            }
        });
        if (!ctx) return;
        madeBy = ctx.picker('madeby', {
            label: 'Made by', selected: current, suggestions: suggest.concat(current),
            onChange: function() { approvalNote(ctx, madeBy, owner); }
        });
        if (direct) {
            madeFor = ctx.picker('madefor', { label: 'Made for', hint: '(optional)', single: true, selected: data.madeFor ? [data.madeFor] : [] });
        }
        approvalNote(ctx, madeBy, owner);
        var first = hasCaption ? ctx.role('caption') : ctx.role('madeby').querySelector('.pn-ai-chip-x, input');
        if (first) first.focus();
    }

    // ---- The recommend modals' optional photo field (_rec_photo_field.tpl) ----
    function clearPreview(wrap) {
        var img = wrap.querySelector('.pn-photo-preview img');
        if (img.src) URL.revokeObjectURL(img.src);
        img.removeAttribute('src');
        wrap.querySelector('.pn-photo-preview').hidden = true;
    }
    function fieldError(wrap, msg) {
        var el = wrap.querySelector('.pn-photo-field-error');
        el.textContent = msg;
        el.hidden = !msg;
    }
    // The field's "Made by": defaults to the player being recommended and follows
    // them until the user edits it. Shown only once a photo is chosen.
    function recipientOf(wrap) {
        if (wrap.ornRecipient !== undefined) return wrap.ornRecipient;
        var host = wrap.querySelector('.pn-photo-artisans');
        var id = +host.getAttribute('data-recipient-id');
        return id ? { MundaneId: id, Persona: host.getAttribute('data-recipient-name') } : null;
    }
    // The profile form is a plain POST: PhotoArtisans and PhotoArtisanNotes ride in
    // hidden inputs, each enabled (and so submitted) only when it says something.
    function syncPosted(wrap) {
        var ids = wrap.querySelector('input[name="PhotoArtisans"]');
        if (!ids) return;
        var p = wrap.querySelector('input[type="file"]').value ? wrap.ornPicker : null;
        function setPosted(input, value) {
            input.disabled = value === null;
            input.value = value || '';
        }
        setPosted(ids, p && p.changed() ? p.ids().join(',') : null);
        setPosted(wrap.querySelector('input[name="PhotoArtisanNotes"]'), p ? p.notes(true) : null);
    }
    function syncRecipient(wrap) {
        var p = wrap.ornPicker, who = recipientOf(wrap);
        if (!p) return;
        var list = who ? [{ MundaneId: who.MundaneId, Persona: who.Persona, hint: 'recommended' }] : [];
        p.set(p.changed() ? null : list, list);
    }
    function showPicker(wrap, on) {
        var host = wrap.querySelector('.pn-photo-artisans');
        if (on && !wrap.ornPicker) {
            var who = recipientOf(wrap);
            wrap.ornPicker = picker(host, {
                label: 'Made by',
                selected: who ? [who] : [],
                onChange: function() { syncPosted(wrap); }
            });
            syncRecipient(wrap);
        }
        host.hidden = !on;
        var shows = wrap.querySelector('.pn-photo-shows');
        shows.textContent = REC_SHOWS;
        shows.hidden = !on;
        syncPosted(wrap);
    }
    function setRecipient(prefix, who) {
        var input = gid(prefix + '-photo');
        if (!input) return;
        var wrap = input.closest('.pn-photo-field');
        wrap.ornRecipient = who && +who.MundaneId > 0 ? who : null;
        syncRecipient(wrap);
    }
    function resetField(prefix) {
        var input = gid(prefix + '-photo');
        if (!input) return;
        var wrap = input.closest('.pn-photo-field');
        input.value = '';
        gid(prefix + '-photo-caption').value = '';
        clearPreview(wrap);
        fieldError(wrap, '');
        if (wrap.ornPicker) wrap.ornPicker.closeList();
        var host = wrap.querySelector('.pn-photo-artisans');
        var fresh = host.cloneNode(false);   // drops the old picker's listeners too
        host.parentNode.replaceChild(fresh, host);
        wrap.ornPicker = null;
        delete wrap.ornRecipient;
        showPicker(wrap, false);
    }
    // Before a recommend form submits: false when its photo's "Made by" box holds a
    // name nobody picked (the picker says so and takes focus).
    function checkField(prefix) {
        var input = gid(prefix + '-photo');
        if (!input || !input.files || !input.files.length) return true;
        var p = input.closest('.pn-photo-field').ornPicker;
        return !p || p.check();
    }
    // { file, caption, artisans, notes } for the chosen photo, or null.
    function field(prefix) {
        var input = gid(prefix + '-photo');
        var f = input && input.files && input.files[0];
        if (!f) return null;
        var p = input.closest('.pn-photo-field').ornPicker;
        return { file: f, caption: gid(prefix + '-photo-caption').value.trim(), artisans: p && p.changed() ? p.ids().join(',') : null, notes: p ? p.notes(true) : null };
    }
    document.addEventListener('change', function(e) {
        var input = e.target;
        if (!input.matches || !input.matches('.pn-photo-field input[type="file"]')) return;
        var wrap = input.closest('.pn-photo-field');
        var f = input.files && input.files[0];
        clearPreview(wrap);
        var bad = f ? typeError(f) : '';
        fieldError(wrap, bad);
        if (bad) input.value = '';
        showPicker(wrap, !!f && !bad);
        if (!f || bad) return;
        wrap.querySelector('.pn-photo-preview img').src = URL.createObjectURL(f);
        wrap.querySelector('.pn-photo-preview').hidden = false;
    });
    document.addEventListener('click', function(e) {
        var b = e.target.closest ? e.target.closest('.pn-photo-field-remove') : null;
        if (!b) return;
        var input = b.closest('.pn-photo-field').querySelector('input[type="file"]');
        input.value = '';
        clearPreview(b.closest('.pn-photo-field'));
        showPicker(b.closest('.pn-photo-field'), false);
        input.focus();
    });

    window.ornAwardPhotos = {
        canWrite: !!csrf,
        uir: uir,
        esc: esc,
        people: people,
        figure: figure,
        thumbs: thumbs,
        prepare: prepare,
        upload: upload,
        post: post,
        confirm: confirmDialog,
        changed: changed,
        dialog: dialog,
        showError: showError,
        trapTab: trapTab,
        field: field,
        checkField: checkField,
        resetField: resetField,
        setRecipient: setRecipient,
        viewer: viewer
    };
})();
