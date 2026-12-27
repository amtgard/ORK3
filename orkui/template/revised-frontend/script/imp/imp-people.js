/*
 * ImpPeople: the "who is in this photo?" picker (upload, donate, photo edit,
 * library filter). Players become chips; only a player picked from the list
 * can be added, so every chip is an ORK account.
 *
 *   var w = ImpPeople.attach(inputEl, { scope: 'p34', max: int?, onChange: fn(list) });
 *   w.get()      -> [{Id, Name}]   in the order they were added
 *   w.ids()      -> [Id]
 *   w.set(list)  -> void           replace them (does not call onChange)
 *   w.destroy()  -> void
 *
 * Suggestions come from ImpAjax/playersuggest (personas only; the scope's own
 * players first), in the same dropdown and with the same keys as ImpTags:
 * Enter adds the marked first row, ArrowDown moves into the list, Backspace on
 * an empty input removes the last chip, Escape closes the list.
 * Needs ImpApi (imp-api.js) and revised.js.
 */
(function (root) {
    'use strict';

    var OPEN = 'kn-ac-open';
    var ITEM = '.kn-ac-item';
    var MIN = 2;
    var MAX_PER_PHOTO = 30;      // ImpPhotoPlayer::MAX_PER_PHOTO
    var seq = 0;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /** The two lists as one: a's people, then b's not already there, at most max (0 = any number). */
    function merge(a, b, max) {
        var out = [];
        (a || []).concat(b || []).forEach(function (p) {
            var id = +(p && p.Id);
            if (!(id > 0) || out.some(function (x) { return x.Id === id; }) || (max > 0 && out.length >= max)) return;
            out.push({ Id: id, Name: String(p.Name || 'Player ' + id) });
        });
        return out;
    }

    function attach(input, opts) {
        opts = opts || {};
        var max = opts.max > 0 ? +opts.max : 0;
        var people = [];
        var rows = [];
        var rowsFor = '';
        var timer = null;
        var latest = 0;

        var box = document.createElement('div');
        box.className = 'imp-tags imp-people';
        var chips = document.createElement('span');
        chips.className = 'imp-tags-chips';
        var live = document.createElement('span');
        live.className = 'rp-sr-only';
        live.setAttribute('aria-live', 'polite');
        input.parentNode.insertBefore(box, input);
        box.appendChild(chips);
        box.appendChild(input);
        box.appendChild(live);

        var results = document.createElement('div');
        results.className = 'kn-ac-results imp-ac';
        results.id = 'imp-people-' + (++seq) + '-list';
        results.setAttribute('role', 'listbox');
        results.setAttribute('aria-label', 'Players');
        document.body.appendChild(results);

        input.classList.add('imp-tags-input');
        [['autocomplete', 'off'], ['spellcheck', 'false'], ['enterkeyhint', 'enter'], ['role', 'combobox'],
            ['aria-autocomplete', 'list'], ['aria-controls', results.id], ['aria-expanded', 'false']].forEach(function (a) {
            input.setAttribute(a[0], a[1]);
        });
        if (typeof root.acKeyNav === 'function') root.acKeyNav(input, results, OPEN, ITEM);

        function draw() {
            chips.innerHTML = people.map(function (p, i) {
                return '<span class="imp-chip">' + esc(p.Name)
                    + '<button type="button" data-i="' + i + '" aria-label="Remove ' + esc(p.Name) + '">×</button></span>';
            }).join('');
        }
        function changed() {
            draw();
            if (typeof opts.onChange === 'function') opts.onChange(people.slice());
        }
        function isOpen() { return results.classList.contains(OPEN); }
        function place() { if (typeof root.tnPositionAcFixed === 'function') root.tnPositionAcFixed(box, results); }
        function close() {
            results.classList.remove(OPEN);
            input.setAttribute('aria-expanded', 'false');
        }
        function show(html) {
            results.innerHTML = html;
            if (!html || document.activeElement !== input) { close(); return; }
            results.classList.add(OPEN);
            input.setAttribute('aria-expanded', 'true');
            place();
        }
        function query() { return input.value.trim(); }

        function add(id) {
            var hit = rows.filter(function (r) { return +r.Id === +id; })[0];
            if (!hit) return;
            clearTimeout(timer);
            latest++;
            input.value = '';
            rows = [];
            rowsFor = '';
            input.focus();
            if (max && people.length >= max) {
                show('<div class="imp-ac-empty">A photo can have ' + max + ' people at most.</div>');
                live.textContent = 'Not added: a photo can have ' + max + ' people at most.';
                return;
            }
            close();
            people = merge(people, [hit], 0);
            live.textContent = 'Added ' + hit.Name + '.';
            changed();
        }
        function removeAt(i) {
            var gone = people.splice(i, 1)[0];
            if (!gone) return;
            live.textContent = 'Removed ' + gone.Name + '.';
            changed();
        }

        function render(q) {
            var free = rows.filter(function (r) { return !people.some(function (p) { return p.Id === +r.Id; }); });
            show(free.length ? free.map(function (r, i) {
                return '<div class="kn-ac-item' + (i ? '' : ' kn-ac-focused') + '" role="option" tabindex="-1"' + (i ? '' : ' aria-selected="true"')
                    + ' data-id="' + (+r.Id) + '"><span>' + esc(r.Name) + '</span><span class="imp-ac-uses">' + esc(r.Where) + '</span></div>';
            }).join('') : '<div class="imp-ac-empty">' + (rows.length ? 'Already added.'
                : 'No one to pick for “' + esc(q) + '”. Search by persona. Players can also turn tagging off.') + '</div>');
        }

        function fetchFor(q) {
            var mine = ++latest;
            return root.ImpApi.get('playersuggest', { q: q, scope: opts.scope || '' }).then(function (d) {
                if (mine !== latest) return;
                rows = d.players || [];
                rowsFor = q;
                render(q);
            }, function (e) {
                if (mine === latest) show('<div class="imp-ac-empty">' + esc(e.message) + '</div>');
            });
        }

        chips.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('button[data-i]') : null;
            if (!b || input.disabled) return;
            e.preventDefault();
            removeAt(+b.getAttribute('data-i'));
            input.focus();
        });
        box.addEventListener('mousedown', function (e) {
            if (e.target === box || e.target === chips) { e.preventDefault(); input.focus(); }
        });
        // Its own typing is not a change to the form until someone is picked.
        input.addEventListener('input', function (e) {
            e.stopPropagation();
            clearTimeout(timer);
            var q = query();
            latest++;
            if (q.length < MIN) { close(); return; }
            timer = setTimeout(function () { fetchFor(q); }, typeof root.AUTOCOMPLETE_DEBOUNCE_MS === 'number' ? root.AUTOCOMPLETE_DEBOUNCE_MS : 250);
        });
        input.addEventListener('keydown', function (e) {
            if (e.isComposing) return;
            if (e.key === 'Enter') {
                e.preventDefault();
                var q = query();
                if (q.length < MIN) return;
                var pick = function () {
                    var first = results.querySelector(ITEM);
                    if (first && rowsFor === query()) add(first.getAttribute('data-id'));
                };
                clearTimeout(timer);
                if (rowsFor === q && isOpen()) pick(); else fetchFor(q).then(pick);
            } else if (e.key === 'Backspace' && input.value === '' && people.length) {
                e.preventDefault();
                removeAt(people.length - 1);
            } else if (e.key === 'Escape') {
                input.setAttribute('aria-expanded', 'false');
            }
        });
        results.addEventListener('mousedown', function (e) { e.preventDefault(); });
        results.addEventListener('click', function (e) {
            var item = e.target.closest ? e.target.closest(ITEM) : null;
            if (item) add(item.getAttribute('data-id'));
        });
        results.addEventListener('focusin', function () {
            Array.prototype.forEach.call(results.querySelectorAll('.kn-ac-focused'), function (el) {
                el.classList.remove('kn-ac-focused');
                el.removeAttribute('aria-selected');
            });
        });

        function outside(t) { return !box.contains(t) && !results.contains(t); }
        function onDown(e) { if (isOpen() && outside(e.target)) close(); }
        function onLeave() { setTimeout(function () { if (outside(document.activeElement)) close(); }, 0); }
        function onMove() { if (isOpen()) place(); }
        document.addEventListener('mousedown', onDown);
        box.addEventListener('focusout', onLeave);
        results.addEventListener('focusout', onLeave);
        window.addEventListener('resize', onMove);
        window.addEventListener('scroll', onMove, true);

        return {
            get: function () { return people.slice(); },
            ids: function () { return people.map(function (p) { return p.Id; }); },
            set: function (list) { people = merge(list, [], max); draw(); },
            destroy: function () {
                clearTimeout(timer);
                latest++;
                document.removeEventListener('mousedown', onDown);
                window.removeEventListener('resize', onMove);
                window.removeEventListener('scroll', onMove, true);
                if (results.parentNode) results.parentNode.removeChild(results);
            }
        };
    }

    root.ImpPeople = { attach: attach, merge: merge, MAX_PER_PHOTO: MAX_PER_PHOTO };
    if (typeof module === 'object' && module.exports) module.exports = root.ImpPeople;
})(typeof window !== 'undefined' ? window : this);
