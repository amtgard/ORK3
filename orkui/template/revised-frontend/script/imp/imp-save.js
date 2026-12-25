/*
 * ImpSave: the ORK's standard save button, for Marketing's pages.
 *
 * The look and the timing are the ones .kn-admin-save-btn / knSaveDone() use on
 * the kingdom and park admin panels, and the state classes keep the same names:
 *
 *   gray                    nothing to save
 *   green, .kn-save-dirty   unsaved changes
 *   green, .kn-save-done    the icon springs into a check and the button reads
 *                           "Saved!" for 3 seconds, then it is itself again
 *
 * A button opts in with class imp-btn-save (imp.css).
 *
 *   ImpSave.dirty(btn, on)        unsaved changes, or none
 *   ImpSave.watch(el, btn, probe) keeps dirty() right as el is edited -> refresh()
 *   ImpSave.track(btn, el, state) the same, plus words beside the button in el, for an
 *                                 editor that is saved again and again -> check(now)
 *   ImpSave.saving(btn, on)       the request is running: spinner, "Saving…"
 *   ImpSave.done(btn, say)        it was saved. -> Promise, resolved HOLD_MS later:
 *                                 wait for it before closing the form or leaving
 *                                 the page, so the check is seen
 *   ImpSave.copied(btn)           the same check on a Copy button ("Copied!")
 *   ImpSave.label(btn, text)      the button's own label, whatever it shows now
 *
 * While it reads "Saved!" the button keeps focus and swallows clicks. A new edit
 * ends that at once: a press on unsaved work always saves. `say` is what a
 * screen reader hears; by default "Save settings" gives "Settings saved", and
 * false says nothing (for a page that says it in words of its own).
 */
