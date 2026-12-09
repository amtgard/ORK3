/*
 * My items (ImpPlan_mine.tpl; spec PL-S5, PL-S6; planner-design §8.1).
 *
 * The rows are printed by the server; this script:
 * - relabels each status pill and type word from ImpPlanCore.STATUS / TYPES
 *   (the one source of the Planner's words and icons);
 * - runs the row actions: Mark posted (a post with no channels), Mark done
 *   and Skip, through ImpPlanAjax/itemstatus (via 'list'). A row that closes
 *   shows its new status and loses its actions (the title is the link that
 *   opens the item). Post now is a link.
 * - runs the "my items" calendar feed (ImpPlanAjax/feed, kind 'mine'):
 *   Turn on, Copy link, and Reset link / Turn off behind the in-page confirm
 *   #impla-feed-confirm (no native dialogs). Turn on, Reset and Turn off
 *   reload the page so the card shows the server's state.
 *
 * Browser only; guarded by window.ImpConfig.planner.page === 'mine'.
 */
(function (root) {
    'use strict';
    if (typeof document === 'undefined') return;
    var C = root.ImpConfig || {};
    var P = C.planner || {};
    if (P.page !== 'mine' || !document.getElementById('impla-mine-root')) return;

    var Api = root.ImpApi, Core = root.ImpPlanCore || null;

    function $(id) { return document.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || document).querySelectorAll(sel)); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function own(o, k) { return o && Object.prototype.hasOwnProperty.call(o, k) ? o[k] : null; }

    var statusEl = $('impla-status'), errorEl = $('impla-error');
    function say(el, text) {
        if (!el) return;
        if (!text) { el.hidden = true; el.innerHTML = ''; return; }
        var icon = el.classList.contains('imp-msg-error') ? 'fa-circle-exclamation' : 'fa-circle-check';
        el.innerHTML = '<i class="fas ' + icon + '" aria-hidden="true"></i><span>' + esc(text) + '</span>';
        el.hidden = false;
    }
    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            btn.setAttribute('data-was', btn.innerHTML);
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i><span>' + esc(label) + '</span>';
        } else {
            btn.disabled = false;
            if (btn.hasAttribute('data-was')) btn.innerHTML = btn.getAttribute('data-was');
            btn.removeAttribute('data-was');
        }
    }

    if (!Api) {
        say(errorEl, "This page couldn't start. Reload the page to try again.");
        return;
    }
    Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });
    var SCOPE = String(C.scope || '');

    // ---- Words from ImpPlanCore (one source) ----

    function statusBits(key) {
        var s = Core && own(Core.STATUS, key);
        return s ? { label: s.label, icon: s.icon } : null;
    }
    function paintStatus(pill, key) {
        var b = statusBits(key);
        pill.className = 'impl-status impl-status-' + key;
        pill.setAttribute('data-status-pill', key);
        if (b) pill.innerHTML = '<i class="' + esc(b.icon) + '" aria-hidden="true"></i><span>' + esc(b.label) + '</span>';
    }
    qa('[data-status-pill]').forEach(function (pill) { paintStatus(pill, pill.getAttribute('data-status-pill')); });
    qa('[data-type-label]').forEach(function (el) {
        var t = Core && own(Core.TYPES, el.getAttribute('data-type-label'));
        if (t) el.innerHTML = '<i class="' + esc(t.icon) + '" aria-hidden="true"></i> ' + esc(t.label);
    });

    // ---- Row actions: Mark posted, Mark done, Skip ----

    var DONE_WORDS = { posted: 'Marked posted.', done: 'Marked done.', skipped: 'Skipped.' };
    var ACT_TO = { posted: 'posted', done: 'done', skip: 'skipped' };
    var root$ = $('impla-mine-root');
    root$.addEventListener('click', function (ev) {
        var btn = ev.target.closest ? ev.target.closest('button[data-act]') : null;
        if (!btn || !root$.contains(btn)) return;
        var li = btn.closest('li[data-item]');
        var to = own(ACT_TO, btn.getAttribute('data-act'));
        if (!li || !to) return;
        var id = +li.getAttribute('data-item');
        say(errorEl, '');
        busy(btn, true, 'Saving…');
        Api.post('ImpPlanAjax/itemstatus', { item_id: id, to: to, via: 'list' }).then(function (r) {
            var now = String(r.item_status || to);
            li.setAttribute('data-status', now);
            var pill = li.querySelector('[data-status-pill]');
            if (pill) paintStatus(pill, now);
            // A closed row loses its actions; past due and the OK note no longer apply.
            qa('.impla-mine-actions [data-act], .impla-mine-actions a[href*="&kit=1"]', li).forEach(function (el) { el.remove(); });
            qa('.impl-pastdue, .impla-mine-note', li).forEach(function (el) { el.remove(); });
            say(statusEl, own(DONE_WORDS, now) || 'Saved.');
        }, function (e) {
            busy(btn, false);
            say(errorEl, e.message);
        });
    });

    // ---- The "my items" calendar feed ----

    var feedCard = $('impla-feed');
    var feedErr = feedCard ? feedCard.querySelector('.impla-feed-error') : null;
    var confirmEl = $('impla-feed-confirm');
    var pendingOp = '', opener = null;
    var CONFIRM = {
        reset: {
            question: 'Reset the link? The old link stops working at once, so add the new one to your calendar.',
            button: 'Reset link', busy: 'Resetting…'
        },
        disable: {
            question: 'Turn off the feed? Calendars using this link stop getting your items. You can turn it on again later with a new link.',
            button: 'Turn off', busy: 'Turning off…'
        }
    };

    function feedOp(op, btn, label) {
        say(feedErr, '');
        busy(btn, true, label);
        return Api.post('ImpPlanAjax/feed', { scope: SCOPE, kind: 'mine', op: op }).then(function () {
            root.location.reload();
        }, function (e) {
            busy(btn, false);
            say(confirmEl && !confirmEl.hidden ? confirmEl.querySelector('.imp-msg-error') : feedErr, e.message);
        });
    }
    function closeConfirm(refocus) {
        if (!confirmEl) return;
        confirmEl.hidden = true;
        say(confirmEl.querySelector('.imp-msg-error'), '');
        if (opener) opener.setAttribute('aria-expanded', 'false');
        if (refocus && opener) opener.focus();
        pendingOp = '';
        opener = null;
    }
    function openConfirm(op, btn) {
        var c = own(CONFIRM, op);
        if (!confirmEl || !c) return;
        if (pendingOp === op) { closeConfirm(true); return; }
        if (opener) opener.setAttribute('aria-expanded', 'false');
        pendingOp = op;
        opener = btn;
        btn.setAttribute('aria-expanded', 'true');
        confirmEl.querySelector('[data-fill="question"]').textContent = c.question;
        var go = confirmEl.querySelector('[data-act="confirm"]');
        go.textContent = c.button;
        confirmEl.hidden = false;
        go.focus();
    }
    function copyLink() {
        var input = $('impla-feed-url'), note = $('impla-feed-copied');
        if (!input) return;
        var text = input.value;
        var done = function () { if (note) note.textContent = 'Copied. Paste it into your calendar app.'; };
        var fallback = function () {
            input.focus();
            input.select();
            if (note) note.textContent = 'Selected. Copy it with your device’s copy command.';
        };
        if (root.navigator && root.navigator.clipboard && typeof root.navigator.clipboard.writeText === 'function') {
            root.navigator.clipboard.writeText(text).then(done, fallback);
        } else {
            fallback();
        }
    }

    if (feedCard) {
        feedCard.addEventListener('click', function (ev) {
            var btn = ev.target.closest ? ev.target.closest('button') : null;
            if (!btn || !feedCard.contains(btn)) return;
            var op = btn.getAttribute('data-feed');
            if (op === 'enable') { feedOp('enable', btn, 'Turning on…'); return; }
            if (op === 'copy') { copyLink(); return; }
            if (op === 'reset' || op === 'disable') { openConfirm(op, btn); return; }
            var act = btn.getAttribute('data-act');
            if (act === 'cancel') { closeConfirm(true); return; }
            if (act === 'confirm' && pendingOp) feedOp(pendingOp, btn, CONFIRM[pendingOp].busy);
        });
        var urlInput = $('impla-feed-url');
        if (urlInput) urlInput.addEventListener('focus', function () { urlInput.select(); });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && pendingOp) closeConfirm(true);
        });
    }
})(typeof window !== 'undefined' ? window : this);
