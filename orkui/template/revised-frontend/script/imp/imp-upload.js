/*
 * IMP upload page (Imp_upload.tpl): one photo or a whole batch, on one form.
 *
 * Picked or dropped photos become tiles (#imp-shots); everything else on the
 * page (album, title, description, tags, photographer, credit choice, the four
 * statements, Press Use) is filled in once and sent with every photo. A tile
 * carries the photo's own title and opens it in the preview to set its focal
 * point; a single photo opens there by itself.
 *
 * The statements cover every photo shown, so adding a photo after they were
 * ticked clears them. Each photo still posts on its own to ImpAjax/upload with
 * its own attestation, two at a time; one that fails stays on the page with
 * its reason and the button sends just those again. When all are in, the page
 * goes to the album, or to the photo when there was one and no album.
 *
 * A photo over 5 MB or 4000px on its long edge is redrawn as a JPEG just
 * before it is sent (never all at once: a batch of phone photos would not fit
 * in memory). Unsent photos register with the shell's leave bar.
 *
 * Each photo also carries the players in it (ImpPeople, in the preview).
 *
 * With ImpConfig.donate (Imp/donate) the same form gives the photos to a group:
 * ImpAjax/donate, with an event instead of an album and no tags; it ends on My
 * photos.
 *
 * Reads window.ImpConfig {uir, csrf, scope, donate, persona, libraryUrl, attestKeys,
 * cap, choices:{events, albums}}. Titles and the queue: ImpUploadCore.
 */