(function (root) {
    'use strict';

    var DONE_MS = 3000;
    var HOLD_MS = 700;
    var CLEAN_MS = 400;
    var DIRTY = 'kn-save-dirty', DONE = 'kn-save-done';

    /** 'Save settings' -> 'Settings saved'; anything else -> 'Saved'. */
    function savedWords(label) {
        var t = String(label == null ? '' : label).replace(/\s+/g, ' ').trim();
        var m = /^save\s+(\S.*)$/i.exec(t);
        return m ? m[1].charAt(0).toUpperCase() + m[1].slice(1) + ' saved' : 'Saved';
    }

    /** One polite live region for the page, the one knSaveDone() looks for too. */
    function announce(text) {
        var doc = root.document;
        if (!text || !doc || !doc.body) return;
        var live = doc.getElementById('kn-save-status');
        if (!live) {
            live = doc.createElement('div');
            live.id = 'kn-save-status';
            live.className = 'kn-sr-status rp-sr-only';
            live.setAttribute('role', 'status');
            live.setAttribute('aria-live', 'polite');
            doc.body.appendChild(live);
        }
        // Cleared first, so the same words are announced again.
        live.textContent = '';
        clearTimeout(live._knTimer);
        live._knTimer = setTimeout(function () { live.textContent = text; }, 60);
    }

    // btn._impSave: {html, focus, mode, timer} while the button shows something else.

    function enter(btn, mode) {
        var st = btn._impSave;
        if (!st) {
            st = btn._impSave = { html: btn.innerHTML, focus: root.document && root.document.activeElement === btn, timer: null };
        }
        // Never narrower than it has been since the press, so nothing beside it twitches.
        var w = btn.getBoundingClientRect ? btn.getBoundingClientRect().width : 0;
        if (w > 0) btn.style.minWidth = Math.ceil(w) + 'px';
        clearTimeout(st.timer);
        st.timer = null;
        st.mode = mode;
        return st;
    }
    /** Focus stays on the button through a save (a disabled button loses it), unless it went elsewhere. */
    function refocus(btn, st) {
        var doc = root.document;
        if (st.focus && doc && (!doc.activeElement || doc.activeElement === doc.body) && btn.focus) btn.focus({ preventScroll: true });
    }
    function leave(btn) {
        var st = btn && btn._impSave;
        if (!st) return;
        clearTimeout(st.timer);
        btn._impSave = null;
        btn.innerHTML = st.html;
        btn.style.minWidth = '';
        btn.classList.remove(DONE);
        btn.removeAttribute('aria-disabled');
        btn.removeAttribute('aria-busy');
        if (st.mode === 'saving') btn.disabled = false;
        refocus(btn, st);
    }

    function saving(btn, on) {
        if (!btn) return;
        if (!on) {
            if (btn._impSave && btn._impSave.mode === 'saving') leave(btn);
            return;
        }
        enter(btn, 'saving');
        btn.classList.remove(DONE);
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i><span>Saving…</span>';
    }

    function guard(btn) {
        if (btn._impSaveGuard) return;
        btn._impSaveGuard = true;
        // Capture runs before the button's own handlers, so a second press does nothing.
        btn.addEventListener('click', function (e) {
            if (btn.classList.contains(DONE)) { e.preventDefault(); e.stopImmediatePropagation(); }
        }, true);
    }

    function check(btn, word) {
        btn.innerHTML = '<i class="fas fa-check kn-save-icon-pop" aria-hidden="true"></i><span>' + word + '</span>';
    }

    function done(btn, say) {
        if (btn) {
            var st = enter(btn, 'done');
            if (say === undefined) {
                var tmp = root.document.createElement('div');
                tmp.innerHTML = st.html;
                say = savedWords(tmp.textContent);
            }
            guard(btn);
            btn.disabled = false;
            btn.removeAttribute('aria-busy');
            btn.classList.remove(DIRTY);
            btn.classList.add(DONE);
            btn.setAttribute('aria-disabled', 'true');
            check(btn, 'Saved!');
            refocus(btn, st);
            st.timer = setTimeout(function () { leave(btn); }, DONE_MS);
        }
        announce(say);
        return new Promise(function (resolve) { setTimeout(resolve, HOLD_MS); });
    }

    function copied(btn) {
        if (!btn) return;
        var st = enter(btn, 'copied');
        check(btn, 'Copied!');
        st.timer = setTimeout(function () { leave(btn); }, DONE_MS);
    }

    function dirty(btn, on) {
        if (!btn) return;
        if (on && btn._impSave && btn._impSave.mode === 'done') leave(btn);
        btn.classList.toggle(DIRTY, !!on);
    }

    /**
     * Repaints btn whenever el is edited. probe() -> bool; without one, el is a
     * form and it is dirty while its fields differ from what they are now.
     */
    function watch(el, btn, probe) {
        if (!el || !btn) return function () {};
        var values = function () {
            return JSON.stringify(Array.prototype.map.call(el.elements || [], function (f) {
                return f.type === 'checkbox' || f.type === 'radio' ? f.checked : f.value;
            }));
        };
        var was = probe ? null : values();
        var refresh = function () { dirty(btn, probe ? probe() : values() !== was); };
        var soon = 0;
        // After the page's own handlers have taken the edit in.
        var later = function () { clearTimeout(soon); soon = setTimeout(refresh, 0); };
        ['input', 'change', 'click'].forEach(function (ev) { el.addEventListener(ev, later); });
        refresh();
        return refresh;
    }

    var STATES = {
        'new': ['fa-circle', 'Not saved yet', 'Not saved'],
        dirty: ['fa-circle', 'Unsaved changes', 'Unsaved'],
        saved: ['fa-check', 'All changes saved', 'Saved']
    };
    /**
     * state() -> 'new' (never saved), 'dirty', 'saved' or '' (nothing open).
     * Call the returned check() after anything that might be an edit, as often as
     * you like. Unsaved work shows at once; "All changes saved" waits CLEAN_MS and
     * looks again, so typing over the saved words doesn't flicker. check(true)
     * doesn't wait: for just after a save or a load.
     */
    function track(btn, el, state) {
        var shown = null, timer = 0;
        if (btn && el && el.id) btn.setAttribute('aria-describedby', el.id);
        function paint() {
            clearTimeout(timer);
            timer = 0;
            var s = state();
            dirty(btn, s === 'new' || s === 'dirty');
            if (s === shown) return;
            shown = s;
            if (!el) return;
            var w = STATES[s];
            el.setAttribute('data-state', s);
            el.innerHTML = w ? '<i class="fas ' + w[0] + '" aria-hidden="true"></i><span class="imp-save-long">' + w[1] + '</span><span class="imp-save-short">' + w[2] + '</span>' : '';
        }
        return function check(now) {
            if (now === true || state() !== 'saved' || shown === 'saved') { paint(); return; }
            if (!timer) timer = setTimeout(paint, CLEAN_MS);
        };
    }

    function label(btn, text) {
        if (!btn) return;
        var st = btn._impSave;
        if (!st) {
            var span = btn.querySelector('span');
            if (span) span.textContent = text; else btn.textContent = text;
            return;
        }
        var tmp = root.document.createElement('div');
        tmp.innerHTML = st.html;
        var s = tmp.querySelector('span');
        if (s) s.textContent = text; else tmp.textContent = text;
        st.html = tmp.innerHTML;
    }

    var api = {
        DONE_MS: DONE_MS, HOLD_MS: HOLD_MS, CLEAN_MS: CLEAN_MS, savedWords: savedWords,
        dirty: dirty, watch: watch, track: track, saving: saving, done: done, copied: copied, label: label
    };
    root.ImpSave = api;
    if (typeof module === 'object' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : globalThis);
