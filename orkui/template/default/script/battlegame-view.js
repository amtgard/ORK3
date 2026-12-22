/*
 * Battle game read view. Fills the empty Markdown containers from BglConfig.game.html through
 * BglSafe: DOMPurify when it loaded, otherwise an allowlist rebuild (text and basic formatting), so the rules stay readable
 * when the CDN does not load. Also wires the action buttons (More holds Print and Delete) and the Share jump.
 */
(function () {
    'use strict';
    var cfg = window.BglConfig || {};
    var game = cfg.game;
    if (!game) return;

    function fill(el, html) {
        if (window.BglSafe) window.BglSafe.fill(el, html);
        else el.textContent = String(html || '').replace(/<[^>]*>/g, ' ');   // safe script missing: plain text, never markup
    }

    var html = game.html || {};
    document.querySelectorAll('.bgl-md[data-md]').forEach(function (el) {
        fill(el, html[el.getAttribute('data-md')]);
    });
    var variants = html.variants || {};
    document.querySelectorAll('.bgl-md[data-md-variant]').forEach(function (el) {
        fill(el, variants[el.getAttribute('data-md-variant')]);
    });

    // ---------------------------------------------------------------- share panel (owner only)

    var share = cfg.share;
    var C = window.BglCore;
    var panel = document.getElementById('bgl-share');
    if (panel && share && game.can_edit) initShare();

    // ---------------------------------------------------------------- "Share" jumps to the panel

    var shareHead = document.getElementById('bgl-share-h');
    function jumpToShare() {
        var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        panel.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'start' });
        if (shareHead) shareHead.focus({ preventScroll: true });
        holdOnShare();
    }
    // Maps and the play row load late and sit above the panel on a phone: keep it in view until the reader takes over.
    function holdOnShare() {
        var page = document.querySelector('.bgl-game');
        if (!page || !window.ResizeObserver) return;
        var first = true, events = ['wheel', 'touchstart', 'pointerdown', 'keydown'];
        // Dragging the scrollbar sends no input event, only scrolls: one that leaves the panel farther away, on a page that
        // has not changed height, is the reader.
        var away = Infinity, height = page.offsetHeight;
        function distance() { return Math.abs(panel.getBoundingClientRect().top); }
        function scrolled() {
            var d = distance(), h = page.offsetHeight;
            if (h === height && d > away + 2) { stop(); return; }
            away = d; height = h;
        }
        var ro = new ResizeObserver(function () {
            if (first) { first = false; return; }   // the observer reports once on start, before anything moved
            panel.scrollIntoView({ block: 'start' });
            away = distance(); height = page.offsetHeight;
        });
        var stop = function () {
            ro.disconnect();
            clearTimeout(timer);
            window.removeEventListener('scroll', scrolled);
            events.forEach(function (e) { window.removeEventListener(e, stop); });
        };
        var timer = setTimeout(stop, 4000);
        events.forEach(function (e) { window.addEventListener(e, stop, { passive: true }); });
        window.addEventListener('scroll', scrolled, { passive: true });
        ro.observe(page);
    }
    var jump = document.getElementById('bgl-share-jump');
    if (panel && jump) {
        jump.addEventListener('click', function (e) { e.preventDefault(); jumpToShare(); });
    }
    if (panel && window.location && window.location.hash === '#bgl-share') jumpToShare();

    function post(action, data) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(cfg.uir + 'BattleGameAjax/' + action, {
            method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' }
        }).then(function (r) { return r.json(); }).catch(function () { return { status: 1, error: 'Network problem. Try again.' }; });
    }

    function initShare() {
        var statusEl = document.getElementById('bgl-share-status');
        var problemsEl = document.getElementById('bgl-share-problems');
        var saveBtn = document.getElementById('bgl-share-save');
        var linkOn = document.getElementById('bgl-link-on');
        var linkBox = document.getElementById('bgl-link-box');
        var linkUrl = document.getElementById('bgl-link-url');

        function setStatus(msg, isErr) {
            statusEl.textContent = msg || '';
            statusEl.classList.toggle('bgl-status-err', !!isErr);
        }

        function editLink(field) {
            var sec = C && C.sectionOfField ? C.sectionOfField(field) : null;
            return cfg.uir + 'BattleGame/edit/' + game.id + (sec ? '#bgl-sec-' + sec : '');
        }

        function showProblems(r) {
            problemsEl.textContent = '';
            var items = [];
            (r.problems || []).forEach(function (p) { items.push({ field: p.field, message: p.message }); });
            Object.keys(r.errors || {}).forEach(function (k) {
                var label = C && C.fieldLabel ? C.fieldLabel(k) : '';
                items.push({ field: k, message: (label ? label + ': ' : '') + r.errors[k] });
            });
            items.forEach(function (it) {
                var li = document.createElement('li');
                var a = document.createElement('a');
                a.href = editLink(it.field);
                a.textContent = it.message;
                li.appendChild(a);
                problemsEl.appendChild(li);
            });
            problemsEl.hidden = !items.length;
        }

        // Anything the server refuses with a list shows the list; a lost token reloads; the rest is a message.
        function refused(r) {
            if (r.csrf && window.orkAlert) {
                window.orkAlert({ title: 'Session expired', body: r.error || 'Reload the page and try again.', confirmLabel: 'Reload' }).then(function () { window.location.reload(); });
                return;
            }
            showProblems(r);
            setStatus(r.error || 'Could not save.', true);
        }

        function selected() {
            var r = panel.querySelector('input[name="bgl-visibility"]:checked');
            return r ? r.value : null;
        }

        saveBtn.addEventListener('click', function () {
            var vis = selected();
            if (!vis) return;
            saveBtn.disabled = true;
            setStatus('Saving...');
            post('set_visibility', { id: game.id, visibility: vis }).then(function (r) {
                saveBtn.disabled = false;
                if (r.status === 0) {
                    showProblems({});
                    setStatus(r.scope_label || 'Saved');
                    return;
                }
                refused(r);
            });
        });

        function showLink(url) {
            linkUrl.value = url || '';
            linkBox.hidden = !url;
            linkOn.checked = !!url;
        }

        linkOn.addEventListener('change', function () {
            var turningOn = linkOn.checked;
            var go = function () {
                linkOn.disabled = true;
                post('share_link', { id: game.id, mode: turningOn ? 'on' : 'off' }).then(function (r) {
                    linkOn.disabled = false;
                    if (r.status === 0) { showProblems({}); showLink(r.share_url); setStatus(turningOn ? 'Link is on.' : 'Link is off.'); return; }
                    showLink(turningOn ? '' : linkUrl.value);
                    linkOn.checked = !turningOn;
                    refused(r);
                });
            };
            if (turningOn || !window.orkConfirm) { go(); return; }
            window.orkConfirm({ title: 'Turn the link off?', body: 'The current link will stop working.', confirmLabel: 'Turn off' }).then(function (ok) {
                if (ok) go(); else linkOn.checked = true;
            });
        });

        document.getElementById('bgl-link-copy').addEventListener('click', function () {
            var done = function () { setStatus('Link copied.'); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(linkUrl.value).then(done, function () { linkUrl.select(); document.execCommand('copy'); done(); });
            } else { linkUrl.select(); document.execCommand('copy'); done(); }
        });

        document.getElementById('bgl-link-regen').addEventListener('click', function () {
            if (!window.orkConfirm) return;
            window.orkConfirm({ title: 'Make a new link?', body: 'The old link will stop working.', confirmLabel: 'Make new link' }).then(function (ok) {
                if (!ok) return;
                post('share_link', { id: game.id, mode: 'regenerate' }).then(function (r) {
                    if (r.status === 0) { showLink(r.share_url); setStatus('New link made.'); return; }
                    refused(r);
                });
            });
        });
    }

    // ---------------------------------------------------------------- copy and save (signed-in readers)

    var copyBtn = document.getElementById('bgl-copy');
    if (copyBtn && game.can_copy) {
        copyBtn.addEventListener('click', function () {
            copyBtn.disabled = true;
            var copyData = game.slug ? { id: game.id, slug: game.slug } : { id: game.id };
            var ownerSel = document.getElementById('bgl-copy-owner');
            if (ownerSel && window.BglCore) {
                var ow = window.BglCore.parseOwnerKey(ownerSel.value);
                copyData.owner_type = ow.type;
                copyData.owner_id = ow.id;
            }
            post('copy', copyData).then(function (r) {
                if (r.status === 0 && r.url) { window.location.href = r.url; return; }
                copyBtn.disabled = false;
                if (r.csrf && window.orkAlert) {
                    window.orkAlert({ title: 'Session expired', body: r.error || 'Reload the page and try again.', confirmLabel: 'Reload' }).then(function () { window.location.reload(); });
                } else if (window.orkAlert) {
                    window.orkAlert({ title: 'Could not copy', body: r.error || 'Try again.' });
                }
            });
        });
    }

    var saveBtn2 = document.getElementById('bgl-save');
    if (saveBtn2 && game.can_save) {
        var saved = !!game.saved;
        var paint = function (count) {
            saveBtn2.setAttribute('aria-pressed', saved ? 'true' : 'false');
            saveBtn2.querySelector('.bgl-save-label').textContent = saved ? 'Saved' : 'Save';
            var icon = saveBtn2.querySelector('i');
            if (icon) icon.className = (saved ? 'fas' : 'far') + ' fa-bookmark';
            var c = document.getElementById('bgl-save-count');
            if (c && typeof count === 'number') c.textContent = count > 0 ? String(count) : '';
        };
        saveBtn2.addEventListener('click', function () {
            saveBtn2.disabled = true;
            var payload = { id: game.id };
            if (!saved && game.slug) payload.slug = game.slug;
            post(saved ? 'unsave' : 'save', payload).then(function (r) {
                saveBtn2.disabled = false;
                if (r.status === 0) { saved = !!r.saved; paint(r.save_count); return; }
                if (window.orkAlert) window.orkAlert({ title: 'Could not update your saved games', body: r.error || 'Try again.' });
            });
        });
    }

    // ---------------------------------------------------------------- "We played this" (people who can sign players in)

    var playBox = document.getElementById('bgl-play');
    if (playBox && cfg.csrf) {
        post('play_parks', {}).then(function (r) {
            if (!r || r.status !== 0 || !(r.parks || []).length) return;
            var parks = r.parks;
            playBox.hidden = false;
            playBox.appendChild(el('span', 'bgl-play-label', 'We played this at'));
            var sel = document.createElement('select');
            sel.id = 'bgl-play-park';
            sel.setAttribute('aria-label', 'Park');
            parks.forEach(function (p) { var o = document.createElement('option'); o.value = String(p.id); o.textContent = p.name; sel.appendChild(o); });
            var day = document.createElement('input');
            day.type = 'date';
            day.id = 'bgl-play-date';
            day.setAttribute('aria-label', 'Day');
            var now = new Date();
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            // The server's today and its 30-day window decide what is accepted, so they also bound the picker.
            var today = /^\d{4}-\d{2}-\d{2}$/.test(cfg.today || '') ? cfg.today : now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate());
            var from = new Date(today + 'T12:00:00Z');
            from.setUTCDate(from.getUTCDate() - 30);
            day.value = today; day.max = today;
            day.min = from.getUTCFullYear() + '-' + pad(from.getUTCMonth() + 1) + '-' + pad(from.getUTCDate());
            var go = document.createElement('button');
            go.type = 'button'; go.className = 'bgl-btn'; go.id = 'bgl-play-go'; go.textContent = 'Log it';
            var msg = el('span', 'bgl-play-msg');
            msg.setAttribute('role', 'status');
            playBox.appendChild(sel); playBox.appendChild(day); playBox.appendChild(go); playBox.appendChild(msg);
            go.addEventListener('click', function () {
                go.disabled = true;
                var f = { id: game.id, park_id: sel.value, date: day.value };
                if (game.slug) f.slug = game.slug;
                post('play_log', f).then(function (res) {
                    go.disabled = false;
                    if (res.status === 0) {
                        // A game can be played several times a day: each tap logs one more play (a double tap within seconds is one).
                        msg.textContent = res.existing ? 'Already logged a moment ago.' : 'Logged. Play it again later? Log it again.';
                        // The slot is a no-op unless an addition registered for it (no registry, no addition: nothing happens).
                        if (res.play_id && window.BglSlots && typeof window.BglSlots.render === 'function') {
                            window.BglSlots.render('play_logged', { play_id: res.play_id, game: game, park_id: sel.value, date: day.value, uir: cfg.uir, csrf: cfg.csrf || '' }, playBox);
                        }
                    } else if (res.csrf) {
                        msg.textContent = 'Your session expired. Reload the page and try again.';
                    } else {
                        msg.textContent = res.error || 'Could not log it. Try again.';
                    }
                }).catch(function () {
                    go.disabled = false;
                    msg.textContent = 'Could not log it. Try again.';
                });
            });
        });
    }

    // ---------------------------------------------------------------- moderation and history

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text) e.textContent = text;
        return e;
    }

    /** A themed dialog with a required reason (there is no prompt helper). Resolves to the reason, or null on cancel. */
    function askReason(opts) {
        return new Promise(function (resolve) {
            var overlay = el('div', 'bgl-modal-overlay');
            var box = el('div', 'bgl-modal');
            box.setAttribute('role', 'dialog');
            box.setAttribute('aria-modal', 'true');
            box.setAttribute('aria-labelledby', 'bgl-modal-title');
            var title = el('h2', 'bgl-modal-title', opts.title);
            title.id = 'bgl-modal-title';
            var body = el('p', 'bgl-modal-body', opts.body);
            var label = el('label', 'bgl-modal-label', 'Reason');
            var area = document.createElement('textarea');
            area.id = 'bgl-modal-reason';
            area.maxLength = 300;
            area.rows = 4;
            label.setAttribute('for', area.id);
            var err = el('p', 'bgl-status bgl-status-err');
            err.setAttribute('role', 'alert');
            var row = el('div', 'bgl-modal-actions');
            var cancel = el('button', 'bgl-btn', 'Cancel');
            cancel.type = 'button';
            var go = el('button', 'bgl-btn ' + (opts.danger ? 'bgl-btn-danger' : 'bgl-btn-primary'), opts.confirmLabel);
            go.type = 'button';
            row.appendChild(cancel);
            row.appendChild(go);
            [title, body, label, area, err, row].forEach(function (n) { box.appendChild(n); });
            overlay.appendChild(box);
            document.body.appendChild(overlay);
            var trap = window.orkDialogTrap ? window.orkDialogTrap(box, { onEscape: function () { close(null); }, initialFocus: area }) : null;
            function close(v) {
                if (typeof trap === 'function') trap();
                overlay.remove();
                resolve(v);
            }
            cancel.addEventListener('click', function () { close(null); });
            overlay.addEventListener('mousedown', function (e) { if (e.target === overlay) close(null); });
            go.addEventListener('click', function () {
                var v = area.value.trim();
                if (v === '') { err.textContent = 'Please give a reason.'; area.focus(); return; }
                close(v);
            });
        });
    }

    function moderate(btn, action, data, failTitle) {
        btn.disabled = true;
        post(action, data).then(function (r) {
            if (r.status === 0) { window.location.reload(); return; }
            btn.disabled = false;
            if (window.orkAlert) window.orkAlert({ title: failTitle, body: r.error || 'Try again.' });
        });
    }

    var unshareBtn = document.getElementById('bgl-unshare');
    if (unshareBtn && game.can_unshare) {
        unshareBtn.addEventListener('click', function () {
            askReason({ title: 'Unshare this game?', body: "It becomes private to its owner, who can't share it again until the hold is released. The owner will see your reason.", confirmLabel: 'Unshare', danger: false }).then(function (reason) {
                if (reason !== null) moderate(unshareBtn, 'unshare', { id: game.id, reason: reason, subject: 'game' }, 'Could not unshare');
            });
        });
    }
    var removeBtn = document.getElementById('bgl-remove');
    if (removeBtn && game.can_remove) {
        removeBtn.addEventListener('click', function () {
            askReason({ title: 'Remove this game?', body: 'It disappears for everyone except ORK admins. You can restore it later.', confirmLabel: 'Remove', danger: true }).then(function (reason) {
                if (reason !== null) moderate(removeBtn, 'remove', { id: game.id, reason: reason, subject: 'game' }, 'Could not remove');
            });
        });
    }
    var linkOffBtn = document.getElementById('bgl-link-off-mod');
    if (linkOffBtn && game.can_link_off) {
        linkOffBtn.addEventListener('click', function () {
            askReason({ title: 'Turn off the share link?', body: "The link stops working. Nothing else changes: the game keeps its sharing and its keeper can make a new link. The keeper will see your reason.", confirmLabel: 'Turn off the link', danger: false }).then(function (reason) {
                if (reason !== null) moderate(linkOffBtn, 'link_off', { id: game.id, reason: reason, subject: 'game' }, 'Could not turn off the link');
            });
        });
    }
    var restoreBtn = document.getElementById('bgl-restore');
    if (restoreBtn && game.can_restore && window.orkConfirm) {
        restoreBtn.addEventListener('click', function () {
            window.orkConfirm({ title: 'Restore this game?', body: 'It returns to how it was before it was removed.', confirmLabel: 'Restore' }).then(function (ok) {
                if (ok) moderate(restoreBtn, 'restore', { id: game.id, subject: 'game' }, 'Could not restore');
            });
        });
    }
    var releaseBtn = document.getElementById('bgl-release');
    if (releaseBtn && game.can_release && window.orkConfirm) {
        releaseBtn.addEventListener('click', function () {
            window.orkConfirm({ title: 'Release this game?', body: 'The owner will be able to share it again.', confirmLabel: 'Release' }).then(function (ok) {
                if (ok) moderate(releaseBtn, 'release', { id: game.id, subject: 'game' }, 'Could not release');
            });
        });
    }

    var ACTION_WORDS = {
        create: 'Created', copy: 'Copied', delete: 'Deleted', visibility: 'Changed who can see it',
        link_on: 'Turned on the share link', link_off: 'Turned off the share link', link_regen: 'Made a new share link',
        unshare: 'Unshared', release: 'Released the hold', remove: 'Removed', restore: 'Restored',
        mod_link_off: 'An officer or admin turned off the share link', admin_read: 'An ORK admin read it while it was not active',
        credit_confirm: 'Confirmed their credit', credit_remove: 'Removed their credit'
    };
    var VIS_WORDS = { private: 'private', park: 'park', kingdom: 'kingdom', public: 'everyone' };
    function visWord(k) { return VIS_WORDS[k] || k; }
    function historyLine(row) {
        var words = ACTION_WORDS[row.action] || row.action;
        if (row.action === 'transfer' && window.BglCore) words = window.BglCore.historyWords(row);
        var d = row.detail || '';
        if (row.action === 'copy') words = d !== '' ? 'Copied ' + d : 'Copied from another game';
        else if (row.action === 'visibility' && /^(\w+) -> (\w+)$/.test(d)) words = 'Shared with ' + visWord(d.split(' -> ')[0]) + ' \u2192 ' + visWord(d.split(' -> ')[1]);
        else if (d !== '' && (row.action === 'unshare' || row.action === 'remove' || row.action === 'visibility' || row.action === 'mod_link_off')) words += ': ' + d;
        var when = row.at ? new Date(String(row.at).replace(' ', 'T')) : null;
        var dateText = when && !isNaN(when) ? when.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '';
        var who = row.by && row.by.persona ? row.by.persona : '';
        return [dateText, who, words].filter(Boolean).join(' · ');
    }
    var historyEl = document.getElementById('bgl-history');
    if (historyEl) {
        var historyLoaded = false;
        historyEl.addEventListener('toggle', function () {
            if (!historyEl.open || historyLoaded) return;
            historyLoaded = true;
            var list = document.getElementById('bgl-history-list');
            list.textContent = '';
            list.appendChild(el('li', 'bgl-muted', 'Loading...'));
            post('activity', { id: game.id }).then(function (r) {
                list.textContent = '';
                if (r.status !== 0) { historyLoaded = false; list.appendChild(el('li', 'bgl-status-err', r.error || 'Could not load the history.')); return; }
                if (!(r.rows || []).length) { list.appendChild(el('li', 'bgl-muted', 'Nothing yet.')); return; }
                r.rows.forEach(function (row) { list.appendChild(el('li', '', historyLine(row))); });
            });
        });
    }

    // ---------------------------------------------------------------- credits that name the viewer (review gatekeeper-18)

    document.querySelectorAll('.bgl-my-credit[data-credit-id]').forEach(function (box) {
        var creditId = box.getAttribute('data-credit-id');
        var statusEl = box.querySelector('.bgl-status');
        box.querySelectorAll('.bgl-credit-act').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var act = btn.getAttribute('data-act') === 'confirm' ? 'confirm' : 'remove';
                var run = function () {
                    btn.disabled = true;
                    if (statusEl) statusEl.textContent = act === 'confirm' ? 'Confirming...' : 'Removing...';
                    post('credit_' + act, { credit_id: creditId }).then(function (r) {
                        if (r && r.status === 0) { window.location.reload(); return; }
                        btn.disabled = false;
                        if (statusEl) statusEl.textContent = r && r.csrf ? 'Your session expired. Reload the page and try again.' : ((r && r.error) || 'Could not save. Try again.');
                    });
                };
                if (act === 'confirm' || !window.orkConfirm) { run(); return; }
                window.orkConfirm({ title: 'Remove your credit?', body: "Your name comes off this game. Its keepers can see in the game's history that you removed it.", confirmLabel: 'Remove', danger: true }).then(function (ok) {
                    if (ok) run();
                });
            });
        });
    });

    var printBtn = document.getElementById('bgl-print');
    if (printBtn) printBtn.addEventListener('click', function () { window.print(); });

    // ---------------------------------------------------------------- move to another keeper (phase 11)

    var moveBtn = document.getElementById('bgl-transfer-go');
    var moveSel = document.getElementById('bgl-transfer-to');
    if (moveBtn && moveSel && game.can_transfer && window.BglCore) {
        var moveStatus = document.getElementById('bgl-transfer-status');
        moveBtn.addEventListener('click', function () {
            var to = window.BglCore.parseOwnerKey(moveSel.value);
            var toLabel = moveSel.options[moveSel.selectedIndex] ? moveSel.options[moveSel.selectedIndex].textContent : 'the new keeper';
            if (!window.orkConfirm) return;
            var toPlayer = to.type === 'player';
            window.orkConfirm({
                title: 'Move this game to ' + toLabel + '?',
                body: toPlayer
                    ? 'It becomes a personal game of yours: only you can edit it, and the officers who could edit it lose that. Its sharing is checked again.'
                    : 'The officers of ' + toLabel + ' will be able to edit it, and you will no longer manage it unless you are one of them. Its sharing is checked again.',
                confirmLabel: 'Move it', danger: false
            }).then(function (ok) {
                if (!ok) return;
                moveBtn.disabled = true;
                if (moveStatus) moveStatus.textContent = 'Moving...';
                post('transfer', { id: game.id, owner_type: to.type, owner_id: to.id }).then(function (r) {
                    if (r.status === 0) { window.location.reload(); return; }
                    moveBtn.disabled = false;
                    if (moveStatus) moveStatus.textContent = '';
                    if (r.csrf && window.orkAlert) {
                        window.orkAlert({ title: 'Session expired', body: r.error || 'Reload the page and try again.', confirmLabel: 'Reload' }).then(function () { window.location.reload(); });
                    } else if (window.orkAlert) {
                        window.orkAlert({ title: 'Could not move it', body: r.error || 'Try again.' });
                    }
                });
            });
        });
    }

    var delBtn = document.getElementById('bgl-delete');
    if (delBtn && game.can_edit) {
        delBtn.addEventListener('click', function () {
            if (!window.orkConfirm) return;
            var org = game.owner && game.owner.type !== 'player' && window.BglCore ? window.BglCore.ownerBadge(game.owner) : '';
            window.orkConfirm({ title: 'Delete this game?', body: org ? 'It will be removed for every officer of ' + org + '. This cannot be undone.' : 'It will be removed from your games.', confirmLabel: 'Delete', danger: true }).then(function (ok) {
                if (!ok) return;
                delBtn.disabled = true;
                var fd = new FormData();
                fd.append('id', game.id);
                fetch(cfg.uir + 'BattleGameAjax/delete', {
                    method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' }
                }).then(function (r) { return r.json(); }).catch(function () { return { status: 1, error: 'Network problem. Try again.' }; })
                    .then(function (r) {
                        if (r.status === 0) { window.location.href = cfg.uir + 'BattleGame/index'; return; }
                        delBtn.disabled = false;
                        if (window.orkAlert) window.orkAlert({ title: 'Could not delete', body: r.error || 'Try again.' });
                    });
            });
        });
    }
})();
