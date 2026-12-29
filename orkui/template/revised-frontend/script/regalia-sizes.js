/* ============================================================
   The player's own regalia page (Regalia_profile.tpl): the guide, the
   measurement editor, the drawing, the piece shelf, style, picked makers and
   print. regalia.js, loaded first, provides window.Regalia.

   One state (S), one editor (#rg-editor). place() moves the editor and the
   drawing: beside each other on the stage when the window is wide or the guide
   is running, inside the open list row on a phone.

   The server decides what every size unlocks: each reply carries all values
   and the readiness of every piece, and paint() shows them. A piece's sets are
   used here only to word a question or an alternative, never to call it ready.
   ============================================================ */
(function () {
    'use strict';

    var R = window.Regalia;
    var page = document.getElementById('rg-page');
    var dataEl = document.getElementById('rg-data');
    if (!R || !page || !dataEl) return;

    var D = JSON.parse(dataEl.textContent);
    var PID = page.getAttribute('data-player') || '0';
    var UIR = page.getAttribute('data-uir') || '';
    var KEYS = Object.keys(D.measures);
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var phone = window.matchMedia('(max-width: 699.98px)');
    var stillness = window.matchMedia('(prefers-reduced-motion: reduce)');

    var S = {
        unit: D.unit,
        silhouette: D.silhouette,
        values: D.values,
        readiness: D.readiness,
        next: D.next,
        stale: D.stale,
        drafts: {},             // key => text typed and not saved
        active: null,           // the measurement in the editor
        saving: null,           // the measurement being saved
        filter: null,           // {piece: key} or {stale: true, keys: [...]}
        guide: null             // {skipped: {key: true}} while the guide runs
    };

    function $(id) { return document.getElementById(id); }
    function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }
    function button(text, cls, onClick) {
        var b = el('button', 'rg-btn rg-btn-small ' + cls, text);
        b.type = 'button';
        b.addEventListener('click', onClick);
        return b;
    }
    function other(unit) { return unit === 'in' ? 'cm' : 'in'; }
    function given(key) { return Object.prototype.hasOwnProperty.call(S.values, key); }
    function hasSizes() { return KEYS.some(given); }
    function numberOf(key) { return KEYS.indexOf(key) + 1; }
    function rowOf(key) { return page.querySelector('.rg-item[data-measure="' + key + '"]'); }

    /** The one polite live region. Said again even when the words repeat. */
    var sayTimer = null;
    function announce(text) {
        var s = $('rg-status');
        s.textContent = '';
        clearTimeout(sayTimer);
        sayTimer = setTimeout(function () { s.textContent = text; }, 60);
    }

    function scrollTo(node) {
        node.scrollIntoView({ block: 'start', behavior: stillness.matches ? 'auto' : 'smooth' });
    }

    /* ---------- Lengths: only for the readback and the fraction buttons ---------- */
    /* Mirrors RegaliaLength (units of 0.00001 cm); the server reads what is saved. */

    var PER = { in: 254000, cm: 100000 };
    var GLYPHS = { '½': ' 1/2', '¼': ' 1/4', '¾': ' 3/4', '⅛': ' 1/8', '⅜': ' 3/8', '⅝': ' 5/8', '⅞': ' 7/8', '”': '"', '″': '"', '⁄': '/', '’': "'", '′': "'" };

    function parse(raw, unit) {
        var s = String(raw).trim().toLowerCase().replace(/[½¼¾⅛⅜⅝⅞”″⁄’′]/g, function (c) { return GLYPHS[c]; }).replace(/''/g, '"');
        var m = /^(\d)\s*(?:'|ft\.?|feet|foot)\s*(.*)$/.exec(s);
        if (m) {
            var rest = m[2].trim() === '' ? 0 : parse(m[2], 'in');
            return rest === null || rest >= 12 * PER.in ? null : (Number(m[1]) * 12 * PER.in + rest) || null;
        }
        m = /^(.*?)\s*("|in\.?|inch|inches|cm\.?)$/.exec(s);
        if (m) { s = m[1]; unit = m[2].charAt(0) === 'c' ? 'cm' : 'in'; }
        s = s.trim();
        var units = null;
        if ((m = /^(\d{1,3})(?:[.,](\d{1,3}))?$/.exec(s))) {
            units = Math.floor(Number(m[1] + ((m[2] || '') + '000').slice(0, 3)) * PER[unit] / 1000);
        } else if ((m = /^(?:(\d{1,3})(?:\s+|\s*-\s*))?(\d{1,2})\/(2|4|8|16)$/.exec(s)) && Number(m[2]) < Number(m[3])) {
            units = Number(m[1] || 0) * PER[unit] + Math.floor(Number(m[2]) * PER[unit] / Number(m[3]));
        }
        return units > 0 && units < 1000 * PER[unit] ? units : null;
    }

    function format(units, unit) {
        if (unit === 'in' && units % 15875 === 0) {
            var n = units / 15875;
            var whole = Math.floor(n / 16);
            var num = n % 16;
            var den = 16;
            while (num && num % 2 === 0) { num /= 2; den /= 2; }
            return ((whole || !num ? whole : '') + (num ? ' ' + num + '/' + den : '')).trim();
        }
        return String(Number((units / PER[unit]).toFixed(unit === 'in' ? 3 : 2)));
    }

    /** A saved length as text the server reads back to exactly the same length. */
    function exact(v) {
        var units = Math.round(Number(v.Cm) * PER.cm);
        var tries = [v.Value + ' ' + S.unit, v.Other + ' ' + other(S.unit), Number(v.Cm).toFixed(3) + ' cm'];
        return tries.filter(function (t) { return parse(t, S.unit) === units; })[0] || tries[0];
    }

    /* ---------- Words ---------- */

    function lower(s) { return s.charAt(0).toLowerCase() + s.slice(1); }
    function labelOf(key) { return lower(D.measures[key].label).replace(', over ', ' over '); }
    function shortOf(key) { return lower(D.measures[key].short); }
    function nameOf(piece) { return lower(D.pieces[piece].name); }
    function names(pieces) { return pieces.map(nameOf).join(', '); }
    function listed(words) {
        return words.length < 2 ? words.join('') : words.slice(0, -1).join(', ') + ' and ' + words[words.length - 1];
    }
    function upper(s) { return s.charAt(0).toUpperCase() + s.slice(1); }
    function withArticle(piece) {
        var n = nameOf(piece);
        return /s$/.test(n) ? n : (/^[aeiou]/.test(n) ? 'an ' : 'a ') + n;
    }
    function monthOf(date) { return MONTHS[Number(date.slice(5, 7)) - 1] + ' ' + date.slice(0, 4); }
    function stateText(r) {
        return r.State === 'ready' ? ', ready' : (r.State === 'fits_anyone' ? ': no sizes needed' : ': ' + r.Missing.length + ' more');
    }

    /** Pieces that need only S.next, common ones first. */
    function finishedByNext() {
        return Object.keys(S.readiness).filter(function (p) {
            var r = S.readiness[p];
            return r.State === 'missing' && r.Missing.length === 1 && r.Missing[0] === S.next;
        }).sort(function (a, b) { return Number(D.pieces[b].common) - Number(D.pieces[a].common); });
    }

    function nudgeText() {
        if (!S.next) return 'Every piece is covered.';
        var piece = finishedByNext()[0];
        return piece ? '1 more unlocks ' + withArticle(piece) + ': ' + labelOf(S.next) + '.' : 'Next: ' + labelOf(S.next) + '.';
    }

    function measuresOf(piece) {
        var p = D.pieces[piece];
        var all = p.nice.concat.apply(p.nice, p.sets);
        return KEYS.filter(function (k) { return all.indexOf(k) !== -1; });
    }

    /** Ready pieces that have no complete set left once key is gone. */
    function lostWithout(key) {
        return Object.keys(S.readiness).filter(function (p) {
            return S.readiness[p].State === 'ready' && !D.pieces[p].sets.some(function (set) {
                return set.every(function (k) { return k !== key && given(k); });
            });
        });
    }

    /* ---------- Saving ---------- */

    var queue = Promise.resolve();

    /** One write at a time, so replies arrive in order. fields may be a function, asked when its turn comes. */
    function send(route, fields) {
        var turn = queue.then(function () { return R.post(route, typeof fields === 'function' ? fields() : fields); });
        queue = turn.catch(function () { });
        return turn;
    }

    function saveFields(fields) {
        return send('save/' + encodeURIComponent(PID), fields).then(function (r) {
            if (r.status === 0) take(r);
            return r;
        });
    }

    /** Every value and readiness from a reply. */
    function take(r) {
        S.values = r.values;
        if (r.readiness) S.readiness = r.readiness;
        if (r.next !== undefined) S.next = r.next;
        paint();
    }

    function whyNot(r, kept) {
        if (r.session) return 'You are signed out. Sign in in another tab, then try again. ' + kept;
        return r.status === -1 ? 'Not saved. ' + kept : r.error;
    }

    /* ---------- Painting ---------- */

    function slot(name) { return page.querySelector('[data-slot="' + name + '"]'); }
    function put(node, holder) { if (holder && node.parentNode !== holder) holder.appendChild(node); }

    function paint() {
        KEYS.forEach(paintRow);
        var ready = 0;
        $all('.rg-chip', $('rg-ready')).forEach(function (chip) {
            var piece = chip.getAttribute('data-piece');
            var r = S.readiness[piece];
            if (r.State === 'ready') ready++;
            chip.setAttribute('data-state', r.State);
            chip.setAttribute('aria-pressed', String(!!S.filter && S.filter.piece === piece));
            chip.querySelector('.rg-chip-state').textContent = stateText(r);
        });
        $all('[data-ready-count]').forEach(function (n) { n.textContent = ready + ' ready'; });
        paintNudge();
        paintFilter();
        paintStyle();
        paintDrawing();
        $('rg-stale').hidden = !S.stale.length;
        $('rg-clear-all').hidden = !Object.keys(S.values).length;
    }

    function paintRow(key) {
        var row = rowOf(key);
        var v = S.values[key];
        var draft = S.drafts[key] !== undefined && key !== S.active;
        var value = row.querySelector('.rg-value');
        row.classList.toggle('is-given', !!v);
        row.classList.toggle('is-open', key === S.active);
        row.querySelector('.rg-row-btn').setAttribute('aria-expanded', String(key === S.active));
        value.textContent = '';
        if (v) {
            value.appendChild(el('strong', '', v.Value + ' ' + S.unit));
            value.appendChild(document.createTextNode(' '));
            value.appendChild(el('span', 'rg-other-unit', v.Other + ' ' + other(S.unit)));
        } else {
            value.appendChild(el('span', 'rg-empty', 'Add'));
        }
        var tags = [];
        if (draft) tags.push('Not saved');
        if (v && S.stale.indexOf(key) !== -1) tags.push('Last checked ' + monthOf(v.CheckedAt));
        if (S.filter && S.filter.piece) {
            var r = S.readiness[S.filter.piece];
            if (r.Missing.indexOf(key) !== -1) tags.push('Needed');
            else if (!v && r.Nice.indexOf(key) !== -1) tags.push('For a closer fit');
        }
        var tag = row.querySelector('.rg-row-tag');
        tag.textContent = tags.join('. ');
        tag.classList.toggle('is-draft', draft);
    }

    function paintNudge() {
        var show = hasSizes() && !S.guide && $('rg-finish').hidden;
        $('rg-nudge').hidden = !show;
        $('rg-nudge').querySelector('span').textContent = nudgeText();
        $('rg-nudge-add').hidden = !S.next;
    }

    /* ---------- The drawing ---------- */

    var VIEWS = { head_front: 'From the front.', body_front: 'From the front.', body_back: 'From behind.', arm_bent: 'Hand on your hip. Below: arm straight.', hand: 'Palm up.', leg: 'Your lower leg.' };
    var LIMBS = ['arm_bent', 'hand', 'leg'];

    function paintDrawing() {
        var key = S.active;
        var view = key ? D.measures[key].view : 'body_front';
        var small = phone.matches;
        var shown = null;
        $all('.rg-drawing-views .rg-fig').forEach(function (svg) {
            var on = svg.getAttribute('data-view') === view
                && (LIMBS.indexOf(view) !== -1 || svg.getAttribute('data-silhouette') === S.silhouette);
            svg.classList.toggle('is-shown', on);
            if (on) shown = svg;
            var side = S.values.sash_side ? S.values.sash_side.Value : 'left';
            var sash = svg.querySelector('[data-line="sash_loop"] .rg-paths');
            if (sash) {
                var flipped = sash.hasAttribute('transform');
                if (flipped !== (side === 'right')) {
                    var dot = svg.querySelector('[data-dot="sash_loop"]');
                    var at = /translate\(([\d.]+) ([\d.]+)\)/.exec(dot.getAttribute('transform'));
                    dot.setAttribute('transform', 'translate(' + (120 - Number(at[1])) + ' ' + at[2] + ')');
                    if (flipped) sash.removeAttribute('transform'); else sash.setAttribute('transform', 'matrix(-1 0 0 1 120 0)');
                }
            }
        });
        if (!shown) return;
        $all('[data-line], [data-dot]', shown).forEach(function (g) {
            var k = g.getAttribute('data-line') || g.getAttribute('data-dot');
            g.classList.toggle('is-active', k === key);
            g.classList.toggle('is-given', given(k));
        });
        var line = key ? shown.querySelector('[data-line="' + key + '"]') : null;
        var zoom = line && (small || key === 'neck');
        var box = zoom ? line.getAttribute('data-crop') : shown.getAttribute('data-full');
        shown.setAttribute('viewBox', box);
        shown.classList.toggle('is-closeup', !!zoom);
        var size = box.split(' ').map(Number);
        var w = shown.clientWidth || shown.getBoundingClientRect().width;
        var h = shown.clientHeight || shown.getBoundingClientRect().height;
        if (w && h) shown.style.setProperty('--rg-k', String(Math.max(size[2] / w, size[3] / h)));
        $('rg-drawing-view').textContent = VIEWS[view];
        page.querySelector('.rg-drawing-key').hidden = !(line && line.querySelector('.rg-behind'));
        $('rg-shape').hidden = LIMBS.indexOf(view) !== -1;
    }

    $('rg-drawing').addEventListener('click', function (e) {
        var dot = e.target.closest('[data-dot]');
        if (dot && !phone.matches) open(dot.getAttribute('data-dot'), true);
    });

    /* ---------- The editor ---------- */

    var form = $('rg-editor');
    var input = $('rg-ed-input');     // whole inches, or the whole size
    var frac = $('rg-ed-frac');       // the fraction of an inch, beside it
    var msg = $('rg-ed-msg');
    var tidyTimer = null;

    /** The size in the two boxes, as one piece of text. */
    function read() {
        var whole = input.value.trim();
        var part = frac.value.trim();
        return part && whole ? whole + ' ' + part : whole || part;
    }

    /** [whole, fraction] for inches ("20.5" and "20 1/2" both give ["20", "1/2"]). */
    function split(text) {
        if (S.unit !== 'in') return [text, ''];
        var m = /^(?:(\d{1,3})(?:\s+|\s*-\s*))?(\d{1,2}\/(?:2|4|8|16))$/.exec(text);
        if (m) return [m[1] || '', m[2]];
        m = /^(\d{0,3})[.,](\d{1,4})$/.exec(text);
        var parts = m ? Number('0.' + m[2]) * 16 : 0;
        // Only what a tape can show exactly; anything else stays as typed.
        if (!m || parts % 1 !== 0 || parts === 0) return [text, ''];
        var over = 16;
        while (parts % 2 === 0) { parts /= 2; over /= 2; }
        return [m[1] === '0' ? '' : m[1], parts + '/' + over];
    }

    function write(text) {
        clearTimeout(tidyTimer);
        var s = split(String(text).trim());
        input.value = s[0];
        frac.value = s[1];
    }

    /** Moves a typed fraction or decimal into its own box. */
    function tidy() {
        var s = split(read());
        if (s[0] === input.value.trim() && s[1] === frac.value.trim()) return;
        write(read());
        paintTyped();
    }

    /** Puts the editor and the drawing where this width and mode want them. */
    function place() {
        var inRow = phone.matches && !S.guide;
        page.classList.toggle('is-phone', phone.matches);
        put(form, inRow && S.active ? rowOf(S.active).querySelector('[data-slot="editor-row"]') : slot('editor-stage'));
        put($('rg-drawing'), slot(phone.matches ? 'figure-row' : 'figure-stage'));
        put($('rg-shape'), slot(phone.matches ? 'shape-row' : 'shape-stage'));
        put($('rg-units'), slot(introOpen() ? 'units-start' : 'units-page'));
        form.hidden = !S.active;
        $('rg-stage-empty').hidden = !!S.active;
    }

    /** Opens the editor on key; null closes it. focus: put the cursor in the box. */
    function open(key, focus, quiet) {
        S.active = key;
        if (!quiet) hideResult();
        place();
        if (key) paintEditor();
        KEYS.forEach(paintRow);
        paintDrawing();
        if (!key || !focus) return;
        if (phone.matches || S.guide) scrollTo(S.guide ? $('rg-measure') : rowOf(key));
        else if (!isInView(form)) scrollTo($('rg-measure'));
        input.focus({ preventScroll: true });
        input.select();
    }

    function isInView(node) {
        var r = node.getBoundingClientRect();
        return r.top >= 0 && r.bottom <= window.innerHeight;
    }

    function paintEditor() {
        var key = S.active;
        var m = D.measures[key];
        var v = S.values[key];
        $('rg-ed-num').textContent = String(numberOf(key));
        $('rg-ed-label').textContent = m.label;
        $('rg-ed-how').textContent = m.how;
        $('rg-ed-helper').textContent = m.helper;
        $('rg-ed-state').textContent = v ? v.Value + ' ' + S.unit : 'Not given';
        write(S.drafts[key] !== undefined ? S.drafts[key] : (v ? v.Value : ''));
        clearMsg();
        if (S.guide) {
            var step = D.starter.indexOf(key) + 1;
            $('rg-guide-step').textContent = 'Starter sizes: ' + step + ' of ' + D.starter.length;
        }
        paintTyped();
    }

    /** Everything that follows from what is in the box. */
    function paintTyped() {
        var key = S.active;
        var v = S.values[key];
        var text = read();
        var units = parse(text, S.unit);
        var changed = v ? text !== v.Value : text !== '';
        var busy = S.saving === key;
        $('rg-ed-unit').textContent = S.unit;
        $('rg-ed-frac-row').hidden = S.unit !== 'in';
        frac.hidden = S.unit !== 'in' || (frac.value === '' && document.activeElement !== frac);
        $all('button', $('rg-ed-fracs')).forEach(function (b) {
            b.setAttribute('aria-pressed', String(units !== null && (units % PER.in) === Number(b.getAttribute('data-eighths')) * PER.in / 8));
        });
        $('rg-ed-read').textContent = units === null ? '' : format(units, 'in') + ' in = ' + format(units, 'cm') + ' cm';
        $('rg-ed-same').hidden = !v || changed;
        $('rg-ed-remove').hidden = !v || changed;
        $('rg-ed-skip').hidden = !S.guide || text !== '';
        $('rg-ed-clear').hidden = !changed || (text === '' && !v);
        $('rg-ed-clear').textContent = v ? 'Put back ' + v.Value : 'Clear';
        $('rg-ed-save').disabled = busy;
        input.readOnly = busy;
        frac.readOnly = busy;
        $('rg-ed-save').textContent = busy ? 'Saving' : (S.guide ? 'Save and next' : 'Save');
    }

    function clearMsg() {
        msg.textContent = '';
        msg.classList.remove('is-error');
        input.removeAttribute('aria-invalid');
    }

    /** A sentence in the card, with its answers. */
    function ask(text, buttons, isError) {
        clearMsg();
        msg.classList.toggle('is-error', !!isError);
        msg.appendChild(el('p', '', text));
        if (buttons.length) {
            var row = el('div', 'rg-ed-answers');
            buttons.forEach(function (b) { row.appendChild(b); });
            msg.appendChild(row);
        }
        announce(text);
    }

    function complain(text) {
        ask(text, [], true);
        input.setAttribute('aria-invalid', 'true');
        input.focus();
    }

    function onType() {
        var v = S.values[S.active];
        var text = read();
        if (text === (v ? v.Value : '')) delete S.drafts[S.active];
        else S.drafts[S.active] = text;
        clearMsg();
        paintTyped();
        // Wait for a pause, so "20.1" is not moved while "20.125" is being typed.
        clearTimeout(tidyTimer);
        tidyTimer = setTimeout(tidy, 1000);
    }

    function onKey(e) {
        if (e.key !== 'Escape' || S.guide) return;
        e.preventDefault();
        var key = S.active;
        if (phone.matches) open(null);
        rowOf(key).querySelector('.rg-row-btn').focus();
    }

    // A decimal or fraction typed here replaces whatever fraction was beside it.
    input.addEventListener('input', function () {
        if (/[.,\/]/.test(input.value)) frac.value = '';
    });

    [input, frac].forEach(function (box) {
        box.addEventListener('input', onType);
        box.addEventListener('keydown', onKey);
        box.addEventListener('change', tidy);
    });
    frac.addEventListener('blur', function () { paintTyped(); });

    function typed(text) {
        write(text);
        onType();
    }

    $all('button', $('rg-ed-fracs')).forEach(function (b) {
        // Keeps the cursor in the box, so a phone's keyboard stays open.
        b.addEventListener('pointerdown', function (e) { e.preventDefault(); });
        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
        b.addEventListener('click', function () {
            var m = /^\s*(\d{1,3})?(?:[.,]\d*)?(?:[\s-]*\d{1,2}\/\d{0,2})?\s*(?:"|in\.?|inch|inches)?\s*$/i.exec(read());
            if (!m) { complain('Type the whole inches first, then tap a fraction.'); return; }
            var whole = m[1] || '';
            var off = b.getAttribute('aria-pressed') === 'true';
            typed((whole + (off ? '' : ' ' + b.textContent)).trim());
        });
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        tidy();
        saveSize(read());
    });

    function saveSize(text, confirmed) {
        var key = S.active;
        var v = S.values[key];
        if (!key || S.saving) return;
        if (text === '') {
            if (v) askRemove(); else complain('Type the number from your tape first, like 22 1/2.');
            return;
        }
        // The shown number may be rounded; "still right" must not change it.
        writeSize(key, v && text === v.Value ? exact(v) : text, confirmed);
    }

    function writeSize(key, text, confirmed) {
        var fields = {};
        fields['Fields[' + key + ']'] = text;
        if (confirmed) fields['Confirm[0]'] = key;
        // Typed in this unit, whatever is saved: chosen in the introduction, or changed in another tab.
        fields.Unit = S.unit;
        S.saving = key;
        clearMsg();
        paintTyped();
        saveFields(fields).then(function (r) {
            S.saving = null;
            if (r.status === 0) {
                delete S.drafts[key];
                S.stale = S.stale.filter(function (k) { return k !== key; });
                saved(key, r, text === '');
                return;
            }
            if (S.active !== key) {
                // They moved on: the row says "Not saved" and keeps the number.
                if (text !== '') S.drafts[key] = text;
                paintRow(key);
                if (S.active) paintTyped();
                announce('Not saved: ' + D.measures[key].label + '. Your number is still here.');
                return;
            }
            paintTyped();
            if (r.status === 2) { secondLook(r); return; }
            if (r.status === 1) { complain(r.error); return; }
            ask(whyNot(r, 'Your number is still here.'), [button('Try again', 'rg-btn-primary', function () { writeSize(key, text, confirmed); })], true);
        });
    }

    function secondLook(r) {
        var keep = 'Keep ' + r.typed;
        var fix;
        if (r.question === 'unit') {
            fix = button('Use ' + r.suggest, 'rg-btn-primary', function () { typed(r.suggest); saveSize(r.suggest); });
            ask('Did you mean ' + r.suggest + '?', [fix, button(keep, 'rg-btn-ghost', function () { saveSize(read(), true); })]);
        } else {
            fix = button('Change it', 'rg-btn-ghost', function () { clearMsg(); input.focus(); input.select(); });
            ask(r.typed + ' is unusual for this measurement. Check the tape, or keep it if it is right.', [fix, button(keep, 'rg-btn-primary', function () { saveSize(read(), true); })]);
        }
        fix.focus();
    }

    function askRemove() {
        var key = S.active;
        var lost = lostWithout(key);
        var no = button('Keep', 'rg-btn-ghost', function () {
            delete S.drafts[key];
            paintEditor();
            input.focus();
        });
        ask('Remove this size?' + (lost.length ? ' ' + upper(listed(lost.map(nameOf))) + ' will no longer be ready.' : ''),
            [button('Remove', 'rg-btn-danger', function () { writeSize(key, ''); }), no]);
        no.focus();
    }

    /** After a size is stored or removed. */
    function saved(key, r, removed) {
        var unlocked = r.unlocked.length ? 'Unlocked: ' + names(r.unlocked) + '.' : '';
        var lost = r.lost.length ? 'No longer ready: ' + names(r.lost) + '.' : '';
        var text = removed ? ('Removed. ' + lost).trim() : (unlocked || lost || 'Saved.');
        announce(text);
        paint();
        if (S.active !== key) { if (S.active) paintTyped(); return; }
        if (S.guide) { advance(text); return; }
        if (S.filter && S.filter.stale) {
            var again = S.filter.keys.filter(function (k) { return S.stale.indexOf(k) !== -1; })[0];
            if (again) { open(again, true); return; }
            setFilter(null);
            text = 'All your sizes are checked.';
        }
        if (phone.matches) open(null, false, true); else paintEditor();
        KEYS.forEach(paintRow);
        showResult(text, key);
        rowOf(key).querySelector('.rg-row-btn').focus({ preventScroll: !phone.matches });
    }

    /** What a save did and the one nudge: under the row on a phone, in the card otherwise. */
    function showResult(text, key) {
        var box = $('rg-result');
        $('rg-result-text').textContent = text;
        put(box, phone.matches && !S.guide ? rowOf(key) : slot('editor-stage'));
        put($('rg-nudge'), slot(S.guide ? 'nudge-shelf' : 'nudge-result'));
        box.hidden = false;
    }
    function hideResult() {
        $('rg-result').hidden = true;
        put($('rg-nudge'), slot('nudge-shelf'));
    }

    $('rg-ed-same').addEventListener('click', function () { saveSize(read()); });
    $('rg-ed-remove').addEventListener('click', askRemove);
    $('rg-ed-clear').addEventListener('click', function () {
        delete S.drafts[S.active];
        paintEditor();
        input.focus();
    });
    $('rg-ed-skip').addEventListener('click', function () {
        S.guide.skipped[S.active] = true;
        advance('');
    });

    $('rg-index').addEventListener('click', function (e) {
        var btn = e.target.closest('.rg-row-btn');
        if (!btn) return;
        var key = btn.closest('.rg-item').getAttribute('data-measure');
        if (phone.matches && S.active === key) { open(null); btn.focus(); return; }
        open(key, true);
    });

    $('rg-nudge-add').addEventListener('click', function () {
        if (!S.next) return;
        if (S.filter && measuresOfFilter().indexOf(S.next) === -1) setFilter(null);
        open(S.next, true);
    });

    /* ---------- Start, guide, finish ---------- */

    function setMode(mode) {
        page.setAttribute('data-mode', mode);
        if (mode !== 'guide') S.guide = null;
    }

    function startGuide() {
        S.guide = { skipped: {} };
        setMode('guide');
        paintNudge();
        advance('');
    }

    /** The next starter size not given and not skipped, or the finish panel. */
    function advance(text) {
        var next = D.starter.filter(function (k) { return !given(k) && !S.guide.skipped[k]; })[0];
        if (!next) { finish(); return; }
        open(next, true);
        if (text) showResult(text, next);
    }

    function leaveGuide() {
        setMode('page');
        hideResult();
        paintNudge();
        open(phone.matches ? null : (S.active || S.next));
    }

    function finish() {
        leaveGuide();
        var ready = Object.keys(S.readiness).filter(function (p) { return S.readiness[p].State === 'ready'; });
        $('rg-finish-h').textContent = D.starter.every(given) ? 'That is the starter set.'
            : (hasSizes() ? 'Saved. Come back any time.' : 'Come back any time.');
        $('rg-finish-ready').textContent = ready.length ? 'Ready: ' + names(ready) + '.' : 'Nothing is saved yet.';
        $('rg-finish-next').textContent = nudgeText();
        $('rg-finish-add').hidden = !S.next;
        $('rg-finish').hidden = false;
        paintNudge();
        scrollTo($('rg-finish'));
        $('rg-finish-h').focus({ preventScroll: true });
    }

    function closeFinish() { $('rg-finish').hidden = true; paintNudge(); }

    /* The introduction: an in-page dialog for an owner with no sizes. Closing it saves nothing. */

    var intro = $('rg-intro');

    function introOpen() { return !!intro && !intro.hidden; }

    function openIntro() {
        intro.hidden = false;
        document.body.style.overflow = 'hidden';
        place();
        intro.querySelector('.rg-intro').focus({ preventScroll: true });
    }

    function closeIntro() {
        if (!introOpen()) return;
        intro.hidden = true;
        document.body.style.overflow = '';
        place();
    }

    function dismissIntro() {
        closeIntro();
        page.querySelector('.rg-back').focus({ preventScroll: true });
    }

    if (intro) {
        $('rg-start').addEventListener('click', function () { closeIntro(); startGuide(); });
        $('rg-show-list').addEventListener('click', function () {
            closeIntro();
            leaveGuide();
            scrollTo($('rg-measure'));
            $('rg-units').querySelector('input:checked').focus({ preventScroll: true });
        });
        $('rg-intro-later').addEventListener('click', dismissIntro);
        $('rg-intro-close').addEventListener('click', dismissIntro);
        document.addEventListener('keydown', function (e) {
            if (!introOpen()) return;
            if (e.key === 'Escape') { dismissIntro(); return; }
            if (e.key !== 'Tab') return;
            // Tab stays inside the open dialog.
            var stops = $all('button, input, a[href]', intro).filter(function (n) { return n.getClientRects().length > 0; });
            var first = stops[0];
            var last = stops[stops.length - 1];
            var inside = stops.indexOf(document.activeElement) !== -1;
            if (e.shiftKey && (!inside || document.activeElement === first)) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && (!inside || document.activeElement === last)) {
                e.preventDefault();
                first.focus();
            }
        });
    }
    $('rg-guide-leave').addEventListener('click', function () { leaveGuide(); scrollTo($('rg-measure')); });
    $('rg-finish-add').addEventListener('click', function () { closeFinish(); open(S.next, true); });
    $('rg-finish-colors').addEventListener('click', function () {
        closeFinish();
        scrollTo($('rg-style'));
        $('rg-style-h').focus({ preventScroll: true });
    });
    $('rg-finish-done').addEventListener('click', function () {
        closeFinish();
        scrollTo(page);
        page.querySelector('.rg-back').focus({ preventScroll: true });
    });

    /* ---------- Pieces ---------- */

    function measuresOfFilter() { return S.filter ? (S.filter.piece ? measuresOf(S.filter.piece) : S.filter.keys) : KEYS; }

    function setFilter(filter) {
        S.filter = filter;
        paint();
    }

    function paintFilter() {
        var keys = measuresOfFilter();
        KEYS.forEach(function (k) { rowOf(k).classList.toggle('is-out', keys.indexOf(k) === -1); });
        $all('.rg-group').forEach(function (g) { g.classList.toggle('is-out', !g.querySelector('.rg-item:not(.is-out)')); });
        $('rg-layout').classList.toggle('is-out', !keys.length);
        $('rg-filter').hidden = !S.filter;
        paintChoices();
        if (!S.filter) return;
        if (S.filter.stale) {
            $('rg-filter-name').textContent = 'Sizes to check';
            $('rg-filter-text').textContent = '';
            return;
        }
        var piece = S.filter.piece;
        var r = S.readiness[piece];
        var text;
        if (r.State === 'fits_anyone') {
            text = 'No sizes needed. Your colors and materials help.';
            if (r.Nice.length) text += closerFit(r.Nice);
        } else if (r.State === 'ready') {
            text = 'Ready.' + closerFit(r.Nice);
        } else {
            text = r.Missing.length + ' more: ' + r.Missing.map(shortOf).join(', ') + '.';
            D.pieces[piece].sets.forEach(function (set) {
                var lacks = set.filter(function (k) { return !given(k); });
                if (lacks.join() !== r.Missing.join()) text += ' Or: ' + lacks.map(shortOf).join(', ') + '.';
            });
        }
        $('rg-filter-name').textContent = D.pieces[piece].name + '.';
        $('rg-filter-text').textContent = text;
    }

    function closerFit(keys) {
        return keys.length ? ' ' + upper(listed(keys.map(shortOf))) + (keys.length > 1 ? ' give' : ' gives') + ' a closer fit.' : '';
    }

    function choosePiece(piece) {
        if (S.guide) leaveGuide();
        closeFinish();
        setFilter({ piece: piece });
        var r = S.readiness[piece];
        var first = r.Missing[0] || (phone.matches ? null : measuresOf(piece)[0]) || null;
        open(first, !!r.Missing[0]);
        if (!r.Missing[0]) scrollTo($('rg-measure'));
        announce($('rg-filter-name').textContent + ' ' + $('rg-filter-text').textContent);
    }

    $('rg-ready').addEventListener('click', function (e) {
        var chip = e.target.closest('.rg-chip');
        if (!chip) return;
        var piece = chip.getAttribute('data-piece');
        if (S.filter && S.filter.piece === piece) setFilter(null); else choosePiece(piece);
    });
    $('rg-filter-clear').addEventListener('click', function () {
        setFilter(null);
        if (!S.active && !phone.matches) open(S.next || KEYS[0]);
        $('rg-sizes-h').setAttribute('tabindex', '-1');
        $('rg-sizes-h').focus({ preventScroll: true });
    });

    function toggle(btn, holder, cls) {
        btn.addEventListener('click', function () {
            var on = holder.classList.toggle(cls);
            btn.setAttribute('aria-expanded', String(on));
        });
    }
    toggle($('rg-shelf-toggle'), $('rg-shelf'), 'is-open');
    toggle($('rg-shelf-all'), $('rg-shelf'), 'is-all');
    var allText = $('rg-shelf-all').textContent;
    $('rg-shelf-all').addEventListener('click', function () {
        this.textContent = $('rg-shelf').classList.contains('is-all') ? 'Show common pieces' : allText;
    });

    /** The chosen piece's own preferences. Built once for each piece, then only re-marked. */
    var choicesFor = '';
    function paintChoices() {
        var box = $('rg-piece-choices');
        var piece = S.filter && S.filter.piece;
        var keys = piece ? D.pieces[piece].choices : [];
        box.hidden = !keys.length;
        if (choicesFor !== piece) {
            choicesFor = piece;
            box.textContent = '';
            keys.forEach(function (key) {
                var set = el('fieldset');
                set.appendChild(el('legend', '', D.choices[key].label));
                var seg = el('div', 'rg-seg');
                [['', 'No preference']].concat(Object.keys(D.choices[key].options).map(function (o) { return [o, D.choices[key].options[o]]; })).forEach(function (o) {
                    var radio = el('input');
                    radio.type = 'radio';
                    radio.name = 'rg-c-' + key;
                    radio.id = 'rg-c-' + key + '-' + o[0];
                    radio.value = o[0];
                    radio.addEventListener('change', function () { saveChoice(key, o[0], note); });
                    var label = el('label', '', o[1]);
                    label.htmlFor = radio.id;
                    seg.appendChild(radio);
                    seg.appendChild(label);
                });
                var note = el('div', 'rg-inline-msg');
                set.appendChild(seg);
                set.appendChild(note);
                box.appendChild(set);
            });
        }
        keys.forEach(function (key) {
            var radio = $('rg-c-' + key + '-' + (given(key) ? S.values[key].Value : ''));
            if (radio) radio.checked = true;
        });
    }

    function saveChoice(key, value, note) {
        var fields = {};
        fields['Fields[' + key + ']'] = value;
        saveFields(fields).then(function (r) {
            note.classList.toggle('is-error', r.status !== 0);
            note.textContent = r.status === 0 ? 'Saved' : whyNot(r, 'Please choose again.');
            announce(note.textContent);
            if (r.status !== 0) paintChoices();
        });
    }

    /* ---------- Units and the drawing's shape ---------- */

    $all('input[name="rg-unit"]').forEach(function (radio) {
        radio.addEventListener('change', function () { setUnit(radio.value); });
    });

    /** Drafts and the box follow the unit; a saved size never changes. */
    function convertDrafts(from, to) {
        Object.keys(S.drafts).forEach(function (k) {
            var units = parse(S.drafts[k], from);
            if (units !== null) S.drafts[k] = format(units, to);
        });
    }

    function useUnit(unit) {
        convertDrafts(S.unit, unit);
        S.unit = unit;
        $('rg-unit-' + unit).checked = true;
    }

    function setUnit(unit) {
        var was = S.unit;
        if (unit === was) return;
        if (!hasSizes()) {
            // Nothing to convert: it is saved with the first measurement.
            useUnit(unit);
            if (S.active) paintEditor();
            return;
        }
        send('save/' + encodeURIComponent(PID), { Unit: unit }).then(function (r) {
            if (r.status !== 0) {
                $('rg-unit-' + was).checked = true;
                R.toast(whyNot(r, 'Units are as they were.'), true);
                return;
            }
            useUnit(unit);
            take(r);
            if (S.active) paintEditor();
        });
    }

    $all('input[name="rg-shape"]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            var was = S.silhouette;
            S.silhouette = radio.value;
            paintDrawing();
            send('save/' + encodeURIComponent(PID), { Silhouette: radio.value }).then(function (r) {
                if (r.status === 0) return;
                S.silhouette = was;
                $('rg-shape-' + was).checked = true;
                paintDrawing();
                R.toast(whyNot(r, 'The drawing is as it was.'), true);
            });
        });
    });

    /* ---------- Old sizes ---------- */

    $('rg-stale-yes').addEventListener('click', function () {
        var btn = this;
        btn.disabled = true;
        send('recheck/' + encodeURIComponent(PID), {}).then(function (r) {
            btn.disabled = false;
            if (r.status !== 0) { R.toast(whyNot(r, 'Please try again.'), true); return; }
            S.stale = [];
            if (S.filter && S.filter.stale) S.filter = null;
            take(r);
            R.toast('Marked as checked today.');
        });
    });
    $('rg-stale-check').addEventListener('click', function () {
        setFilter({ stale: true, keys: S.stale.slice() });
        open(S.stale[0], true);
    });

    /* ---------- Style: chips save when tapped, notes when left ---------- */

    var picking = {};   // field => the options chosen here, until the server answers
    var tapsWaiting = 0;

    function chosen(field) {
        if (picking[field]) return picking[field];
        return given(field) ? S.values[field].Value.split(',') : [];
    }

    function paintStyle() {
        $all('.rg-pick[data-field]').forEach(function (group) {
            var on = chosen(group.getAttribute('data-field'));
            $all('.rg-opt', group).forEach(function (b) {
                b.setAttribute('aria-pressed', String(on.indexOf(b.getAttribute('data-option')) !== -1));
            });
        });
    }

    function styleSaid(text, isError) {
        $('rg-style-saved').textContent = isError ? '' : 'Saved';
        $('rg-style-msg').textContent = text === 'Saved' ? '' : text;
        $('rg-style-msg').classList.toggle('is-error', !!isError);
        announce(text);
    }

    $all('.rg-pick[data-field]').forEach(function (group) {
        var field = group.getAttribute('data-field');
        group.addEventListener('click', function (e) {
            var opt = e.target.closest('.rg-opt');
            if (!opt) return;
            var value = opt.getAttribute('data-option');
            var on = chosen(field).slice();
            var at = on.indexOf(value);
            var color = field !== 'avoid_materials';
            if (at !== -1) on.splice(at, 1);
            else if (color && on.length >= D.maxColors) { styleSaid('Up to ' + D.maxColors + ' colors. Tap one to take it off first.', true); return; }
            else on.push(value);
            picking[field] = on;
            var text = 'Saved';
            var rival = field === 'fav_colors' ? 'avoid_colors' : 'fav_colors';
            if (color && at === -1 && chosen(rival).indexOf(value) !== -1) {
                picking[rival] = chosen(rival).filter(function (v) { return v !== value; });
                text = opt.textContent.trim() + (rival === 'fav_colors' ? ' moved out of the colors you like.' : ' moved out of the colors to avoid.');
            }
            paintStyle();
            var fields = {};
            fields['Fields[' + field + ']'] = on.join(',');
            tapsWaiting++;
            saveFields(fields).then(function (r) {
                if (--tapsWaiting === 0 || r.status !== 0) picking = {};
                paintStyle();
                if (r.status === 0) styleSaid(text); else styleSaid(whyNot(r, 'Your last choice was taken back.'), true);
            });
        });
    });

    var notes = $('rg-s-general_notes');
    function notesSaved() { return given('general_notes') ? S.values.general_notes.Value : ''; }
    function notesChanged() { return notes.value.trim() !== notesSaved().trim(); }
    function saveNotes() {
        if (!notesChanged()) return;
        saveFields(function () { return { 'Fields[general_notes]': notes.value }; }).then(function (r) {
            var box = $('rg-notes-msg');
            box.textContent = r.status === 0 ? 'Saved' : whyNot(r, 'Your note is still here.') + ' ';
            box.classList.toggle('is-error', r.status !== 0);
            announce(box.textContent);
            if (r.status !== 0) box.appendChild(button('Try again', 'rg-btn-ghost', saveNotes));
        });
    }
    notes.addEventListener('change', saveNotes);
    notes.addEventListener('input', function () { $('rg-notes-msg').textContent = ''; });
    $('rg-ed-notes').addEventListener('click', function (e) {
        e.preventDefault();
        if (S.guide) leaveGuide();
        scrollTo(notes.closest('.rg-pick'));
        notes.focus({ preventScroll: true });
    });

    R.guard(function () { return Object.keys(S.drafts).length > 0 || notesChanged(); });

    /* ---------- Picked makers ---------- */

    var makerId = $('rg-maker-id');
    var makerAdd = $('rg-maker-add');
    var makerSearch = $('rg-maker-search');
    var makerMsg = $('rg-maker-msg');
    var makerHolder = makerAdd.parentNode;
    var picked = '';

    R.playerSearch(makerSearch, makerId, $('rg-maker-results'), function (id) {
        // A new search takes back an unanswered question about the last one.
        var no = makerHolder.querySelector('.rg-confirm-no');
        if (no) { no.click(); makerSearch.focus(); }
        makerAdd.disabled = !id;
        picked = id ? makerSearch.value : '';
        R.say(makerMsg, '', false);
    });

    makerAdd.addEventListener('click', function () {
        var id = makerId.value;
        var name = picked;
        if (!id) return;
        if (page.querySelector('.rg-maker[data-maker-id="' + id + '"]')) { R.say(makerMsg, name + ' is already on your list.', false); return; }
        R.confirmInRow(makerHolder, 'Let ' + name + ' see all your sizes and style?', 'Let ' + name + ' see them', function (restore) {
            send('addmaker/' + encodeURIComponent(PID), { MakerId: id }).then(function (r) {
                restore();
                if (r.status !== 0) { R.say(makerMsg, whyNot(r, 'Please try again.'), true); return; }
                $('rg-makers').appendChild(makerRow(id, name));
                makerSearch.value = '';
                makerId.value = '';
                makerAdd.disabled = true;
                makerSearch.focus();
                R.say(makerMsg, 'Added to your list.', false);
            });
        }, null, true);
    });

    function makerRow(id, name) {
        var li = el('li', 'rg-maker');
        li.setAttribute('data-maker-id', id);
        var a = el('a', '', name);
        a.href = UIR + 'Player/profile/' + encodeURIComponent(id);
        var actions = el('span', 'rg-row-actions');
        var rm = el('button', 'rg-btn rg-btn-small rg-btn-ghost rg-maker-remove', 'Remove');
        rm.type = 'button';
        actions.appendChild(rm);
        li.appendChild(a);
        li.appendChild(actions);
        return li;
    }

    $('rg-makers').addEventListener('click', function (e) {
        var btn = e.target.closest('.rg-maker-remove');
        if (!btn) return;
        var row = btn.closest('.rg-maker');
        R.confirmInRow(btn.parentNode, 'Take them off your list?', 'Remove', function (restore) {
            send('removemaker/' + encodeURIComponent(PID), { MakerId: row.getAttribute('data-maker-id') }).then(function (r) {
                if (r.status !== 0) { restore(); R.say(makerMsg, whyNot(r, 'Please try again.'), true); return; }
                row.parentNode.removeChild(row);
                R.say(makerMsg, 'Removed from your list.', false);
                makerSearch.focus();
            });
        });
    });

    /* ---------- Remove everything, reminders ---------- */

    $('rg-clear-btn').addEventListener('click', function () {
        R.confirmInRow(this.parentNode, 'This deletes every size, color and note here. Makers you picked stay on your list.', 'Remove them', function (restore) {
            send('clearall/' + encodeURIComponent(PID), {}).then(function (r) {
                if (r.status === 0) { R.reloadWith('Your sizes are removed.'); return; }
                restore();
                R.say($('rg-clear-msg'), whyNot(r, 'Nothing was removed.'), true);
            });
        }, 'Keep them');
    });

    $('rg-no-reminders').addEventListener('change', function () {
        var box = this;
        var on = box.checked;
        send('save/' + encodeURIComponent(PID), { NoReminders: on ? '1' : '0' }).then(function (r) {
            if (r.status !== 0) { box.checked = !on; R.toast(whyNot(r, 'Please try again.'), true); return; }
            R.toast(on ? 'We will not remind you about sizes.' : 'Reminders are on.');
        });
    });

    /* ---------- Print ---------- */

    // The card shows the drawings for the chosen silhouette, every line numbered.
    window.addEventListener('beforeprint', function () {
        var box = $('rg-print-figs');
        box.textContent = '';
        ['head_front', 'body_front', 'body_back', 'arm_bent', 'hand', 'leg'].forEach(function (view) {
            var svg = $all('.rg-drawing-views .rg-fig[data-view="' + view + '"]').filter(function (s) {
                return LIMBS.indexOf(view) !== -1 || s.getAttribute('data-silhouette') === S.silhouette;
            })[0].cloneNode(true);
            var full = svg.getAttribute('data-full');
            var size = full.split(' ').map(Number);
            svg.setAttribute('viewBox', full);
            svg.classList.remove('is-closeup');
            svg.style.setProperty('--rg-k', String(Math.max(size[2] / 220, size[3] / 380)));
            box.appendChild(svg);
        });
        page.classList.toggle('is-blank', !hasSizes());
    });

    /* ---------- Links to one measurement (#m=11) or piece (#piece=hood) ---------- */

    function followHash() {
        var m = /^#m=([a-z_]+|\d{1,2})$/.exec(location.hash);
        var p = /^#piece=([a-z_]+)$/.exec(location.hash);
        var key = m ? (KEYS[Number(m[1]) - 1] || (KEYS.indexOf(m[1]) !== -1 ? m[1] : null)) : null;
        if (!key && !(p && D.pieces[p[1]])) return false;
        closeIntro();
        leaveGuide();
        closeFinish();
        if (key) { setFilter(null); open(key, true); } else choosePiece(p[1]);
        return true;
    }
    window.addEventListener('hashchange', followHash);

    /* ---------- Layout ---------- */

    function relayout() {
        if (!phone.matches && !S.active && page.getAttribute('data-mode') === 'page' && measuresOfFilter().length) S.active = S.next || KEYS[0];
        place();
        if (S.active) paintEditor();
        paint();
    }
    phone.addEventListener('change', relayout);
    var resizeTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(paintDrawing, 120);
    });

    relayout();
    // A link to one measurement or piece goes straight there.
    if (!followHash() && intro) openIntro();
})();
