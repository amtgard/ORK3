/*
 * Press block for the Photo Library's photo panel (presskit-design §8.5).
 *
 *   window.ImpPressLibrary.mount(panelEl, {photo, press, scope, role, onChange})
 *
 * imp-library.js calls mount() after every panel render, only when this
 * script is on the page. It appends a "Press" block to the panel:
 *   - "Press use: allowed ({version})" or "Press use: not allowed";
 *   - for the uploader (press.CanSet) a toggle, Allow press use / Withdraw
 *     press use, each behind an inline confirmation that says what happens
 *     -> ImpPressAjax/consent;
 *   - "In press kits: {n}";
 *   - Add to press kit (only when photo.CanPost and the Marketing shell has a
 *     Press Kit here): an inline form with the caption (40-word counter,
 *     persona reminder) and the audience (Marketing team / Public; Public is off
 *     without Press Use) -> ImpPressAjax/addphoto, then a success line with a
 *     link to the press kit.
 *
 * Ajax goes through ImpApi with full routes (spec R19; there is no
 * imp-press-api.js). After a change, onChange(message) redraws the panel from
 * the server; the block's last success line survives the redraw.
 *
 * photo: the ImpAjax/photo `photo` payload (PhotoId, CanPost, ...).
 * press: {Granted, Version, ChangedAt, CanSet, InKits} (Model_ImpPress::consent_state).
 * Needs ImpApi (configured by the page); ImpPressCore.wordCount when loaded.
 */
