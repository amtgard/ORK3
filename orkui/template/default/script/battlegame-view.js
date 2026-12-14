/*
 * Battle game read view. Fills the empty Markdown containers from BglConfig.game.html through
 * DOMPurify (the server already rendered it safely; this is the second guard), and wires Delete and Print.
 */
(function () {
    'use strict';
    var cfg = window.BglConfig || {};
    var game = cfg.game;
    if (!game) return;

    function clean(html) {
        return window.DOMPurify ? window.DOMPurify.sanitize(String(html || '')) : '';
    }

    var html = game.html || {};
    document.querySelectorAll('.bgl-md[data-md]').forEach(function (el) {
        el.innerHTML = clean(html[el.getAttribute('data-md')]);
    });
    var variants = html.variants || {};
    document.querySelectorAll('.bgl-md[data-md-variant]').forEach(function (el) {
        el.innerHTML = clean(variants[el.getAttribute('data-md-variant')]);
    });

    var printBtn = document.getElementById('bgl-print');
    if (printBtn) printBtn.addEventListener('click', function () { window.print(); });

    var delBtn = document.getElementById('bgl-delete');
    if (delBtn && game.can_edit) {
        delBtn.addEventListener('click', function () {
            if (!window.orkConfirm) return;
            window.orkConfirm({ title: 'Delete this game?', body: 'It will be removed from your games.', confirmLabel: 'Delete', danger: true }).then(function (ok) {
                if (!ok) return;
                delBtn.disabled = true;
                var fd = new FormData();
                fd.append('id', game.id);
                fetch(cfg.uir + 'BattleGameAjax/delete', {
                    method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' }
                }).then(function (r) { return r.json(); }).catch(function () { return { status: 1, error: 'Network problem. Try again.' }; })
                    .then(function (r) {
                        if (r.status === 0) { window.location.href = cfg.uir + 'BattleGame/index'; return; }
                        delBtn.disabled = false;
                        if (window.orkAlert) window.orkAlert({ title: 'Could not delete', body: r.error || 'Try again.' });
                    });
            });
        });
    }
})();
