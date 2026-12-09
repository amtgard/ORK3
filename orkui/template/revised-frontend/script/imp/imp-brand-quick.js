/*
 * The header's quick brand panel (B-M9, brand-design §7.4 "M9 quick panel").
 *
 * #imp-brand-btn toggles #imp-brand-panel: a popover on desktop, a bottom
 * sheet at 600px and under. It closes on Escape, on a tap outside and on its
 * Close button, and gives focus back to the button. Contents, built from
 * window.ImpBrand each time it opens (a studio that applies a newer brand is
 * reflected the next time); the panel itself makes no request:
 *   - the palette: swatches, tap to copy a hex code;
 *   - the title and body font names;
 *   - the primary mark's thumbnail and its download (ImpBrandCore.downloadFile);
 *   - the hashtags with "Copy all";
 *   - the scope's own accounts, tap to copy;
 *   - "Brand guidelines", linked through ImpShell.url('brand') (left out when '').
 * Depends on ImpBrandCore and ImpBrandUi (loaded just before by the partial).
 */
(function (root) {
    'use strict';

    var doc = root.document;
    var btn = doc.getElementById('imp-brand-btn');
    var panel = doc.getElementById('imp-brand-panel');
    var C = root.ImpBrandCore;
    var U = root.ImpBrandUi;
    if (!btn || !panel || !C || !U || btn.getAttribute('data-imp-bq') === '1') return;
    btn.setAttribute('data-imp-bq', '1');

    var wrap = btn.parentNode;
    var scrim = doc.createElement('div');
    scrim.className = 'imp-bq-scrim';
    scrim.hidden = true;
    scrim.setAttribute('aria-hidden', 'true');
    wrap.appendChild(scrim);

    var noteTimer = 0;

    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }

    function icon(cls) {
        var i = el('i', cls);
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function section(title, id) {
        var s = el('section', 'imp-bq-sec');
        var h = el('p', 'imp-bq-h', title);
        h.id = id;
        s.setAttribute('aria-labelledby', id);
        s.appendChild(h);
        return s;
    }

    /** A visible echo of what was copied (the live region speaks it). */
    function noted(promise, text) {
        var note = panel.querySelector('.imp-bq-note');
        if (!note || !promise) return;
        promise.then(function () {
            note.textContent = text;
            clearTimeout(noteTimer);
            noteTimer = setTimeout(function () { note.textContent = ''; }, 2500);
        }, function () {
            note.textContent = "Couldn't copy. Select the text and copy it yourself.";
        });
    }

    function copyButton(cls, children, value, spoken) {
        var b = el('button', cls);
        b.type = 'button';
        children.forEach(function (c) { b.appendChild(c); });
        b.addEventListener('click', function () {
            var p = U.copy(value, spoken);
            noted(p, spoken);
            p.catch(function () { /* said in the live region and the note */ });
        });
        return b;
    }

    function brandUrl() {
        var S = root.ImpShell;
        if (!S || typeof S.url !== 'function') return '';
        try { return String(S.url('brand') || ''); } catch (e) { return ''; }
    }

    function fontNote(face) {
        if (!face) return '';
        return face.source === 'ork' ? 'Ships with the ORK only' : 'Free to download';
    }

    function render(brand) {
        panel.textContent = '';
        var name = (brand.scope && (brand.scope.shortName || brand.scope.name)) || 'Your group';

        // Head: the group's name and Close.
        var head = el('div', 'imp-bq-head');
        var title = el('p', 'imp-bq-title', name);
        title.id = 'imp-bq-title';
        head.appendChild(title);
        var close = el('button', 'imp-bq-close');
        close.type = 'button';
        close.setAttribute('aria-label', 'Close the brand panel');
        close.appendChild(icon('fas fa-xmark'));
        close.addEventListener('click', function () { hide(true); });
        head.appendChild(close);
        panel.appendChild(head);
        panel.setAttribute('aria-labelledby', 'imp-bq-title');

        // Colors.
        var sws = C.brandSwatches(brand);
        var colors = section('Colors', 'imp-bq-h-colors');
        var from = brand.palette && brand.palette[0] ? C.sourceChip(brand, brand.palette[0].from) : '';
        if (C.brandIsFloor(brand)) {
            colors.appendChild(el('p', 'imp-bq-hint', "No brand colors yet. These are the ORK defaults."));
        } else if (from) {
            colors.appendChild(el('p', 'imp-bq-src', from));
        }
        var row = el('ul', 'imp-bq-sws');
        sws.forEach(function (s) {
            var li = el('li', 'imp-bq-sw');
            li.appendChild(U.swatch(s, { onCopy: function (p, hex) { noted(p, 'Copied ' + hex); } }));
            li.appendChild(el('span', 'imp-bq-hex', s.hex.toUpperCase()));
            row.appendChild(li);
        });
        colors.appendChild(row);
        if (sws.length) colors.appendChild(el('p', 'imp-bq-hint', 'Tap a color to copy its code.'));
        panel.appendChild(colors);

        // Fonts.
        var f = C.brandFonts(brand);
        var fonts = section('Fonts', 'imp-bq-h-fonts');
        var dl = el('dl', 'imp-bq-fonts');
        [['Titles', f.title], ['Body text', f.body]].forEach(function (r) {
            dl.appendChild(el('dt', '', r[0]));
            var dd = el('dd');
            dd.appendChild(el('span', 'imp-bq-font', r[1] ? r[1].label : 'Open Sans'));
            var n = fontNote(r[1]);
            if (n) dd.appendChild(el('span', 'imp-bq-fnote', n));
            dl.appendChild(dd);
        });
        fonts.appendChild(dl);
        panel.appendChild(fonts);

        // Primary mark.
        var mark = brand.marks && brand.marks[0];
        var file = mark ? C.downloadFile(mark) : null;
        if (file && (file.master || file.url)) {
            var logo = section('Logo', 'imp-bq-h-logo');
            var box = el('div', 'imp-bq-mark');
            var tile = el('div', 'imp-bq-tile');
            var img = el('img');
            img.src = file.thumb || file.url || file.master;
            img.alt = mark.name || 'Primary mark';
            img.loading = 'lazy';
            img.decoding = 'async';
            tile.appendChild(img);
            box.appendChild(tile);
            var side = el('div', 'imp-bq-mark-side');
            side.appendChild(el('span', 'imp-bq-mark-name', mark.name || 'Primary mark'));
            var kind = file.ext === 'jpg' ? 'JPEG' : 'PNG';
            var a = el('a', 'imp-btn imp-btn-secondary imp-bq-dl');
            a.href = file.master || file.url;
            a.setAttribute('download', C.slug(name) + '-' + C.slug(mark.name || 'mark') + '.' + (file.ext === 'jpg' ? 'jpg' : 'png'));
            a.appendChild(icon('fas fa-download'));
            a.appendChild(el('span', '', 'Download ' + kind));
            side.appendChild(a);
            box.appendChild(side);
            logo.appendChild(box);
            panel.appendChild(logo);
        }

        // Hashtags.
        var line = C.hashtagLine(brand);
        if (line) {
            var tags = section('Hashtags', 'imp-bq-h-tags');
            tags.appendChild(el('p', 'imp-bq-tags', line));
            tags.appendChild(copyButton('imp-btn imp-btn-secondary imp-bq-copyall',
                [icon('fas fa-copy'), el('span', '', 'Copy all')], line, 'Copied all hashtags'));
            panel.appendChild(tags);
        }

        // Own accounts.
        var handles = (brand.words && Array.isArray(brand.words.handles)) ? brand.words.handles : [];
        var platforms = {};
        (C.PLATFORMS || []).forEach(function (p) { platforms[p.key] = p; });
        var items = handles.filter(function (h) { return h && (h.handle || h.url); });
        if (items.length) {
            var acc = section('Our accounts', 'imp-bq-h-acc');
            var ul = el('ul', 'imp-bq-accounts');
            items.forEach(function (h) {
                var p = platforms[h.platform] || { label: h.label || h.platform, icon: 'fa-globe' };
                var value = h.handle ? '@' + h.handle : h.url;
                var li = el('li');
                var ico = icon((p.icon === 'fa-globe' ? 'fas ' : 'fab ') + p.icon);
                var b = copyButton('imp-bq-acc', [ico, el('span', 'imp-bq-acc-pl', h.label || p.label), el('span', 'imp-bq-acc-h', value)],
                    value, 'Copied ' + value);
                b.setAttribute('data-tip', 'Tap to copy');
                li.appendChild(b);
                ul.appendChild(li);
            });
            acc.appendChild(ul);
            panel.appendChild(acc);
        }

        panel.appendChild(el('p', 'imp-bq-note')).setAttribute('aria-hidden', 'true');

        var url = brandUrl();
        if (url) {
            var foot = el('div', 'imp-bq-foot');
            var link = el('a', 'imp-bq-link');
            link.href = url;
            link.setAttribute('data-imp-guard', '');
            link.appendChild(el('span', '', 'Brand guidelines'));
            link.appendChild(icon('fas fa-arrow-right'));
            foot.appendChild(link);
            panel.appendChild(foot);
        }

        var dot = btn.querySelector('.imp-bq-dot');
        if (dot && sws[0]) dot.style.backgroundColor = sws[0].hex;
    }

    // ---- open / close ----

    function isOpen() { return !panel.hidden; }

    function show() {
        var brand = U.current();
        if (!brand) return;
        render(brand);
        panel.hidden = false;
        scrim.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
        wrap.classList.add('is-open');
        doc.addEventListener('keydown', onKey, true);
        doc.addEventListener('pointerdown', onOutside, true);
        doc.addEventListener('focusin', onFocusIn, true);
        panel.focus();
    }

    function hide(returnFocus) {
        if (!isOpen()) return;
        panel.hidden = true;
        scrim.hidden = true;
        btn.setAttribute('aria-expanded', 'false');
        wrap.classList.remove('is-open');
        doc.removeEventListener('keydown', onKey, true);
        doc.removeEventListener('pointerdown', onOutside, true);
        doc.removeEventListener('focusin', onFocusIn, true);
        if (returnFocus) btn.focus();
    }

    function onKey(e) {
        if (e.key === 'Escape' || e.key === 'Esc') {
            e.preventDefault();
            e.stopPropagation();
            hide(true);
        }
    }

    function focusable(t) {
        return !!(t && t.closest && t.closest('a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])'));
    }

    function onOutside(e) {
        var t = e.target;
        if (panel.contains(t) || btn.contains(t)) return;
        // A tap on another control goes on to that control; anywhere else, focus returns to Brand.
        hide(!focusable(t));
    }

    function onFocusIn(e) {
        var t = e.target;
        if (panel.contains(t) || btn.contains(t)) return;
        hide(false);
    }

    btn.addEventListener('click', function () {
        if (isOpen()) hide(true);
        else show();
    });
})(window);