(function () {
    'use strict';

    var C = window.ImpConfig;
    var form = document.getElementById('imp-upload-form');
    if (!C || !form || !window.ImpApi || !window.ImpCore || !window.ImpTags || !window.ImpPeople || !window.ImpUploadCore) return;
    var Api = window.ImpApi;
    var Core = window.ImpCore;
    var Up = window.ImpUploadCore;
    Api.configure(C);

    var MAX_BYTES = 5 * 1024 * 1024;   // ImpMedia::MAX_BYTES
    var MAX_EDGE = 4000;               // ImpMedia::MAX_EDGE
    var MAX_ATTEMPTS = 40;
    var THUMB_EDGE = 320;
    var AT_A_TIME = 2;
    // HEIC opens only where the browser can read it (Safari); it always leaves as a JPEG.
    var SENDABLE = ['image/jpeg', 'image/png', 'image/webp'];
    var PICKABLE = /^image\/(jpeg|png|webp|heic|heif)$/;

    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function photos(n) { return n + (n === 1 ? ' photo' : ' photos'); }
    function say(el, icon, text) {
        if (!el) return;
        if (text) {
            el.innerHTML = '<i class="fas ' + icon + '" aria-hidden="true"></i><span>' + esc(text) + '</span>';
            el.hidden = false;
        } else {
            el.innerHTML = '';
            el.hidden = true;
        }
    }

    var els = {
        file: $('imp-file'),
        drop: $('imp-drop'),
        dropText: $('imp-drop-text'),
        picks: $('imp-shots'),
        wrap: $('imp-preview-wrap'),
        preview: $('imp-preview'),
        img: $('imp-preview-img'),
        focal: $('imp-focal'),
        readout: $('imp-focal-readout'),
        remove: $('imp-remove'),
        note: $('imp-file-note'),
        fileError: $('imp-file-error'),
        album: $('imp-album'),
        albumNew: $('imp-album-new'),
        albumName: $('imp-album-name'),
        title: $('imp-title'),
        titleOpt: $('imp-title-opt'),
        titleHint: $('imp-title-hint'),
        desc: $('imp-desc'),
        creditField: $('imp-credit-field'),
        credit: $('imp-credit'),
        creditLabel: $('imp-credit-label'),
        creditOpt: $('imp-credit-opt'),
        creditHint: $('imp-credit-hint'),
        covers: $('imp-attest-covers'),
        submit: $('imp-submit'),
        missing: $('imp-missing'),
        progress: $('imp-progress'),
        submitError: $('imp-submit-error'),
        pressUse: $('imp-press-use')
    };

    // One entry per photo: {id, file, title, fx, fy, thumb, status: 'reading'|'ready'|'sending'|'done'|'failed', part, error, photoId}
    // and people [{Id, Name}], the players in it.
    var picks = [];
    var current = null;     // the pick in the preview
    var seq = 0;
    var uploading = false;
    var leaving = false;
    var pressError = '';
    var savedAlbum = null;  // {key, id, name}: the album this page already found or created

    var tags = C.donate ? null : window.ImpTags.attach($('imp-tags'), { allowCreate: true, max: window.ImpTags.MAX_PER_PHOTO });
    var People = window.ImpPeople;
    var people = People.attach($('imp-people'), {
        scope: C.scope,
        max: People.MAX_PER_PHOTO,
        onChange: function (list) {
            if (!current) return;
            current.people = list;
            paint(current);
            syncPeople();
        }
    });
    var peopleAll = $('imp-people-all');
    function syncPeople() {
        peopleAll.hidden = uploading || !current || !current.people.length || unsent().length < 2;
        peopleAll.textContent = 'Tag them in every photo here';
    }
    peopleAll.addEventListener('click', function () {
        var list = current.people;
        unsent().forEach(function (p) { p.people = People.merge(p.people, list, People.MAX_PER_PHOTO); paint(p); });
        peopleAll.textContent = 'Tagged in every photo';
    });
    function peopleText(p) {
        return !p.people.length ? '' : p.people.length === 1 ? p.people[0].Name : p.people.length + ' people tagged';
    }

    function unsent() { return picks.filter(function (p) { return p.status !== 'done'; }); }

    // -------------------------------------------------------------------
    // Photos: decode, downsize
    // -------------------------------------------------------------------

    /** An ImageBitmap-like source {width, height, draw(ctx,w,h), close()} for the file. */
    function decode(file) {
        if (typeof window.createImageBitmap === 'function') {
            return window.createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bmp) {
                return {
                    width: bmp.width,
                    height: bmp.height,
                    draw: function (ctx, w, h) { ctx.drawImage(bmp, 0, 0, w, h); },
                    close: function () { if (bmp.close) bmp.close(); }
                };
            }, function () { return decodeWithImg(file); });
        }
        return decodeWithImg(file);
    }

    function decodeWithImg(file) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                resolve({
                    width: img.naturalWidth,
                    height: img.naturalHeight,
                    draw: function (ctx, w, h) { ctx.drawImage(img, 0, 0, w, h); },
                    close: function () { URL.revokeObjectURL(url); }
                });
            };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode')); };
            img.src = url;
        });
    }

    function toBlob(canvas, quality) {
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (b) { if (b) resolve(b); else reject(new Error('encode')); }, 'image/jpeg', quality);
        });
    }

    /** Redraw at a long edge <= MAX_EDGE and step quality, then scale, down until it fits. */
    function shrink(src) {
        var longEdge = Math.max(src.width, src.height);
        var base = Math.min(1, MAX_EDGE / longEdge);
        var canvas = document.createElement('canvas');
        var ctx = canvas.getContext('2d');
        var drawnScale = -1;

        function attempt(n) {
            if (n >= MAX_ATTEMPTS) return Promise.reject(new Error('fit'));
            var plan = Core.downsizePlan(n);
            var s = base * plan.scale;
            if (s !== drawnScale) {
                canvas.width = Math.max(1, Math.round(src.width * s));
                canvas.height = Math.max(1, Math.round(src.height * s));
                // JPEG has no transparency: put PNG/WebP alpha on white, not black.
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
                src.draw(ctx, canvas.width, canvas.height);
                drawnScale = s;
            }
            return toBlob(canvas, plan.quality).then(function (blob) {
                return blob.size <= MAX_BYTES ? blob : attempt(n + 1);
            });
        }
        return attempt(0).then(function (blob) {
            canvas.width = canvas.height = 0;   // release the backing store
            return blob;
        });
    }

    function jpgName(name) {
        var base = String(name || 'photo').replace(/\.[^.]+$/, '');
        return (base || 'photo') + '.jpg';
    }

    /** The bytes to send for a photo: the file itself, or a smaller JPEG when it is too big or not sendable. */
    function prepare(file) {
        return decode(file).then(function (src) {
            var fits = file.size <= MAX_BYTES && Math.max(src.width, src.height) <= MAX_EDGE;
            if (fits && SENDABLE.indexOf(file.type) !== -1) {
                src.close();
                return { blob: file, name: file.name };
            }
            return shrink(src).then(function (blob) {
                src.close();
                return { blob: blob, name: jpgName(file.name) };
            }, function (e) {
                src.close();
                throw e;
            });
        });
    }

    /** A small preview: 40 full-size photos on screen would exhaust a phone. */
    function thumbnail(file) {
        return decode(file).then(function (src) {
            var s = Math.min(1, THUMB_EDGE / Math.min(src.width, src.height));
            var canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(src.width * s));
            canvas.height = Math.max(1, Math.round(src.height * s));
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            src.draw(ctx, canvas.width, canvas.height);
            src.close();
            return toBlob(canvas, 0.8);
        }).then(function (blob) { return URL.createObjectURL(blob); });
    }

    // -------------------------------------------------------------------
    // Picking and the tiles
    // -------------------------------------------------------------------

    var reading = Promise.resolve();   // thumbnails are made one at a time

    function add(list) {
        var files = Array.prototype.slice.call(list || []);
        if (!files.length || uploading) return;
        say(els.fileError, '', '');
        say(els.note, '', '');
        var wrong = [];
        var twice = 0;
        var added = [];
        files.forEach(function (f) {
            var type = f.type || (/\.hei[cf]$/i.test(f.name) ? 'image/heic' : '');
            if (!PICKABLE.test(type)) { wrong.push(f.name); return; }
            var again = picks.some(function (p) {
                return p.file.name === f.name && p.file.size === f.size && p.file.lastModified === f.lastModified;
            });
            if (again) { twice++; return; }
            if (picks.length >= C.cap) return;
            var pick = { id: ++seq, file: f, title: '', fx: 0.5, fy: 0.5, people: [], thumb: '', status: 'reading', part: 0, error: '', photoId: 0 };
            picks.push(pick);
            added.push(pick);
        });
        var problems = [];
        if (wrong.length) problems.push((wrong.length === 1 ? '“' + wrong[0] + '” isn’t' : wrong.length + ' files aren’t') + ' a photo we can take. Use JPEG, PNG or WebP.');
        if (picks.length >= C.cap && files.length > added.length + wrong.length + twice) problems.push('You can ' + (C.donate ? 'send ' : 'upload ') + C.cap + ' photos a day, so only the first ' + C.cap + ' were added.');
        if (problems.length) say(els.fileError, 'fa-circle-exclamation', problems.join(' '));
        if (!added.length) {
            if (twice && !wrong.length) say(els.note, 'fa-circle-info', twice === 1 ? 'That photo is already here.' : 'Those photos are already here.');
            return;
        }
        // The statements cover every photo shown: a photo added later needs them again.
        var ticked = 0;
        attestBoxes().forEach(function (b) { if (b.checked) { ticked++; b.checked = false; } });
        if (ticked) say(els.note, 'fa-circle-info', 'You added photos, so please confirm the statements again.');

        added.forEach(function (pick) {
            reading = reading.then(function () {
                if (picks.indexOf(pick) === -1) return null;
                return thumbnail(pick.file).then(function (url) {
                    pick.thumb = url;
                    pick.status = 'ready';
                }, function () {
                    drop(pick, true);
                    say(els.fileError, 'fa-circle-exclamation', '“' + pick.file.name + '” couldn’t be read, so it was left out.'
                        + (/hei[cf]$/i.test(pick.file.type || pick.file.name) ? ' This browser can’t open HEIC photos: save it as a JPEG first.' : ''));
                }).then(function () { paint(pick); sync(); });
            });
        });
        draw();
        sync();
    }

    function drop(pick, quiet) {
        var i = picks.indexOf(pick);
        if (i === -1) return;
        picks.splice(i, 1);
        if (pick.thumb) URL.revokeObjectURL(pick.thumb);
        if (current === pick) open(null);
        draw();
        sync();
        if (quiet) return;
        var next = els.picks.querySelectorAll('.imp-shot-x')[Math.min(i, picks.length - 1)];
        (next && !els.picks.hidden ? next : els.file).focus();
    }

    function names() {
        var al = album();
        return Up.titles(picks.map(function (p) { return p.title; }), els.title.value, al.name, al.next);
    }

    /** Rebuild the tiles (photos were added or removed). */
    function draw() {
        var many = picks.length > 1;
        els.picks.hidden = !many;
        els.picks.innerHTML = many ? picks.map(function (p, i) {
            var n = 'photo ' + (i + 1);
            return '<li class="imp-shot" data-id="' + p.id + '">'
                + '<button type="button" class="imp-shot-thumb" data-act="open" aria-label="Set the subject of ' + n + ' and who is in it"></button>'
                + '<button type="button" class="imp-shot-x" data-act="remove" aria-label="Remove ' + n + '"><i class="fas fa-xmark" aria-hidden="true"></i></button>'
                + '<input class="imp-input imp-shot-title" maxlength="120" autocomplete="off" aria-label="Title of ' + n + '" value="' + esc(p.title) + '">'
                + '<p class="imp-shot-state" role="status"></p></li>';
        }).join('') : '';
        picks.forEach(paint);
        els.drop.classList.toggle('is-small', picks.length > 0);
        els.dropText.textContent = picks.length ? 'Add more photos' : 'Choose photos or drop them here';
        if (!many) open(picks[0] || null);
    }

    function tileOf(p) { return els.picks.querySelector('.imp-shot[data-id="' + p.id + '"]'); }

    /** One tile's picture and state line; the big preview when it is this photo's. */
    function paint(p) {
        if (current === p || picks.length === 1) open(p);
        var li = tileOf(p);
        if (!li) return;
        var b = li.querySelector('.imp-shot-thumb');
        if (p.thumb && !b.firstChild) b.innerHTML = '<img alt="" src="' + p.thumb + '">';
        b.setAttribute('aria-pressed', current === p ? 'true' : 'false');
        b.disabled = !p.thumb || uploading || p.status === 'done';
        li.querySelector('.imp-shot-x').hidden = uploading || p.status === 'done';
        li.querySelector('.imp-shot-title').disabled = uploading || p.status === 'done';
        li.classList.toggle('is-done', p.status === 'done');
        li.classList.toggle('is-failed', p.status === 'failed');
        var state = p.status === 'reading' ? 'Reading…'
            : p.status === 'sending' ? (p.part < 1 ? 'Uploading ' + Math.round(p.part * 100) + '%' : 'Saving…')
                : p.status === 'done' ? (C.donate ? 'Sent' : 'Uploaded') : p.status === 'failed' ? p.error : peopleText(p);
        var line = li.querySelector('.imp-shot-state');
        if (line.textContent !== state) line.textContent = state;
    }

    els.picks.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-act]') : null;
        if (!b) return;
        var id = +b.closest('.imp-shot').getAttribute('data-id');
        var pick = picks.filter(function (p) { return p.id === id; })[0];
        if (!pick) return;
        if (b.getAttribute('data-act') === 'remove') { drop(pick, false); return; }
        open(current === pick ? null : pick);
        if (current) {
            els.preview.focus({ preventScroll: true });
            els.wrap.scrollIntoView({ block: 'nearest' });
        }
    });
    els.picks.addEventListener('input', function (e) {
        var id = +e.target.closest('.imp-shot').getAttribute('data-id');
        picks.forEach(function (p) { if (p.id === id) p.title = e.target.value; });
    });

    els.file.addEventListener('change', function () {
        add(els.file.files);
        els.file.value = '';   // picking the same file again still fires change
    });
    ['dragenter', 'dragover'].forEach(function (t) {
        els.drop.addEventListener(t, function (e) { e.preventDefault(); els.drop.classList.add('is-over'); });
    });
    ['dragleave', 'dragend', 'drop'].forEach(function (t) {
        els.drop.addEventListener(t, function () { els.drop.classList.remove('is-over'); });
    });
    // Photos dropped anywhere on the page are added, never opened over the form.
    function carriesFiles(e) {
        var t = e.dataTransfer && e.dataTransfer.types;
        return !!t && Array.prototype.indexOf.call(t, 'Files') !== -1;
    }
    window.addEventListener('dragover', function (e) { if (carriesFiles(e)) e.preventDefault(); });
    window.addEventListener('drop', function (e) {
        if (!carriesFiles(e)) return;
        e.preventDefault();
        add(e.dataTransfer.files);
    });

    // ---- preview and focal point ----
    var bigUrl = null;
    var bigFor = null;

    function open(p) {
        var was = current;
        current = p && p.thumb ? p : null;
        if (bigFor !== current) {
            if (bigUrl) URL.revokeObjectURL(bigUrl);
            bigUrl = current ? URL.createObjectURL(current.file) : null;
            bigFor = current;
            if (bigUrl) els.img.src = bigUrl;
            else els.img.removeAttribute('src');
        }
        els.wrap.hidden = !current;
        els.remove.hidden = picks.length !== 1 || uploading;
        if (current) drawFocal();
        if (current && current !== was) people.set(current.people);
        syncPeople();
        [was, current].forEach(function (x) {
            var li = x && tileOf(x);
            if (li) li.querySelector('.imp-shot-thumb').setAttribute('aria-pressed', x === current ? 'true' : 'false');
        });
    }
    els.remove.addEventListener('click', function () { if (picks[0]) drop(picks[0], false); });

    function drawFocal() {
        var x = Math.round(current.fx * 100);
        var y = Math.round(current.fy * 100);
        els.focal.style.left = (current.fx * 100) + '%';
        els.focal.style.top = (current.fy * 100) + '%';
        els.readout.textContent = 'Focal point ' + x + '% across, ' + y + '% down.';
    }
    function clamp01(v) { return v < 0 ? 0 : (v > 1 ? 1 : v); }

    els.preview.addEventListener('click', function (e) {
        var r = els.img.getBoundingClientRect();
        if (!current || uploading || !r.width || !r.height) return;
        current.fx = clamp01((e.clientX - r.left) / r.width);
        current.fy = clamp01((e.clientY - r.top) / r.height);
        drawFocal();
    });
    els.preview.addEventListener('keydown', function (e) {
        if (!current || uploading) return;
        var step = e.shiftKey ? 0.1 : 0.02;
        var dx = 0, dy = 0;
        if (e.key === 'ArrowLeft') dx = -step;
        else if (e.key === 'ArrowRight') dx = step;
        else if (e.key === 'ArrowUp') dy = -step;
        else if (e.key === 'ArrowDown') dy = step;
        else return;
        e.preventDefault();
        current.fx = clamp01(current.fx + dx);
        current.fy = clamp01(current.fy + dy);
        drawFocal();
    });

    // -------------------------------------------------------------------
    // Album: '' none, 'a{id}' an album, 'e{event}-{detail}' an event's, 'new'
    // -------------------------------------------------------------------

    /** The chosen album: {key, id, name, next, fields}; name '' = none. */
    function album() {
        var v = els.album.value;
        var none = { key: '', id: 0, name: '', next: 1 };
        if (v === 'new') {
            var n = els.albumName.value.trim();
            return n ? { key: 'new:' + n, id: 0, name: n, next: 1, fields: { name: n } } : none;
        }
        var hit = null;
        C.choices.albums.forEach(function (a) {
            if (v === 'a' + a.AlbumId) hit = { key: v, id: a.AlbumId, name: a.Name, next: a.Next };
        });
        C.choices.events.forEach(function (e) {
            if (v === 'e' + e.EventId + '-' + e.DetailId) {
                hit = { key: v, id: 0, name: e.Name, next: e.Next || 1, fields: { event_id: e.EventId, detail_id: e.DetailId } };
            }
        });
        return hit || none;
    }

    function onAlbum() {
        els.albumNew.hidden = els.album.value !== 'new';
        if (els.album.value === 'new') els.albumName.focus();
    }
    els.album.addEventListener('change', onAlbum);
    els.albumNew.hidden = els.album.value !== 'new';

    /** The album's id, finding or creating it on the server the first time. */
    function albumId() {
        var al = album();
        if (!al.key || C.donate) return Promise.resolve(0);   // a donation names the event itself
        if (al.id) return Promise.resolve(al.id);
        if (savedAlbum && savedAlbum.key === al.key) return Promise.resolve(savedAlbum.id);
        var fields = al.fields;
        fields.scope = C.scope;
        return Api.post('albumensure', fields).then(function (d) {
            savedAlbum = { key: al.key, id: d.album_id };
            return d.album_id;
        });
    }

    // -------------------------------------------------------------------
    // Photographer and credit
    // -------------------------------------------------------------------

    function radio(name) {
        var r = form.querySelector('input[name="' + name + '"]:checked');
        return r ? r.value : '';
    }

    function creditHint() {
        var v = els.credit.value.trim();
        if (v) {
            els.creditHint.textContent = 'Posts show it as “Photo: ' + v + '”.';
        } else if (radio('imp-who') === '1') {
            // The server fills a blank credit from the uploader's ORK persona: say so before they submit.
            els.creditHint.textContent = C.persona
                ? 'Left blank, posts show your ORK persona: “Photo: ' + C.persona + '”. Type another name or handle to use that instead.'
                : 'Left blank, posts show the name on your ORK account. Type a name or handle to use that instead.';
        } else {
            els.creditHint.textContent = '';
        }
    }

    function onWho() {
        var who = radio('imp-who');
        if (!who) return;
        els.creditField.hidden = false;
        if (who === '1') {
            els.creditLabel.textContent = 'Credit';
            els.creditOpt.textContent = '(optional)';
            els.credit.required = false;
            els.credit.placeholder = C.persona || 'Your name or social handle';
            if (!els.credit.value.trim()) els.credit.value = C.persona || '';
        } else {
            els.creditLabel.textContent = "Photographer's name or handle";
            els.creditOpt.textContent = '(required)';
            els.credit.required = true;
            els.credit.placeholder = 'For example, their persona or @handle';
            if (els.credit.value.trim() === (C.persona || '')) els.credit.value = '';
        }
        creditHint();
    }

    form.querySelectorAll('input[name="imp-who"]').forEach(function (r) { r.addEventListener('change', onWho); });
    els.credit.addEventListener('input', creditHint);

    // -------------------------------------------------------------------
    // Required fields -> submit button
    // -------------------------------------------------------------------

    function attestBoxes() { return form.querySelectorAll('input[name="imp-attest"]'); }

    /** What is still needed, in form order: {label, el: the control to go to}. */
    function missingItems() {
        var out = [];
        var many = picks.length > 1;
        if (!picks.length) out.push({ label: 'a photo', el: els.file });
        else if (picks.some(function (p) { return p.status === 'reading'; })) out.push({ label: 'a moment to read the photos', el: null });
        if (els.album.value === 'new' && !els.albumName.value.trim()) out.push({ label: 'the album’s name', el: els.albumName });
        if (picks.length && names().some(function (t) { return !t; })) {
            out.push({ label: C.donate ? 'an event or a title' : many ? 'a title or an album' : 'a title', el: els.title });
        }
        var who = radio('imp-who');
        if (!who) out.push({ label: many ? 'who took them' : 'who took it', el: form.querySelector('input[name="imp-who"]') });
        else if (who === '0' && !els.credit.value.trim()) out.push({ label: "the photographer's name", el: els.credit });
        if (!radio('imp-creq')) out.push({ label: 'the credit choice', el: form.querySelector('input[name="imp-creq"]') });
        var unticked = [];
        attestBoxes().forEach(function (b) { if (!b.checked) unticked.push(b); });
        if (unticked.length) out.push({ label: unticked.length === 1 ? '1 statement to confirm' : unticked.length + ' statements to confirm', el: unticked[0] });
        return out;
    }

    function listText(items) {
        if (items.length < 2) return items.join('');
        return items.slice(0, -1).join(', ') + ' and ' + items[items.length - 1];
    }

    function submitLabel() {
        var left = unsent().length;
        var failed = picks.some(function (p) { return p.status === 'failed'; });
        els.submit.innerHTML = '<i class="fas ' + (failed ? 'fa-rotate-right' : 'fa-upload') + '" aria-hidden="true"></i>'
            + (failed ? 'Try ' + photos(left) + ' again' : (C.donate ? 'Send ' : 'Upload ') + (left > 1 ? left + ' photos' : 'photo'));
    }

    function sync() {
        if (uploading || leaving) return;
        var many = picks.length > 1;
        var al = album();
        var t = names();
        picks.forEach(function (p, i) {
            var li = tileOf(p);
            if (li) li.querySelector('.imp-shot-title').placeholder = t[i] || 'Title';
        });
        els.titleOpt.textContent = al.name ? '(optional)' : '';
        els.title.placeholder = al.name && !many ? t[0] || Up.numbered(al.name, al.next) : (al.name || 'What is happening in the photo?');
        els.titleHint.hidden = !many;
        if (many && t[0]) {
            els.titleHint.textContent = 'Photos are numbered: “' + t[0] + '”, “' + t[1] + '”' + (t.length > 2 ? '…' : '.') + ' To name one yourself, type under it above.';
        } else {
            els.titleHint.textContent = 'One title for the set. Photos are numbered: “Shield wall 1”, “Shield wall 2”…';
        }
        els.covers.textContent = !picks.length ? 'These cover every photo you add here.'
            : many ? 'These cover all ' + picks.length + ' photos shown here. If one of them doesn’t fit, remove it first.' : 'These cover the photo shown here.';
        submitLabel();
        var m = missingItems().map(function (x) { return x.label; });
        els.submit.disabled = false;
        els.submit.setAttribute('aria-disabled', m.length ? 'true' : 'false');
        els.missing.textContent = m.length ? 'Still needed: ' + listText(m) + '.' : '';
        // The early-submit message goes once everything is in.
        if (!m.length && els.submitError.getAttribute('data-kind') === 'missing') {
            say(els.submitError, '', '');
            els.submitError.removeAttribute('data-kind');
        }
    }

    form.addEventListener('input', sync);
    form.addEventListener('change', sync);

    // Unsent photos are work to lose; the shell's bar asks before a link leaves.
    if (window.ImpShell && typeof window.ImpShell.registerDirty === 'function') {
        window.ImpShell.registerDirty('upload', function () { return !leaving && unsent().length > 0; });
    } else {
        window.addEventListener('beforeunload', function (e) {
            if (!leaving && unsent().length > 0) { e.preventDefault(); e.returnValue = ''; }
        });
    }
    var to = $('imp-donate-to');
    if (to) to.addEventListener('change', function () { window.location.href = C.uir + 'Imp/donate/' + to.value; });

    // -------------------------------------------------------------------
    // Submit
    // -------------------------------------------------------------------

    function setProgress(batch) {
        var sum = 0;
        var done = 0;
        batch.forEach(function (p) {
            sum += p.status === 'done' || p.status === 'failed' ? 1 : p.part * 0.95;
            if (p.status === 'done') done++;
        });
        var f = batch.length ? sum / batch.length : 1;
        els.progress.hidden = false;
        els.progress.firstElementChild.style.width = Math.round(f * 100) + '%';
        // Screen readers hear it in 10% steps, not every byte event.
        var step = Math.min(100, Math.floor(f * 10) * 10);
        if (els.progress.getAttribute('aria-valuenow') !== String(step)) {
            els.progress.setAttribute('aria-valuenow', String(step));
            els.progress.setAttribute('aria-valuetext', done + ' of ' + photos(batch.length) + (C.donate ? ' sent' : ' uploaded'));
        }
        els.submit.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i>'
            + (batch.length > 1 ? (C.donate ? 'Sent ' : 'Uploaded ') + done + ' of ' + batch.length : 'Uploading ' + Math.round(f * 100) + '%');
    }

    /** Lock or free every field while photos are on their way. */
    function lock(on) {
        uploading = on;
        form.querySelectorAll('input, textarea, select').forEach(function (i) { i.disabled = on; });
        picks.forEach(paint);
        els.submit.disabled = on;
        if (!on) { els.progress.hidden = true; if (current) open(current); }
    }

    function send(pick, title, shared, batch) {
        pick.status = 'sending';
        pick.part = 0;
        pick.error = '';
        paint(pick);
        return prepare(pick.file).then(function (ready) {
            var fd = new FormData();
            fd.append('photo', ready.blob, ready.name);
            Api.appendAll(fd, shared);
            Api.appendAll(fd, { Title: title, FocalX: pick.fx.toFixed(4), FocalY: pick.fy.toFixed(4), Players: pick.people.map(function (x) { return x.Id; }) });
            return Api.upload(C.donate ? 'donate' : 'upload', fd, function (f) { pick.part = f; paint(pick); setProgress(batch); });
        }, function () {
            throw new Error('We couldn’t read this photo. Remove it, or try a different file.');
        }).then(function (d) {
            pick.status = 'done';
            pick.photoId = d.photo_id;
            if (d.press_error) pressError = d.press_error;
        }, function (err) {
            pick.status = 'failed';
            pick.error = err.message;
            if (err.signedOut || err.csrf) throw err;   // every other photo would fail the same way
        });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (uploading || leaving) return;
        var titles = null;
        if (tags) tags.get();   // a tag typed but not entered is kept
        var need = missingItems();
        if (need.length) {
            sync();
            say(els.submitError, 'fa-circle-exclamation', (C.donate ? 'Before sending, add ' : 'Before uploading, add ') + listText(need.map(function (m) { return m.label; })) + '.');
            els.submitError.setAttribute('data-kind', 'missing');
            // The file input sits inside the drop zone, which shows the focus ring.
            if (need[0].el) need[0].el.focus();
            return;
        }
        say(els.submitError, '', '');
        els.submitError.removeAttribute('data-kind');
        var attest = {};
        (C.attestKeys || []).forEach(function (k) { attest[k] = false; });
        attestBoxes().forEach(function (b) { attest[b.value] = b.checked; });
        var shared = {
            scope: C.scope,
            Description: els.desc.value,
            Tags: tags ? tags.get() : [],
            CreditRequired: radio('imp-creq'),
            PhotographerIsUploader: radio('imp-who'),
            PhotographerCredit: els.credit.value.trim(),
            Attest: attest,
            // Optional Press Use (presskit-design §8.6): '1' or '0', never an attestation.
            PressUse: !!(els.pressUse && els.pressUse.checked)
        };
        if (C.donate) {
            var ev = album().fields || {};
            shared.EventId = ev.event_id || 0;
            shared.DetailId = ev.detail_id || 0;
        }
        titles = names();
        var batch = unsent();
        var stopped = null;
        els.missing.textContent = '';
        lock(true);
        setProgress(batch);
        albumId().then(function (id) {
            shared.AlbumId = id;
            return Up.runQueue(batch, AT_A_TIME, function (pick) {
                return send(pick, titles[picks.indexOf(pick)], shared, batch).then(null, function (err) { stopped = err; })
                    .then(function () { paint(pick); setProgress(batch); });
            }, function () { return !!stopped; }).then(function () { finish(id, stopped); });
        }).then(null, function (err) {
            lock(false);
            sync();
            say(els.submitError, 'fa-circle-exclamation', err.message);
        });
    });

    function finish(id, stopped) {
        var left = unsent();
        var sent = picks.length - left.length;
        if (left.length) {
            lock(false);
            sync();
            var why = stopped ? stopped.message : left[0].error;
            say(els.submitError, 'fa-circle-exclamation', (sent ? photos(sent) + (C.donate ? ' sent, ' : ' uploaded, ') + left.length + ' didn’t. ' : '')
                + (left.length === 1 || stopped || left.every(function (p) { return p.error === why; }) ? why : 'The reason is under each one.'));
            return;
        }
        leaving = true;
        els.submit.innerHTML = '<i class="fas fa-circle-check" aria-hidden="true"></i>' + (C.donate ? 'Sent' : 'Uploaded');
        var url = C.donate ? C.libraryUrl + '&sent=' + picks.length : C.libraryUrl + (id ? '&album=' + id : '') + (picks.length === 1 ? '&photo=' + encodeURIComponent(picks[0].photoId) : '')
            + (!id && picks.length > 1 ? '&mine=1' : '');
        if (pressError) {
            // The photos are in; only the optional Press Use failed. Say so before leaving.
            els.progress.hidden = true;
            els.submitError.innerHTML = '<i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>'
                + esc((picks.length === 1 ? 'Your photo was' : 'Your photos were') + (C.donate ? ' sent' : ' uploaded') + ', but press use was not saved: ' + pressError
                    + (C.donate ? '' : ' You can allow press use from each photo later.'))
                + ' <a class="imp-link" href="' + esc(url) + '">' + (picks.length === 1 ? 'Open the photo' : 'See the photos') + '</a></span>';
            els.submitError.hidden = false;
            return;
        }
        window.location.href = url;
    }

    draw();
    sync();
})();
