/*
 * cms-editor-host.js — the page and post editors' shared host.
 *
 * cms/_editor_frame.tpl prints the markup and calls CmsEditorHost.init(config).
 * The blocks themselves belong to CmsBlockEditor (cms-block-editor.js); toasts,
 * dialogs, posting and the preview pane belong to CmsAdmin (cms-admin.js).
 *
 * One rule shapes this file: saving never changes a public page. A save to a
 * draft writes the draft; a save to a page that is live or scheduled writes a
 * private working copy on the server, and only the publish button moves that
 * copy to the public page. That is why autosave is safe on every page.
 */
window.CmsEditorHost = (function () {
    'use strict';

    var HISTORY_LABEL = {
        auto: 'Autosaved', save: 'Saved', publish: 'Went live', restore: 'Brought back from an earlier version'
    };

    function $(id) { return document.getElementById(id); }
    function each(list, fn) { Array.prototype.forEach.call(list, fn); }
    function slugify(s) {
        return String(s || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
    }
    function when(iso) {
        var d = new Date(iso);
        return isNaN(d) ? '' : d.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
    }

    function init(S) {
        var BE = window.CmsBlockEditor;
        var toast = CmsAdmin.toast;
        var post = CmsAdmin.post;
        var isPage = S.kind === 'page';
        var suffix = isPage ? '' : 'post';        // publish / publishpost …
        var idField = S.kind + '_id';

        var title = $('cmsTitle');
        var slug = $('cmsSlug');
        var hint = $('cmsSavedHint');
        var saveBtn = $('cmsSaveBtn');
        var pubBtn = $('cmsPubBtn');
        var edits = 0;            // bumps on every change, so typing during a save is not lost
        var savedEdits = 0;
        var booted = false;       // the first render is not an edit
        var inFlight = null;
        var blocked = false;      // the last save was refused; the reason stays on screen

        // The address follows the title until someone types their own, or it is public.
        var slugFollows = !S.slugLocked && S.status === 'draft'
            && (slug.value === '' || slug.value.replace(/-\d+$/, '') === slugify(title.value));

        function dirty() { return edits !== savedEdits; }
        function isPublic() { return S.status !== 'draft'; }

        function setHint(text, kind) {
            hint.textContent = text;
            hint.className = 'cms-editbar-hint' + (kind ? ' cms-editbar-hint-' + kind : '');
        }

        /* ---------------- what the bar says and offers ---------------- */
        function show(el, on) { if (el) { el.hidden = !on; } }
        function label(btn, text) { if (btn) { btn.querySelector('span').textContent = text; } }

        function paint() {
            var pending = S.hasDraft || (isPublic() && dirty());
            var badge = $('cmsStatusBadge');
            badge.className = 'ork-badge cms-badge cms-badge-' + S.status;
            badge.textContent = S.status === 'published' ? 'Published'
                : (S.status === 'scheduled' ? 'Goes live ' + when(S.publishedAt) : 'Draft');
            if (pending) { badge.textContent += ' · changes not live yet'; }

            if (pubBtn) {
                label(pubBtn, S.status === 'published' ? 'Update live ' + S.kind
                    : (S.status === 'scheduled' ? (pending ? 'Update scheduled ' + S.kind : 'Publish now') : 'Publish'));
                pubBtn.disabled = S.status === 'published' && !pending;
            }
            label($('cmsUnpubBtn'), S.status === 'scheduled' ? 'Cancel the schedule' : 'Take offline');
            show($('cmsUnpubBtn'), isPublic());
            show($('cmsScheduleBtn'), S.status !== 'published');
            show($('cmsDiscardBtn'), pending);
            show($('cmsHistoryBtn'), S.id > 0);

            var note = '';
            if (!S.canEdit) {
                note = 'You can look at this ' + S.kind + ' but not change it.';
            } else if (isPublic() && !S.canPublish) {
                note = 'This ' + S.kind + ' is public. Your changes stay private until someone who can publish makes them live.';
            }
            $('cmsEditNoteText').textContent = note;
            show($('cmsEditNote'), note !== '');

            $('cmsSlugPreview').textContent = slug.value;
            show($('cmsSlugFollows'), slugFollows);
            $('cmsSettingsSum').textContent = slug.value === '' ? '' : '/' + slug.value;
            var open = $('cmsPreviewOpen');
            open.href = S.previewUrl + S.id + S.scopeQuery;
            open.hidden = S.id <= 0;
            if ($('cmsDeleteBtn')) { show($('cmsDeleteBtn'), S.id > 0); }
        }

        /* ---------------- field errors ---------------- */
        function clearError(input) {
            input.classList.remove('cms-needs-value');
            input.removeAttribute('aria-invalid');
            var old = input.parentNode.querySelector('.cms-field-error');
            if (old) { old.remove(); }
        }
        function fieldError(input, message, suggest) {
            clearError(input);
            input.classList.add('cms-needs-value');
            input.setAttribute('aria-invalid', 'true');
            var p = document.createElement('p');
            p.className = 'cms-field-error';
            p.setAttribute('role', 'alert');
            p.textContent = message + ' ';
            if (suggest) {
                var use = document.createElement('button');
                use.type = 'button';
                use.className = 'cms-btn cms-btn-sm';
                use.textContent = 'Use “' + suggest + '”';
                use.addEventListener('click', function () {
                    input.value = suggest;
                    clearError(input);
                    markDirty();
                    save();
                });
                p.appendChild(use);
            }
            input.insertAdjacentElement('afterend', p);
        }

        /* ---------------- saving ---------------- */
        var timer = CmsAdmin.autosave({
            delay: 3000,
            enabled: function () { return S.canEdit; },
            save: function () { save(true); }
        });

        function markDirty() {
            if (!booted) { return; }
            edits++;
            if (!blocked) { setHint('Unsaved changes…', 'dirty'); }
            timer.schedule();
            preview.schedule();
            paint();
        }

        function params(isAuto) {
            var out = {
                title: title.value.trim(),
                slug: slug.value.trim(),
                slug_auto: slugFollows ? 1 : 0,
                autosave: isAuto ? 1 : 0,
                base_version: S.version || '',
                blocks: JSON.stringify(BE.serialize())
            };
            out[idField] = S.id;
            each(document.querySelectorAll('[data-param]'), function (el) {
                out[el.getAttribute('data-param')] = el.type === 'checkbox' ? (el.checked ? 1 : 0) : el.value.trim();
            });
            each(document.querySelectorAll('[data-media-param]'), function (el) {
                out[el.getAttribute('data-media-param')] = el.getAttribute('data-media-id') || 0;
            });
            return out;
        }

        /* Save; resolves true once what is on screen is stored. */
        function save(isAuto) {
            if (!S.canEdit) { return Promise.resolve(false); }
            if (inFlight) {
                return inFlight.then(function (ok) { return ok && dirty() ? save(isAuto) : ok; });
            }
            timer.cancel();
            if (title.value.trim() === '') {
                if (!isAuto) {
                    fieldError(title, 'Give this ' + S.kind + ' a title first.');
                    title.focus();
                }
                return Promise.resolve(false);
            }
            if (BE.hasJsonError()) {
                if (!isAuto) { BE.focusFirstError(); }
                return Promise.resolve(false);
            }

            var sent = edits;
            if (saveBtn) { saveBtn.disabled = true; }
            setHint('Saving…');
            var slow = setTimeout(function () { setHint('Still saving. The server is slow to answer.', 'dirty'); }, 15000);

            inFlight = post('save' + S.kind, params(isAuto)).then(function (res) {
                if (!res || !res.ok) { refused(res || {}, isAuto); return false; }
                blocked = false;
                savedEdits = sent;
                S.version = res.version || S.version;
                S.status = res.status || S.status;
                S.hasDraft = !!res.has_draft;
                clearError(slug);
                if (res.slug && slug.value.trim() !== res.slug && edits === sent) { slug.value = res.slug; }
                if (S.id <= 0) {
                    S.id = res[idField];
                    S.isNew = false;
                    try { history.replaceState(null, '', S.editUrl + S.id + S.scopeQuery); } catch (e) {}
                }
                setHint(dirty() ? 'Unsaved changes…' : 'Saved ' + new Date().toLocaleTimeString([], { timeStyle: 'short' }),
                    dirty() ? 'dirty' : 'saved');
                if (dirty()) { timer.schedule(); }
                return true;
            }).catch(function () {
                blocked = true;
                setHint('Not saved. Check your connection.', 'dirty');
                if (!isAuto) { toast('Could not reach the server. Your changes are still here.', 'error'); }
                return false;
            }).then(function (ok) {
                clearTimeout(slow);
                inFlight = null;
                if (saveBtn) { saveBtn.disabled = false; }
                paint();
                return ok;
            });
            return inFlight;
        }

        function refused(res, isAuto) {
            blocked = true;
            var message = res.error || 'Could not save.';
            if (res.field === 'slug') {
                $('cmsSettings').open = true;
                fieldError(slug, message, res.suggest);
                setHint('Not saved: fix the web address.', 'dirty');
                if (!isAuto) { slug.focus(); }
                return;
            }
            if (res.status === 12 || res.code === 12) {
                setHint('Not saved: someone else changed this ' + S.kind + '.', 'dirty');
                if (isAuto) { return; }
                CmsAdmin.confirm({
                    title: 'Someone else changed this ' + S.kind,
                    message: 'It was saved by someone else after you opened it. To see their version, cancel and reload the page. '
                        + 'Or save yours over it. Theirs stays in Earlier versions.',
                    okLabel: 'Save mine',
                    onOk: function () {
                        CmsAdmin.confirmClose();
                        S.version = res.version || '';
                        save();
                    }
                });
                return;
            }
            setHint('Not saved.', 'dirty');
            if (!isAuto) { toast(message, 'error'); }
        }

        /* Run a server action on this page, then repaint. Resolves the response or null. */
        function act(endpoint, data, btn) {
            data = data || {};
            data[idField] = S.id;
            if (btn) { btn.disabled = true; }
            return post(endpoint, data).then(function (res) {
                if (!res || !res.ok) { toast((res && res.error) || 'That did not work. Please try again.', 'error'); return null; }
                return res;
            }).catch(function () {
                toast('Could not reach the server.', 'error');
                return null;
            }).then(function (res) {
                if (btn) { btn.disabled = false; }
                if (res && res.status) { S.status = res.status; }
                if (res && res.version) { S.version = res.version; }
                paint();
                return res;
            });
        }

        function leave(url) {
            timer.cancel();
            savedEdits = edits;      // nothing to warn about any more
            window.location.href = url;
        }
        function reload() { leave(S.editUrl + S.id + S.scopeQuery); }

        function publish(at) {
            var ready = dirty() || S.id <= 0 ? save() : Promise.resolve(true);
            ready.then(function (ok) {
                if (!ok) { return; }
                act('publish' + suffix, at ? { published_at: at } : {}, pubBtn).then(function (res) {
                    if (!res) { return; }
                    S.hasDraft = false;
                    S.publishedAt = at || '';
                    slugFollows = false;
                    if (res.slug) { slug.value = res.slug; }
                    paint();
                    toast(res.status === 'scheduled' ? 'It goes live ' + when(at) + '.' : 'It is live.', 'ok');
                });
            });
        }

        /* ---------------- fields ---------------- */
        title.addEventListener('input', function () {
            clearError(title);
            if (slugFollows) { slug.value = slugify(title.value); clearError(slug); }
            markDirty();
        });
        slug.addEventListener('input', function () {
            slugFollows = false;
            clearError(slug);
            markDirty();
        });
        each(document.querySelectorAll('[data-param]'), function (el) {
            el.addEventListener(el.type === 'checkbox' || el.tagName === 'SELECT' ? 'change' : 'input', markDirty);
        });
        each(document.querySelectorAll('[data-count]'), function (el) {
            var out = document.querySelector('[data-count-for="' + el.id + '"]');
            var max = +el.getAttribute('data-count');
            var count = function () {
                out.textContent = el.value.length + '/' + max;
                out.classList.toggle('cms-meta-count-over', el.value.length > max);
            };
            el.addEventListener('input', count);
            count();
        });
        each(document.querySelectorAll('[data-media-param]'), function (box) {
            var clear = box.querySelector('[data-media-clear]');
            var set = function (ref) {
                var src = ref ? (ref.thumb || ref.src || '') : '';
                var thumb = document.createElement(src ? 'img' : 'div');
                thumb.className = 'cms-media-thumb' + (src ? '' : ' cms-empty-thumb');
                thumb.setAttribute('data-media-thumb', '');
                if (src) { thumb.src = src; thumb.alt = ''; } else { thumb.innerHTML = '<i class="fas fa-image" aria-hidden="true"></i>'; }
                box.querySelector('[data-media-thumb]').replaceWith(thumb);
                box.querySelector('[data-media-name]').textContent = src ? (ref.alt || 'Selected photo') : 'No photo chosen';
                box.setAttribute('data-media-id', ref ? ref.media_id : 0);
                clear.hidden = !src;
                markDirty();
            };
            box.querySelector('[data-media-choose]').addEventListener('click', function () { BE.pickMedia(set); });
            clear.addEventListener('click', function () { set(null); });
        });

        var type = $('cmsType');
        if (type) {
            type.addEventListener('change', function () {
                $('cmsTypeHelp').textContent = type.selectedOptions[0].getAttribute('data-help') || '';
                BE.setPageType(type.value);
                // Only a page nobody has written on yet gets the new kind's starter blocks.
                if (S.isNew && BE.isPristine()) { BE.seedFromPreset(type.value); }
            });
        }

        var inMenu = $('cmsInMenu');
        if (inMenu) {
            inMenu.addEventListener('change', function () {
                var want = inMenu.checked;
                (S.id > 0 ? Promise.resolve(true) : save()).then(function (ok) {
                    return ok ? act('pagemenu', { show: want ? 1 : 0 }, inMenu) : null;
                }).then(function (res) {
                    if (!res) { inMenu.checked = !want; return; }
                    toast(!want ? 'Taken out of the menu.'
                        : (S.status === 'published' ? 'Added to the menu.' : 'It joins the menu when it goes live.'), 'ok');
                });
            });
        }

        /* ---------------- buttons ---------------- */
        function on(id, fn) { var el = $(id); if (el) { el.addEventListener('click', fn); } }

        on('cmsSaveBtn', function () { save(); });
        on('cmsPubBtn', function () {
            // Changes to a scheduled page keep its date; with none waiting, publish now.
            publish(S.status === 'scheduled' && (S.hasDraft || dirty()) ? S.publishedAt : '');
        });

        on('cmsScheduleBtn', function () { CmsAdmin.modal.open($('cmsScheduleModal'), { preferTextInput: true }); });
        on('cmsScheduleOk', function () {
            var d = new Date($('cmsScheduleWhen').value);
            if (isNaN(d) || d <= new Date()) { toast('Pick a date and time in the future.', 'error'); return; }
            CmsAdmin.modal.close($('cmsScheduleModal'));
            publish(d.toISOString());
        });

        on('cmsUnpubBtn', function () {
            var go = function () {
                CmsAdmin.confirmClose();
                act('unpublish' + suffix).then(function (res) {
                    if (!res) { return; }
                    S.hasDraft = false;
                    paint();
                    toast('It is a draft again. Visitors cannot see it.', 'ok');
                });
            };
            if (S.status === 'scheduled') { go(); return; }
            CmsAdmin.confirm({
                title: 'Take this ' + S.kind + ' offline?',
                message: 'Visitors who open its address will see “page not found”. You can publish it again at any time.',
                okLabel: 'Take offline',
                onOk: go
            });
        });

        on('cmsDiscardBtn', function () {
            CmsAdmin.confirm({
                title: 'Discard your changes?',
                message: 'The editor goes back to what visitors see now.',
                okLabel: 'Discard changes',
                onOk: function () {
                    CmsAdmin.confirmBusy(true);
                    timer.cancel();
                    (inFlight || Promise.resolve()).then(function () {
                        return act('discarddraft', { owner_type: S.kind, owner_id: S.id });
                    }).then(function (res) {
                        CmsAdmin.confirmClose();
                        if (res) { reload(); }
                    });
                }
            });
        });

        on('cmsDeleteBtn', function () {
            CmsAdmin.confirm({
                title: 'Move this ' + S.kind + ' to the Trash?',
                message: (S.status === 'published' ? 'It disappears from the website. ' : '')
                    + 'You can restore it from the Trash.',
                okLabel: 'Move to Trash',
                onOk: function () {
                    CmsAdmin.confirmBusy(true);
                    act('delete' + S.kind).then(function (res) {
                        CmsAdmin.confirmClose();
                        if (res) { leave(S.listUrl); }
                    });
                }
            });
        });

        /* ---------------- earlier versions ---------------- */
        function historyRow(rev) {
            var li = document.createElement('li');
            var what = document.createElement('div');
            what.className = 'cms-history-what';
            what.textContent = when(rev.created_at);
            var small = document.createElement('small');
            small.textContent = (HISTORY_LABEL[rev.kind] || 'Saved') + (rev.author ? ' by ' + rev.author : '');
            what.appendChild(small);
            var look = document.createElement('a');
            look.className = 'cms-btn cms-btn-sm';
            look.target = '_blank';
            look.rel = 'noopener';
            look.href = S.previewUrl + S.id + S.scopeQuery + '&revision=' + rev.revision_id;
            look.textContent = 'Preview';
            li.append(what, look);
            if (S.canEdit) {
                var back = document.createElement('button');
                back.type = 'button';
                back.className = 'cms-btn cms-btn-sm';
                back.textContent = 'Restore';
                back.addEventListener('click', function () { restore(rev); });
                li.appendChild(back);
            }
            return li;
        }
        function restore(rev) {
            CmsAdmin.modal.close($('cmsHistoryModal'));
            CmsAdmin.confirm({
                title: 'Restore this version?',
                message: 'The editor goes back to the version from ' + when(rev.created_at) + '. '
                    + (isPublic() ? 'Visitors see no change until you update the live ' + S.kind + '.' : 'What you have now stays in Earlier versions.'),
                okLabel: 'Restore',
                okKind: 'cms-btn-primary',
                onOk: function () {
                    CmsAdmin.confirmBusy(true);
                    // Keep what is on screen as a version before it is replaced.
                    (dirty() ? save() : Promise.resolve(true)).then(function (ok) {
                        return ok ? act('restorerevision', { owner_type: S.kind, owner_id: S.id, revision_id: rev.revision_id }) : null;
                    }).then(function (res) {
                        CmsAdmin.confirmClose();
                        if (res) { reload(); }
                    });
                }
            });
        }
        on('cmsHistoryBtn', function () {
            post('revisions', { owner_type: S.kind, owner_id: S.id }).then(function (res) {
                if (!res || !res.ok) { throw new Error(); }
                var list = $('cmsHistoryList');
                list.replaceChildren.apply(list, res.revisions.map(historyRow));
                if (!res.revisions.length) { list.textContent = 'No earlier versions yet.'; }
                CmsAdmin.modal.open($('cmsHistoryModal'));
            }).catch(function () { toast('Could not load the earlier versions.', 'error'); });
        });

        /* ---------------- preview ---------------- */
        var preview = CmsAdmin.previewPane({
            live: function () {
                return post('previewblocks', {
                    owner_type: S.kind, owner_id: S.id, title: title.value.trim(), blocks: JSON.stringify(BE.serialize())
                }).then(function (res) {
                    if (!res || !res.ok || typeof res.html !== 'string') {
                        throw new Error((res && res.error) || 'The preview could not update. Your changes are safe.');
                    }
                    return res.html;
                });
            },
            onBlock: function (i) { BE.openBlock(i); },
            openPrefKey: 'cms_preview_open_' + S.kind
        });

        CmsAdmin.installOverflowMenus();
        CmsAdmin.guardUnsaved(dirty);

        S.boot.onDirty = markDirty;
        BE.init(S.boot);
        if (S.seed && BE.isEmpty()) { BE.seedFromPreset(S.boot.pageType); }
        booted = true;
        paint();
        if (S.isNew) { title.focus(); }
    }

    return { init: init };
})();
