/*
 * ImpTags: the typeahead tag-chip input (upload, photo edit, library filter).
 *
 *   var t = ImpTags.attach(inputEl, { allowCreate: bool, max: int?, onChange: fn(list<string>) });
 *   t.get()      -> list<string>   current tags, normalized, in entry order
 *   t.set(list)  -> void           replace the tags (does not call onChange)
 *   t.destroy()  -> void           remove the dropdown from <body>
 *
 * The input is wrapped in a .imp-tags box that holds the chips:
 *   <span class="imp-chip">name<button aria-label="Remove name">×</button></span>
 * Suggestions come from ImpAjax/tagsuggest&q= (debounced by
 * AUTOCOMPLETE_DEBOUNCE_MS) in the shared .kn-ac-results dropdown, placed with
 * tnPositionAcFixed() and keyboard-driven by acKeyNav() (revised.js).
 *
 * Keys in the input:
 *   Enter / comma  adds the exact match, else creates the typed tag (allowCreate),
 *                  else (filter) adds the first suggestion. The input clears and
 *                  keeps focus.
 *   ArrowDown      moves into the list; Enter there adds the highlighted row.
 *   Backspace      on an empty input removes the last chip.
 *   Escape         closes the list.
 * max (optional; photo forms pass ImpTags.MAX_PER_PHOTO, the server's cap):
 * once that many tags are in, adding another is refused with a visible note
 * until one is removed.
 * Needs ImpCore (imp-core.js) and ImpApi (imp-api.js).
 */
