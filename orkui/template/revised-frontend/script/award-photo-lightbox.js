/* ===========================================================
 * Award photo lightbox. Click any .pn-ai-photo-thumb[data-full] (an <a> around the
 * thumbnail) to view the full image. Esc / backdrop click / close button dismiss it;
 * left/right arrows step through the thumbs sharing the same data-group.
 * No jQuery, no stylesheet dependency beyond award-info.css; the caption is shown
 * as text (textContent) and as the image's alt.
 * =========================================================== */
(function() {
    if (window.ornPhotoLightbox) return;
    var box = null, img = null, cap = null, items = [], idx = 0, lastFocus = null;

    function build() {
        box = document.createElement('div');
        box.className = 'pn-ai-lightbox';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-label', 'Photo viewer');
        box.hidden = true;
        box.innerHTML = '<button type="button" class="pn-ai-lb-close" aria-label="Close">&times;</button>'
            + '<button type="button" class="pn-ai-lb-nav pn-ai-lb-prev" aria-label="Previous photo">&#8249;</button>'
            + '<figure class="pn-ai-lb-fig"><img class="pn-ai-lb-img" alt=""><figcaption class="pn-ai-lb-cap"></figcaption><div class="pn-ai-lb-by"></div></figure>'
            + '<button type="button" class="pn-ai-lb-nav pn-ai-lb-next" aria-label="Next photo">&#8250;</button>';
        document.body.appendChild(box);
        img = box.querySelector('.pn-ai-lb-img');
        cap = box.querySelector('.pn-ai-lb-cap');
        box.querySelector('.pn-ai-lb-close').addEventListener('click', close);
        box.querySelector('.pn-ai-lb-prev').addEventListener('click', function() { step(-1); });
        box.querySelector('.pn-ai-lb-next').addEventListener('click', function() { step(1); });
        box.addEventListener('click', function(e) { if (e.target === box) close(); });
    }
    // "Made by X, Y", each linking to their Artisan Portfolio.
    function credit(data) {
        var by = box.querySelector('.pn-ai-lb-by'), list = [];
        try { list = JSON.parse(data || '[]'); } catch (e) { /* no credit */ }
        var ov = document.getElementById('pn-award-info-overlay');
        var uir = (ov && ov.getAttribute('data-uir')) || '/orkui/';
        by.textContent = list.length ? 'Made by ' : '';
        by.hidden = !list.length;
        list.forEach(function(a, i) {
            var link = document.createElement('a');
            link.href = uir + 'Player/portfolio/' + (+a.MundaneId);
            link.textContent = a.Persona;
            if (i) by.appendChild(document.createTextNode(', '));
            by.appendChild(link);
            if (a.Note) by.appendChild(document.createTextNode(' (' + a.Note + ')'));
        });
    }
    function show() {
        var it = items[idx];
        img.src = it.getAttribute('data-full');
        var c = it.getAttribute('data-caption') || '';
        img.alt = c || 'Photo ' + (idx + 1) + ' of ' + items.length;
        cap.textContent = c;
        cap.style.display = c ? '' : 'none';
        credit(it.getAttribute('data-artisans'));
        var multi = items.length > 1;
        box.querySelector('.pn-ai-lb-prev').style.display = multi ? '' : 'none';
        box.querySelector('.pn-ai-lb-next').style.display = multi ? '' : 'none';
    }
    function step(d) { idx = (idx + d + items.length) % items.length; show(); }
    function isOpen() { return box && !box.hidden; }
    function open(el) {
        if (!box) build();
        var g = el.getAttribute('data-group');
        items = g ? Array.prototype.slice.call(document.querySelectorAll('.pn-ai-photo-thumb[data-group="' + g.replace(/"/g, '') + '"]')) : [el];
        idx = Math.max(0, items.indexOf(el));
        lastFocus = el;
        box.hidden = false;
        show();
        box.querySelector('.pn-ai-lb-close').focus();
    }
    function close() {
        if (!isOpen()) return;
        box.hidden = true;
        img.removeAttribute('src');
        if (lastFocus && document.body.contains(lastFocus)) lastFocus.focus();
    }
    document.addEventListener('click', function(e) {
        var a = e.target.closest ? e.target.closest('.pn-ai-photo-thumb[data-full]') : null;
        if (!a) return;
        e.preventDefault();
        open(a);
    });
    // Capture phase + stopPropagation so Esc closes only the lightbox, not the
    // award modal underneath it.
    document.addEventListener('keydown', function(e) {
        if (!isOpen()) return;
        if (e.key === 'Escape' || e.keyCode === 27) { e.stopPropagation(); e.preventDefault(); close(); }
        else if (e.key === 'Tab' && window.ornAwardPhotos) { e.stopPropagation(); window.ornAwardPhotos.trapTab(e, box); }
        else if (e.key === 'ArrowLeft' && items.length > 1) { e.stopPropagation(); step(-1); }
        else if (e.key === 'ArrowRight' && items.length > 1) { e.stopPropagation(); step(1); }
    }, true);
    window.ornPhotoLightbox = { open: open, close: close };
})();
