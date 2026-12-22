/*
 * CA-01 game card: draws the chosen layout in the print palette and wires the Print button. Everything from the server goes in with
 * textContent or as vnodes through BgmRender.mount; no markup is ever built from a string.
 */
(function () {
    'use strict';
    var cfg = window.BglCard || {};

    var print = document.getElementById('bgx-print');
    if (print) print.addEventListener('click', function () { window.print(); });

    var host = document.getElementById('bgx-map');
    if (!host || !cfg.layout || !window.BgmCore || !window.BgmRender || !cfg.mapCatalog) return;
    try {
        window.BgmCore.configure(cfg.mapCatalog);
        var teams = {};
        (cfg.teams || []).forEach(function (t) { teams[t.id] = t; });
        var v = window.BgmRender.render(
            { layout: cfg.layout.doc, base: cfg.layout.base_doc || null, game: { teams: teams, objectives: {} } },
            { mode: 'view', palette: 'print', showRings: true, idPrefix: window.BgmRender.nextPrefix() }
        );
        // The print palette is explicit colours; screen classes would let battlegame-map.css (dark mode too) repaint the sheet. Keep the root's only.
        window.BgmRender.walk(v, function (x) { if (x.attrs) delete x.attrs['class']; });
        v.attrs['class'] = 'bgm-svg bgm-print';
        var node = window.BgmRender.mount(v, document);
        node.setAttribute('class', (node.getAttribute('class') || '') + ' bgx-svg');
        host.insertBefore(node, host.firstChild);
    } catch (e) {
        var msg = document.createElement('p');
        msg.className = 'bgl-muted';
        msg.textContent = 'The map could not be drawn.';
        host.appendChild(msg);
    }
})();