(function (root) {
    'use strict';

    var OPEN = 'kn-ac-open';
    var ITEM = '.kn-ac-item';
    var seq = 0;
    var MAX_PER_PHOTO = 20;      // ImpTag::MAX_PER_PHOTO

    function esc(s) {
        if (typeof root.escHtml === 'function') return root.escHtml(s);
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function debounceMs() {
        return typeof root.AUTOCOMPLETE_DEBOUNCE_MS === 'number' ? root.AUTOCOMPLETE_DEBOUNCE_MS : 250;
    }

    function attach(inputEl, opts) {
        opts = opts || {};
        var allowCreate = !!opts.allowCreate;
        var onChange = typeof opts.onChange === 'function' ? opts.onChange : function () {};
        var max = opts.max > 0 ? +opts.max : 0;
        var norm = root.ImpCore.normalizeTag;
        var id = 'imp-tags-' + (++seq);

        var tags = [];
        var timer = null;
        var latest = 0;              // request counter: drop slower, older answers
        var shown = { q: null, rows: [] };   // what the list currently shows, by normalized query
        var quiet = false;           // true while add() hands focus back: no fresh list on that focus

        // ---- DOM ----
        var box = document.createElement('div');
        box.className = 'imp-tags';
        var chips = document.createElement('span');
        chips.className = 'imp-tags-chips';
        var live = document.createElement('span');
        live.className = 'rp-sr-only';
        live.setAttribute('aria-live', 'polite');
        inputEl.parentNode.insertBefore(box, inputEl);
        box.appendChild(chips);
        box.appendChild(inputEl);
        box.appendChild(live);
        var limitNote = null;
        if (max) {
            limitNote = document.createElement('p');
            limitNote.className = 'imp-hint imp-tags-limit';
            limitNote.id = id + '-limit';
            limitNote.hidden = true;
            limitNote.textContent = 'That’s the most a photo can have: ' + max + ' tags. Remove one to add another.';
            box.parentNode.insertBefore(limitNote, box.nextSibling);
        }
        function full() { return max > 0 && tags.length >= max; }
        /** Show the limit note while the box is full (or, with force, on a refused add). */
        function syncLimit(force) {
            if (!limitNote) return;
            var show = full() && (force || !limitNote.hidden);
            limitNote.hidden = !show;
            var ids = (inputEl.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (x) { return x && x !== limitNote.id; });
            if (show) ids.push(limitNote.id);
            if (ids.length) inputEl.setAttribute('aria-describedby', ids.join(' '));
            else inputEl.removeAttribute('aria-describedby');
        }

        var results = document.createElement('div');
        results.className = 'kn-ac-results imp-ac';
        results.id = id + '-list';
        results.setAttribute('role', 'listbox');
        results.setAttribute('aria-label', 'Tag suggestions');
        document.body.appendChild(results);

        inputEl.classList.add('imp-tags-input');
        inputEl.setAttribute('autocomplete', 'off');
        inputEl.setAttribute('autocapitalize', 'none');
        inputEl.setAttribute('spellcheck', 'false');
        inputEl.setAttribute('enterkeyhint', 'enter');
        inputEl.setAttribute('role', 'combobox');
        inputEl.setAttribute('aria-autocomplete', 'list');
        inputEl.setAttribute('aria-controls', results.id);
        inputEl.setAttribute('aria-expanded', 'false');

        if (typeof root.acKeyNav === 'function') {
            root.acKeyNav(inputEl, results, OPEN, ITEM);
        }

        // ---- chips ----
        function renderChips() {
            chips.innerHTML = tags.map(function (t, i) {
                return '<span class="imp-chip">' + esc(t)
                    + '<button type="button" data-i="' + i + '" aria-label="Remove ' + esc(t) + '">×</button></span>';
            }).join('');
        }

        function changed() {
            renderChips();
            syncLimit(false);
            onChange(tags.slice());
        }

        function add(name, keepFocus) {
            var n = norm(name);
            clearTimeout(timer);
            latest++;                // a suggestion still in flight is for the old text
            inputEl.value = '';
            close();
            if (!keepFocus) {
                quiet = true;
                inputEl.focus();
                quiet = false;
            }
            if (!n) return false;
            if (tags.indexOf(n) !== -1) {
                live.textContent = n + ' is already added.';
                return false;
            }
            if (full()) {
                syncLimit(true);
                live.textContent = 'Not added: a photo can have ' + max + ' tags at most.';
                return false;
            }
            tags.push(n);
            live.textContent = 'Added ' + n + '.';
            changed();
            return true;
        }

        function removeAt(i) {
            if (i < 0 || i >= tags.length) return;
            var gone = tags.splice(i, 1)[0];
            live.textContent = 'Removed ' + gone + '.';
            changed();
        }

        chips.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('button[data-i]') : null;
            if (!b) return;
            e.preventDefault();
            removeAt(parseInt(b.getAttribute('data-i'), 10));
            inputEl.focus();
        });

        // A click on the box's empty space focuses the input.
        box.addEventListener('mousedown', function (e) {
            if (e.target === box || e.target === chips) {
                e.preventDefault();
                inputEl.focus();
            }
        });

        // ---- dropdown ----
        function isOpen() { return results.classList.contains(OPEN); }

        function place() {
            if (typeof root.tnPositionAcFixed === 'function') root.tnPositionAcFixed(box, results);
        }

        function open() {
            results.classList.add(OPEN);
            inputEl.setAttribute('aria-expanded', 'true');
            place();
        }

        function close() {
            results.classList.remove(OPEN);
            inputEl.setAttribute('aria-expanded', 'false');
        }

        function render(q, rows) {
            shown = { q: q, rows: rows };
            var free = rows.filter(function (r) { return tags.indexOf(r.name) === -1; });
            var hasExact = free.some(function (r) { return r.name === q; });
            var html = free.map(function (r, i) {
                // Filter mode: mark the row Enter will pick (the exact match, else the first).
                var pick = !allowCreate && (hasExact ? r.name === q : i === 0);
                return '<div class="kn-ac-item' + (pick ? ' kn-ac-focused' : '') + '" role="option" tabindex="-1"'
                    + (pick ? ' aria-selected="true"' : '') + ' data-name="' + esc(r.name) + '">'
                    + '<span>' + esc(r.name) + '</span>'
                    + '<span class="imp-ac-uses">' + r.uses + (r.uses === 1 ? ' photo' : ' photos') + '</span></div>';
            }).join('');
            var exact = rows.some(function (r) { return r.name === q; });
            if (allowCreate && q && !exact && tags.indexOf(q) === -1) {
                html += '<div class="kn-ac-item imp-ac-create" role="option" tabindex="-1" data-name="' + esc(q) + '">'
                    + '<span><i class="fas fa-plus" aria-hidden="true"></i>Create “' + esc(q) + '”</span></div>';
            }
            if (!html && q && !allowCreate) {
                html = '<div class="imp-ac-empty">No tags match “' + esc(q) + '”.</div>';
            }
            if (full() && q) html = '<div class="imp-ac-empty">A photo can have ' + max + ' tags at most. Remove one to add another.</div>';
            results.innerHTML = html;
            if (html && document.activeElement === inputEl) open(); else close();
        }

        function fetchFor(q) {
            var mine = ++latest;
            return root.ImpApi.get('tagsuggest', { q: q, limit: 10 }).then(function (d) {
                if (mine !== latest) return null;
                var rows = (d.tags || []).map(function (t) { return { name: String(t.name), uses: +t.uses || 0 }; });
                render(q, rows);
                return rows;
            }, function (e) {
                if (mine !== latest) return null;
                results.innerHTML = '<div class="imp-ac-empty">' + esc(e.message) + '</div>';
                if (document.activeElement === inputEl) open();
                return null;
            });
        }

        function schedule() {
            clearTimeout(timer);
            var q = norm(inputEl.value);
            timer = setTimeout(function () { fetchFor(q); }, debounceMs());
        }

        /** Enter / comma in the input. */
        function commitTyped() {
            clearTimeout(timer);
            var q = norm(inputEl.value);
            if (!q) { inputEl.value = ''; return; }
            var rows = shown.q === q ? shown.rows : null;
            if (rows && rows.some(function (r) { return r.name === q; })) { add(q); return; }
            if (allowCreate) { add(q); return; }
            // Filter: only existing tags. Use what is showing, or ask now.
            var pick = function (list) {
                var free = (list || []).filter(function (r) { return tags.indexOf(r.name) === -1; });
                var hit = free.filter(function (r) { return r.name === q; })[0] || free[0];
                if (hit) add(hit.name);
            };
            if (rows) pick(rows); else fetchFor(q).then(pick);
        }

        /** A new tag still in the box when the person moves on is kept, not lost. */
        function commitLeft() {
            if (allowCreate && norm(inputEl.value)) add(inputEl.value, true);
        }

        inputEl.addEventListener('input', schedule);
        inputEl.addEventListener('focus', function () {
            if (!quiet && !isOpen()) fetchFor(norm(inputEl.value));
        });
        inputEl.addEventListener('keydown', function (e) {
            if (e.isComposing) return;
            if (e.key === 'Enter' || e.key === ',') {
                e.preventDefault();
                commitTyped();
            } else if (e.key === 'Backspace' && inputEl.value === '' && tags.length) {
                e.preventDefault();
                removeAt(tags.length - 1);
            } else if (e.key === 'Escape') {
                // acKeyNav closes the list; keep aria in step.
                inputEl.setAttribute('aria-expanded', 'false');
            } else if (e.key === 'ArrowDown' && !isOpen()) {
                e.preventDefault();
                fetchFor(norm(inputEl.value));
            }
        });

        results.addEventListener('mousedown', function (e) { e.preventDefault(); });
        results.addEventListener('click', function (e) {
            var item = e.target.closest ? e.target.closest(ITEM) : null;
            if (item) add(item.getAttribute('data-name'));
        });
        // Once arrow keys move focus into the list, focus is the only highlight.
        results.addEventListener('focusin', function () {
            Array.prototype.forEach.call(results.querySelectorAll('.kn-ac-focused'), function (el) {
                el.classList.remove('kn-ac-focused');
                el.removeAttribute('aria-selected');
            });
        });
        // Typing while a row is highlighted goes back to the input.
        results.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { inputEl.setAttribute('aria-expanded', 'false'); return; }
            if (e.key === 'Backspace' || (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey)) {
                inputEl.focus();
            }
        });

        function outside(target) { return !box.contains(target) && !results.contains(target); }
        function onDocDown(e) { if (isOpen() && outside(e.target)) close(); }
        document.addEventListener('mousedown', onDocDown);
        box.addEventListener('focusout', function () {
            setTimeout(function () {
                if (outside(document.activeElement)) { commitLeft(); close(); }
            }, 0);
        });
        results.addEventListener('focusout', function () {
            setTimeout(function () {
                if (outside(document.activeElement)) close();
            }, 0);
        });
        function reposition() { if (isOpen()) place(); }
        window.addEventListener('resize', reposition);
        window.addEventListener('scroll', reposition, true);

        return {
            get: function () { commitLeft(); return tags.slice(); },
            set: function (list) {
                tags = [];
                (list || []).forEach(function (t) {
                    var n = norm(t);
                    if (n && tags.indexOf(n) === -1) tags.push(n);
                });
                renderChips();
                if (limitNote) syncLimit(false);
            },
            destroy: function () {
                window.removeEventListener('resize', reposition);
                window.removeEventListener('scroll', reposition, true);
                document.removeEventListener('mousedown', onDocDown);
                clearTimeout(timer);
                latest++;
                if (results.parentNode) results.parentNode.removeChild(results);
                if (limitNote && limitNote.parentNode) limitNote.parentNode.removeChild(limitNote);
            }
        };
    }

    root.ImpTags = { attach: attach, MAX_PER_PHOTO: MAX_PER_PHOTO };
})(window);
