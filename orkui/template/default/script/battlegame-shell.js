/*
 * The ORK report shell (.rp-*, reports.css) for the battle game pages that draw themselves: sidebar cards, tables, and the page title.
 * Loaded by BattleGame_shell.tpl right after the navigation, so before the page's own script. Every string goes in with textContent.
 */
(function (win) {
    'use strict';

    function el(doc, tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    /** A sidebar card in the ORK report shell (.rp-filter-card): {card, body}. */
    function card(doc, icon, title, cls) {
        var c = el(doc, 'section', 'rp-filter-card' + (cls ? ' ' + cls : ''));
        var h = el(doc, 'h2', 'rp-filter-card-header');
        var i = el(doc, 'i', 'fas ' + icon); i.setAttribute('aria-hidden', 'true');
        h.appendChild(i); h.appendChild(doc.createTextNode(' ' + title));
        var b = el(doc, 'div', 'rp-filter-card-body');
        c.appendChild(h); c.appendChild(b);
        return { card: c, body: b };
    }
    /** A control under its visible label, as in every ORK report form: a <label> holding both. */
    function field(doc, label, control) {
        var l = el(doc, 'label', 'bgl-field');
        l.appendChild(el(doc, 'span', 'bgl-label', label));
        l.appendChild(control);
        return l;
    }
    /** Several nodes on one row ('bgl-inline': a box and its button; 'bgl-form-end': the buttons that end a form). */
    function row(doc, cls, nodes) {
        var r = el(doc, 'div', cls);
        nodes.forEach(function (n) { r.appendChild(n); });
        return r;
    }
    /** An empty list: what is missing, then what to do about it. */
    function empty(doc, icon, text, hint) {
        var d = el(doc, 'div', 'bgl-empty');
        var i = el(doc, 'i', 'fas ' + icon); i.setAttribute('aria-hidden', 'true');
        d.appendChild(i); d.appendChild(el(doc, 'p', '', text));
        if (hint) d.appendChild(el(doc, 'p', 'bgl-empty-hint', hint));
        return d;
    }
    /** The page header and the breadcrumb are drawn by the server: keep both in step after a rename. */
    function setTitle(doc, text) {
        Array.prototype.forEach.call(doc.querySelectorAll('.rp-header-title, .bgl-crumbs [aria-current]'), function (n) { n.textContent = text; });
    }
    /** A list as the house table: headings, then one array of cells per row ({text, href, sort, note} or a string). DataTables sorts it when loaded. */
    function table(heads, rows) {
        var doc = win.document;
        var t = el(doc, 'table', 'display bgl-table');
        var tr = el(doc, 'tr');
        heads.forEach(function (h) { tr.appendChild(el(doc, 'th', '', h)); });
        var thead = el(doc, 'thead'); thead.appendChild(tr); t.appendChild(thead);
        var tb = el(doc, 'tbody');
        rows.forEach(function (cells) {
            var r = el(doc, 'tr');
            cells.forEach(function (c, i) {
                if (typeof c === 'string') c = { text: c };
                var td = el(doc, 'td', i === 0 ? 'bgl-cell-name' : '', c.href ? null : c.text);
                if (i > 0) td.setAttribute('data-label', heads[i]);
                if (c.sort !== undefined) td.setAttribute('data-order', String(c.sort));
                if (c.href) { var a = el(doc, 'a', '', c.text); a.href = c.href; td.appendChild(a); }
                if (c.note) td.appendChild(el(doc, 'div', 'bgl-muted', c.note));
                r.appendChild(td);
            });
            tb.appendChild(r);
        });
        t.appendChild(tb);
        return t;
    }
    function sortable(t) {
        var $ = win.jQuery;
        if ($ && $.fn && $.fn.DataTable) $(t).DataTable({ paging: false, searching: false, info: false, autoWidth: false, order: [] });
    }

    // On a phone the navigation scrolls sideways: start with the current entry in view.
    (function () {
        var row = win.document.querySelector('.bgl-nav-items'), on = row && row.querySelector('.is-active');
        if (on) row.scrollLeft = Math.max(0, on.offsetLeft - row.offsetLeft - (row.clientWidth - on.offsetWidth) / 2);
    }());

    win.BglShell = { card: card, field: field, row: row, empty: empty, setTitle: setTitle, table: table, sortable: sortable };
}(window));