(function (root) {
    'use strict';

    var CAPTION_WORDS = 40;
    var CAPTION_CHARS = 600;
    var NO_CONSENT = 'No press use consent. Ask the uploader.';
    var PERSONA = 'Use persona names unless the person has agreed to be named.';
    var ALLOW_WHAT = 'News media will be able to download this photo from public press pages, with the credit.';
    var WITHDRAW_WHAT = "This photo will leave every public press page now. Coverage already published can't be recalled.";

    // The last success line, kept across the panel redraw that onChange causes.
    var flash = null; // {photoId, html}

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // Same rule as ImpPressText::wordCount (ImpPressCore.wordCount when loaded).
    function wordCount(text) {
        if (root.ImpPressCore && typeof root.ImpPressCore.wordCount === 'function') return root.ImpPressCore.wordCount(text);
        var t = String(text == null ? '' : text).trim();
        return t ? t.split(/\s+/).filter(Boolean).length : 0;
    }

    function pressKitUrl() {
        var shell = root.ImpShell;
        return (shell && typeof shell.url === 'function') ? shell.url('press') : '';
    }

    function icon(name) { return '<i class="fas ' + name + '" aria-hidden="true"></i>'; }

    function msg(el, kind, html) {
        if (!el) return;
        if (!html) { el.innerHTML = ''; el.hidden = true; return; }
        el.innerHTML = icon(kind === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check') + '<span>' + html + '</span>';
        el.hidden = false;
    }

    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            btn.setAttribute('data-label', btn.innerHTML);
            btn.disabled = true;
            btn.innerHTML = icon('fa-spinner') + esc(label);
        } else {
            btn.disabled = false;
            if (btn.hasAttribute('data-label')) btn.innerHTML = btn.getAttribute('data-label');
        }
    }

    function mount(panelEl, opts) {
        if (!panelEl || !opts || !opts.photo) return null;
        var photo = opts.photo;
        var photoId = parseInt(photo.PhotoId, 10) || 0;
        var press = opts.press || {};
        var granted = !!press.Granted;
        var isManager = opts.role === 'manager';
        var api = root.ImpApi;
        var kitUrl = pressKitUrl();
        var canAdd = !!photo.CanPost && kitUrl !== '' && !!api;

        var prior = panelEl.querySelector('.imp-press-lib');
        if (prior && prior.parentNode) prior.parentNode.removeChild(prior);

        var box = document.createElement('section');
        box.className = 'imp-press-lib';
        var hId = 'imp-press-lib-h-' + photoId;
        box.setAttribute('aria-labelledby', hId);

        var buttons = '';
        if (press.CanSet && api) {
            buttons += granted
                ? '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-press-act="withdraw" aria-expanded="false">'
                    + icon('fa-ban') + 'Withdraw press use</button>'
                : '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-press-act="allow" aria-expanded="false">'
                    + icon('fa-newspaper') + 'Allow press use</button>';
        }
        if (canAdd) {
            buttons += '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-press-act="add" aria-expanded="false">'
                + icon('fa-folder-plus') + 'Add to press kit</button>';
        }

        box.innerHTML = '<h3 class="imp-label" id="' + hId + '">' + icon('fa-newspaper') + ' Press</h3>'
            + '<p class="imp-release-line">' + (granted
                ? 'Press use: allowed (' + esc(press.Version || '') + ')'
                : 'Press use: not allowed') + '</p>'
            + '<p class="imp-release-line">In press kits: ' + (parseInt(press.InKits, 10) || 0) + '</p>'
            + '<div class="imp-msg imp-msg-ok" data-press-ok role="status" tabindex="-1" hidden></div>'
            + '<div class="imp-msg imp-msg-error" data-press-err role="alert" hidden></div>'
            + (buttons ? '<div class="imp-form-actions">' + buttons + '</div>' : '')
            + '<div data-press-slot></div>';

        var host = panelEl.querySelector('.imp-panel-info') || panelEl;
        var before = host.querySelector('.imp-meta');
        if (before && before.parentNode === host) host.insertBefore(box, before); else host.appendChild(box);

        var okEl = box.querySelector('[data-press-ok]');
        var errEl = box.querySelector('[data-press-err]');
        var slot = box.querySelector('[data-press-slot]');

        if (flash && flash.photoId === photoId) {
            msg(okEl, 'ok', flash.html);
            flash = null;
            okEl.focus({ preventScroll: true });
        }

        function closeSlot(restoreFocus) {
            var open = box.querySelector('.imp-form-actions [aria-expanded="true"]');
            slot.innerHTML = '';
            box.querySelectorAll('.imp-form-actions [data-press-act]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
            if (restoreFocus && open) open.focus();
        }

        /** Done: redraw through the library (keeping the line), or update in place. */
        function done(html) {
            if (typeof opts.onChange === 'function') {
                flash = { photoId: photoId, html: html };
                var r = opts.onChange();
                if (r && typeof r.then === 'function') {
                    r.then(null, function () { /* the panel shows its own error */ });
                }
                return;
            }
            closeSlot(false);
            msg(okEl, 'ok', html);
        }

        // ---- Press Use: allow / withdraw, each with an inline confirmation ----
        function openConsent(on, btn) {
            slot.innerHTML = on
                ? '<div class="imp-inline-form" data-press-step>'
                    + '<p>' + esc(ALLOW_WHAT) + '</p>'
                    + '<div class="imp-form-actions"><button type="button" class="imp-btn imp-btn-primary" data-press-act="yes">'
                    + icon('fa-newspaper') + 'Allow press use</button>'
                    + '<button type="button" class="imp-btn imp-btn-secondary" data-press-act="cancel">Cancel</button></div></div>'
                : '<div class="imp-confirm" data-press-step>'
                    + '<p>' + esc(WITHDRAW_WHAT) + '</p>'
                    + '<div class="imp-form-actions"><button type="button" class="imp-btn imp-btn-danger" data-press-act="yes">'
                    + icon('fa-ban') + 'Withdraw press use</button>'
                    + '<button type="button" class="imp-btn imp-btn-secondary" data-press-act="cancel">Keep press use</button></div></div>';
            btn.setAttribute('aria-expanded', 'true');
            var yes = slot.querySelector('[data-press-act="yes"]');
            yes.addEventListener('click', function () {
                msg(errEl, 'error', '');
                busy(yes, true, on ? 'Allowing…' : 'Withdrawing…');
                api.post('ImpPressAjax/consent', { photo_id: photoId, on: on }).then(function () {
                    done(esc(on ? 'Press use allowed.' : 'Press use withdrawn. This photo has left the public press pages.'));
                }, function (err) {
                    busy(yes, false);
                    msg(errEl, 'error', esc(err.message));
                });
            });
            yes.focus();
        }

        // ---- Add to press kit ----
        function openAdd(btn) {
            var cId = 'imp-press-cap-' + photoId;
            var nId = 'imp-press-capn-' + photoId;
            var pubLabel = isManager ? 'Public' : 'Public (an officer will need to approve)';
            slot.innerHTML = '<form class="imp-inline-form" novalidate>'
                + '<h3>Add to press kit</h3>'
                + '<div class="imp-field"><label class="imp-label" for="' + cId + '">Caption</label>'
                + '<textarea class="imp-textarea" id="' + cId + '" maxlength="' + CAPTION_CHARS + '" aria-describedby="' + nId + '"></textarea>'
                + '<p class="imp-hint" id="' + nId + '">' + esc(PERSONA) + ' <span data-press-count>0 / ' + CAPTION_WORDS + ' words</span></p></div>'
                + '<fieldset><legend class="imp-label">Who can see it</legend>'
                + '<label class="imp-check"><input type="radio" name="imp-press-aud-' + photoId + '" value="team" checked><span>Marketing team</span></label>'
                + '<label class="imp-check"><input type="radio" name="imp-press-aud-' + photoId + '" value="public"' + (granted ? '' : ' disabled') + '>'
                + '<span>' + esc(pubLabel) + '</span></label>'
                + (granted ? '' : '<p class="imp-hint">' + esc(NO_CONSENT) + '</p>')
                + '</fieldset>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions"><button type="submit" class="imp-btn imp-btn-primary">' + icon('fa-folder-plus') + 'Add to press kit</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary" data-press-act="cancel">Cancel</button></div>'
                + '</form>';
            btn.setAttribute('aria-expanded', 'true');
            var form = slot.querySelector('form');
            var cap = form.querySelector('textarea');
            var count = form.querySelector('[data-press-count]');
            var ferr = form.querySelector('.imp-msg-error');
            function sync() {
                var n = wordCount(cap.value);
                count.textContent = n + ' / ' + CAPTION_WORDS + ' words';
                count.setAttribute('data-over', n > CAPTION_WORDS ? '1' : '0');
            }
            cap.addEventListener('input', sync);
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var caption = cap.value.trim();
                var n = wordCount(caption);
                if (!caption) { msg(ferr, 'error', 'Add a caption.'); cap.focus(); return; }
                if (n > CAPTION_WORDS) { msg(ferr, 'error', 'Keep the caption to ' + CAPTION_WORDS + ' words or fewer.'); cap.focus(); return; }
                var aud = form.querySelector('input[type="radio"]:checked');
                var submit = form.querySelector('[type="submit"]');
                msg(ferr, 'error', '');
                busy(submit, true, 'Adding…');
                api.post('ImpPressAjax/addphoto', {
                    scope: opts.scope,
                    photo_id: photoId,
                    caption: caption,
                    audience: aud ? aud.value : 'team'
                }).then(function (d) {
                    var line = esc(d.audience === 'public' ? 'Added to the public press kit.' : 'Added to the press kit for the Marketing team.')
                        + (d.notice ? ' ' + esc(d.notice) : '')
                        + ' <a class="imp-link" href="' + esc(kitUrl) + '">Open the press kit</a>';
                    done(line);
                }, function (err) {
                    busy(submit, false);
                    msg(ferr, 'error', esc(err.message));
                });
            });
            cap.focus();
        }

        box.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-press-act]') : null;
            if (!b || !box.contains(b)) return;
            var act = b.getAttribute('data-press-act');
            if (act === 'cancel') { closeSlot(true); return; }
            if (act === 'yes') return; // handled on the button itself
            var wasOpen = b.getAttribute('aria-expanded') === 'true';
            closeSlot(false);
            msg(errEl, 'error', '');
            if (wasOpen) return;
            if (act === 'allow') openConsent(true, b);
            else if (act === 'withdraw') openConsent(false, b);
            else if (act === 'add') openAdd(b);
        });

        // Escape closes this block's form, not the whole panel.
        box.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' || !slot.firstChild) return;
            e.stopPropagation();
            closeSlot(true);
        });

        return box;
    }

    root.ImpPressLibrary = { mount: mount };
})(typeof window !== 'undefined' ? window : this);
