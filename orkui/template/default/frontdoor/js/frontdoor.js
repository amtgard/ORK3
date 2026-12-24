(function () {
  // ---- Hero carousel: auto-advance with a11y controls ----------------------
  // WCAG 2.2.2 (pausable), 2.3.3 (prefers-reduced-motion), 4.1.2 (labelled dots).
  var prefersReduced = window.matchMedia
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  document.querySelectorAll('.fd-carousel').forEach(function (car) {
    var slides = car.querySelectorAll('.fd-slide');
    var dots = car.querySelectorAll('.fd-dot');
    var toggle = car.querySelector('.fd-carousel-toggle');
    if (slides.length < 2) return;

    // Expose the carousel as a labelled region so assistive tech announces it
    // as a "carousel" and users can navigate to it. Respect any role/label the
    // template already set.
    if (!car.hasAttribute('role')) { car.setAttribute('role', 'region'); }
    car.setAttribute('aria-roledescription', 'carousel');
    if (!car.getAttribute('aria-label') && !car.getAttribute('aria-labelledby')) {
      car.setAttribute('aria-label', 'Featured highlights');
    }

    // Visually-hidden polite live region for slide-change announcements. Only
    // user-initiated changes update it (see go(n, true)); the auto-advance
    // timer stays silent so it doesn't nag screen-reader users.
    var live = document.createElement('div');
    live.className = 'fd-carousel-live';
    live.setAttribute('aria-live', 'polite');
    live.setAttribute('aria-atomic', 'true');
    live.style.cssText = 'position:absolute;width:1px;height:1px;padding:0;'
      + 'margin:-1px;overflow:hidden;clip:rect(0 0 0 0);clip-path:inset(50%);'
      + 'white-space:nowrap;border:0;';
    car.appendChild(live);

    var i = 0,
      ms = parseInt(car.getAttribute('data-autoplay') || '4500', 10),
      t = null,
      pointerIn = false,
      focusIn = false,
      // Under reduced-motion we start paused (no autoplay) but still let the
      // user press Play to opt in.
      userPaused = !!prefersReduced;
    if (isNaN(ms) || ms < 100) ms = 4500;

    // Take the outgoing slide out of the tab order / SR output, and restore the
    // incoming one. inert (where supported) also removes pointer + focus; the
    // aria-hidden mirror covers assistive tech regardless.
    function hideSlide(el) {
      el.setAttribute('aria-hidden', 'true');
      el.setAttribute('inert', '');
    }
    function showSlide(el) {
      el.removeAttribute('aria-hidden');
      el.removeAttribute('inert');
    }
    // Initial state: only the active slide is exposed.
    slides.forEach(function (s, idx) { if (idx === i) { showSlide(s); } else { hideSlide(s); } });

    function go(n, announce) {
      slides[i].classList.remove('is-active');
      hideSlide(slides[i]);
      if (dots[i]) { dots[i].classList.remove('on'); dots[i].removeAttribute('aria-current'); }
      i = (n + slides.length) % slides.length;
      slides[i].classList.add('is-active');
      showSlide(slides[i]);
      if (dots[i]) { dots[i].classList.add('on'); dots[i].setAttribute('aria-current', 'true'); }
      // Announce only on user-initiated changes, never on the autoplay timer.
      if (announce) { live.textContent = 'Slide ' + (i + 1) + ' of ' + slides.length; }
    }
    function stop() { if (t) { clearInterval(t); t = null; } }
    function restart() {
      stop();
      if (!userPaused && !pointerIn && !focusIn) { t = setInterval(function () { go(i + 1); }, ms); }
    }
    function syncToggle() {
      if (!toggle) return;
      var icon = toggle.querySelector('i');
      if (userPaused) {
        toggle.setAttribute('aria-label', 'Play slideshow');
        toggle.setAttribute('aria-pressed', 'true');
        if (icon) { icon.className = 'fas fa-play'; }
      } else {
        toggle.setAttribute('aria-label', 'Pause slideshow');
        toggle.setAttribute('aria-pressed', 'false');
        if (icon) { icon.className = 'fas fa-pause'; }
      }
    }

    dots.forEach(function (d, idx) {
      d.addEventListener('click', function () { go(idx, true); restart(); });
    });

    // Pause auto-advance while the pointer or keyboard focus is inside the
    // carousel (transient — does not flip the user's explicit pause state).
    // The two sources are tracked separately so one ending never resumes
    // autoplay while the other is still inside.
    car.addEventListener('mouseenter', function () { pointerIn = true; stop(); });
    car.addEventListener('mouseleave', function () { pointerIn = false; restart(); });
    // Only keyboard focus counts: a mouse click on a dot/toggle also fires
    // focusin, and that must not leave a sticky pause after the pointer leaves.
    car.addEventListener('focusin', function (e) {
      var el = e.target, kb = true;
      try { kb = !el.matches || el.matches(':focus-visible'); } catch (err) { kb = true; }
      if (!kb) { return; }
      focusIn = true; stop();
    });
    car.addEventListener('focusout', function (e) {
      if (!car.contains(e.relatedTarget)) { focusIn = false; restart(); }
    });

    if (toggle) {
      toggle.addEventListener('click', function () {
        userPaused = !userPaused;
        syncToggle();
        restart();
      });
    }

    // Touch-swipe: horizontal drag past a threshold advances/rewinds a slide.
    // Only act when the gesture is clearly horizontal so vertical page scroll
    // isn't hijacked. Passive listeners — we never preventDefault.
    var swipeX = null, swipeY = null;
    car.addEventListener('touchstart', function (e) {
      var tt = e.changedTouches && e.changedTouches[0];
      if (!tt) { return; }
      swipeX = tt.clientX;
      swipeY = tt.clientY;
    }, { passive: true });
    car.addEventListener('touchend', function (e) {
      if (swipeX === null) { return; }
      var tt = e.changedTouches && e.changedTouches[0];
      if (!tt) { swipeX = swipeY = null; return; }
      var dx = tt.clientX - swipeX,
        dy = tt.clientY - swipeY;
      swipeX = swipeY = null;
      if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) {
        go(dx < 0 ? i + 1 : i - 1, true);
        restart();
      }
    }, { passive: true });

    syncToggle();
    restart();
  });

  // ---- Photos that did not load ---------------------------------------------
  // Swap the browser's broken-image icon for a plain panel (.fd-nophoto).
  function noPhoto(img) {
    if (!img.parentNode || img.hasAttribute('onerror') || /\.svg(\?|$)/i.test(img.currentSrc || img.src)) { return; }
    // A crest that is missing becomes the group's initials.
    var seal = img.closest ? img.closest('.pk-seal,.kh-seal') : null;
    if (seal) {
      seal.className = seal.className.replace(/is-(cut|matted)/, 'is-monogram');
      seal.textContent = img.alt.replace(/^Arms of (the )?/i, '').split(/\s+/).slice(0, 3)
        .map(function (w) { return w.charAt(0).toUpperCase(); }).join('');
      return;
    }
    var panel = document.createElement('span');
    panel.className = (img.className + ' fd-nophoto').trim();
    panel.style.cssText = img.style.cssText;
    if (img.alt) { panel.setAttribute('role', 'img'); panel.setAttribute('aria-label', img.alt); }
    img.parentNode.replaceChild(panel, img);
  }
  document.querySelectorAll('.fd-main img').forEach(function (img) {
    if (img.complete && img.src && img.naturalWidth === 0) { noPhoto(img); return; }
    img.addEventListener('error', function () { noPhoto(img); });
  });

  // ---- Mobile nav toggle ---------------------------------------------------
  var nav = document.querySelector('.fd-nav');
  var toggle = document.querySelector('.fd-nav-toggle');
  if (nav && toggle) {
    toggle.setAttribute('aria-expanded', 'false');
    toggle.addEventListener('click', function () {
      var open = nav.classList.toggle('fd-nav-open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  // ---- Marketing-nav submenus: reflect open state for assistive tech -------
  // CSS reveals the dropdown on :hover / :focus-within; mirror that state onto
  // aria-expanded so screen-reader users know the submenu opened.
  document.querySelectorAll('.fd-navitem').forEach(function (item) {
    var trigger = item.querySelector('a[aria-haspopup="true"]');
    if (!trigger) return;
    function set(open) { trigger.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    item.addEventListener('mouseenter', function () { set(true); });
    item.addEventListener('mouseleave', function () {
      if (!item.contains(document.activeElement)) { set(false); }
    });
    item.addEventListener('focusin', function () { set(true); });
    item.addEventListener('focusout', function (e) {
      if (!item.contains(e.relatedTarget)) { set(false); }
    });
  });
})();

// ---- staff_roster: shared contact-card modal ------------------------------
// Drives the single shared #fdRosterModal contact card that staff_roster,
// org_roster and org_chart share (each opener is a <button
// class="fd-roster-card-modal"> carrying data-fd-*). Fully class/attribute-
// delegated off document, so it does not care how many of those blocks are on
// the page (or whether any are), and it lives
// here rather than inline in the partial so it is downloaded once and cacheable.
// Runs behind its own DOMContentLoaded shim — unlike the IIFE above, which runs
// at parse time, this one needs #fdRosterModal to already exist in the DOM.
(function () {
    if (window.__fdRosterModalInit) { return; }
    window.__fdRosterModalInit = true;
    function ready(fn) { if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); } }
    ready(function () {
        var modal = document.getElementById('fdRosterModal');
        if (!modal) { return; }
        var cardEl  = modal.querySelector('.fd-rmodal-card');
        var avatar  = document.getElementById('fdRModalAvatar');
        var elName  = document.getElementById('fdRModalName');
        var elSec   = document.getElementById('fdRModalSecondary');
        var elRole  = document.getElementById('fdRModalRole');
        var elBio   = document.getElementById('fdRModalBio');
        var elProfile = document.getElementById('fdRModalProfile');
        // An optional public contact address (data-fd-contact, absent whenever
        // the block's show_contact is off) — the dialog's primary action.
        var elContact = document.getElementById('fdRModalContact');
        var lastTrigger = null;
        var inertNodes = [];   // {el, hadAriaHidden, prevAriaHidden, hadInert}

        function setField(el, val) { if (val) { el.textContent = val; el.hidden = false; } else { el.textContent = ''; el.hidden = true; } }

        // Make everything outside the modal inert + aria-hidden so SR/keyboard
        // users can't Tab or scroll past the dialog. Walk the siblings of the
        // modal at every level from its parent up to <body> (mirrors the gallery
        // lightbox inert pattern).
        function setBackgroundInert(on) {
            if (on) {
                inertNodes = [];
                var node = modal;
                while (node && node.parentNode && node.parentNode.nodeType === 1) {
                    var parent = node.parentNode;
                    var kids = parent.children;
                    for (var k = 0; k < kids.length; k++) {
                        var sib = kids[k];
                        if (sib === node) { continue; }
                        inertNodes.push({
                            el: sib,
                            hadAriaHidden: sib.hasAttribute('aria-hidden'),
                            prevAriaHidden: sib.getAttribute('aria-hidden'),
                            hadInert: sib.hasAttribute('inert')
                        });
                        sib.setAttribute('aria-hidden', 'true');
                        sib.setAttribute('inert', '');
                    }
                    if (parent === document.body || parent.tagName === 'BODY') { break; }
                    node = parent;
                }
            } else {
                inertNodes.forEach(function (r) {
                    if (r.hadAriaHidden) { r.el.setAttribute('aria-hidden', r.prevAriaHidden); }
                    else { r.el.removeAttribute('aria-hidden'); }
                    if (!r.hadInert) { r.el.removeAttribute('inert'); }
                });
                inertNodes = [];
            }
        }

        function open(trigger) {
            var d = trigger.dataset;
            if (d.fdImg) {
                avatar.textContent = '';
                var im = document.createElement('img');
                im.src = d.fdImg; im.alt = '';
                avatar.appendChild(im);
            } else {
                avatar.textContent = d.fdInitials || '?';
            }
            elName.textContent = d.fdName || '';
            setField(elSec, d.fdSecondary || '');
            setField(elRole, d.fdRole || '');
            setField(elBio, d.fdBio || '');
            if (elContact) {
                var mail = d.fdContact || '';
                var mailText = elContact.querySelector('span') || elContact;
                if (mail) { elContact.setAttribute('href', 'mailto:' + mail); mailText.textContent = mail; elContact.hidden = false; }
                else { elContact.removeAttribute('href'); mailText.textContent = ''; elContact.hidden = true; }
            }
            if (elProfile) {
                if (d.fdLink) { elProfile.setAttribute('href', d.fdLink); elProfile.hidden = false; }
                else { elProfile.removeAttribute('href'); elProfile.hidden = true; }
            }
            lastTrigger = trigger;
            modal.hidden = false;
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            setBackgroundInert(true);
            document.body.style.overflow = 'hidden';
            cardEl.focus();
        }
        function close() {
            modal.classList.remove('is-open');
            modal.hidden = true;
            modal.setAttribute('aria-hidden', 'true');
            setBackgroundInert(false);
            document.body.style.overflow = '';
            if (lastTrigger && typeof lastTrigger.focus === 'function') { lastTrigger.focus(); }
            lastTrigger = null;
        }

        document.addEventListener('click', function (e) {
            var trigger = e.target.closest ? e.target.closest('.fd-roster-card-modal') : null;
            if (trigger) { e.preventDefault(); open(trigger); return; }
            if (e.target.closest && e.target.closest('[data-fd-close]')) { close(); }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal.classList.contains('is-open')) { close(); return; }
            var trigger = (e.target.closest) ? e.target.closest('.fd-roster-card-modal') : null;
            if (trigger && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); open(trigger); }
        });
        // Minimal focus trap: keep Tab within the dialog. The focusable set is
        // recomputed on each Tab (the close button, plus the profile link when
        // fdLink is set), returning focus to the dialog card when it is empty.
        modal.addEventListener('keydown', function (e) {
            if (e.key !== 'Tab' || !modal.classList.contains('is-open')) { return; }
            var focusables = modal.querySelectorAll('button, [href], [tabindex]:not([tabindex="-1"])');
            if (!focusables.length) { e.preventDefault(); cardEl.focus(); return; }
            var first = focusables[0], last = focusables[focusables.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        });
    });
})();

// Store Catalog detail dialog. catalog.tpl emits ONE shared #fdCatalogModal per
// page plus a JSON data island per block; this paints the dialog from the
// island of whichever block was clicked. Delegated off document and looking the
// dialog up at open time (not at ready), so it also works for blocks the CMS
// live preview injects after load. Every authored string lands via textContent.
(function () {
    if (window.__fdCatalogModalInit) { return; }
    window.__fdCatalogModalInit = true;

    var modal = null, card = null;
    var items = [], cur = 0, lastTrigger = null;
    var inertNodes = [];   // {el, hadAriaHidden, prevAriaHidden, hadInert}

    function q(sel) { return modal.querySelector(sel); }
    function setText(el, val) { el.textContent = val || ''; el.hidden = !val; }

    // Same background-inert walk as the roster card and the gallery lightbox.
    function setBackgroundInert(on) {
        if (on) {
            inertNodes = [];
            var node = modal;
            while (node && node.parentNode && node.parentNode.nodeType === 1) {
                var parent = node.parentNode;
                var kids = parent.children;
                for (var k = 0; k < kids.length; k++) {
                    var sib = kids[k];
                    if (sib === node) { continue; }
                    inertNodes.push({
                        el: sib,
                        hadAriaHidden: sib.hasAttribute('aria-hidden'),
                        prevAriaHidden: sib.getAttribute('aria-hidden'),
                        hadInert: sib.hasAttribute('inert')
                    });
                    sib.setAttribute('aria-hidden', 'true');
                    sib.setAttribute('inert', '');
                }
                if (parent === document.body || parent.tagName === 'BODY') { break; }
                node = parent;
            }
        } else {
            inertNodes.forEach(function (r) {
                if (r.hadAriaHidden) { r.el.setAttribute('aria-hidden', r.prevAriaHidden); }
                else { r.el.removeAttribute('aria-hidden'); }
                if (!r.hadInert) { r.el.removeAttribute('inert'); }
            });
            inertNodes = [];
        }
    }

    function showPhoto(it, p) {
        var ph = (it.photos || [])[p];
        var img = q('.fdb-cmodal-stage img');
        q('.fdb-cmodal-media').hidden = !ph;
        if (!ph) { img.removeAttribute('src'); return; }
        img.src = ph.src;
        img.alt = ph.alt || it.title || '';
        var btns = q('.fdb-cmodal-strip').children;
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('aria-pressed', i === p ? 'true' : 'false');
        }
    }

    function paint(i) {
        cur = (i + items.length) % items.length;
        var it = items[cur] || {};
        var photos = it.photos || [];

        var strip = q('.fdb-cmodal-strip');
        strip.textContent = '';
        strip.hidden = photos.length < 2;
        if (photos.length > 1) {
            photos.forEach(function (ph, p) {
                var b = document.createElement('button');
                b.type = 'button';
                b.setAttribute('aria-label', 'Photo ' + (p + 1) + ' of ' + photos.length);
                var im = document.createElement('img');
                im.src = ph.thumb || ph.src;
                im.alt = '';
                b.appendChild(im);
                b.addEventListener('click', function () { showPhoto(it, p); });
                strip.appendChild(b);
            });
        }
        showPhoto(it, 0);

        var badge = q('.fdb-cmodal-badge');
        if (it.badge) { badge.setAttribute('data-badge', it.badge); } else { badge.removeAttribute('data-badge'); }
        setText(badge, it.badgeLabel);
        q('.fdb-cmodal-title').textContent = it.title || '';
        setText(q('.fdb-cmodal-subtitle'), it.subtitle);
        setText(q('.fdb-cmodal-price'), it.price);
        setText(q('.fdb-cmodal-desc'), it.description);

        var cta = q('.fdb-cmodal-cta');
        var showCta = !!(it.href && it.cta && !it.soldOut);
        cta.hidden = !showCta;
        if (showCta) { cta.href = it.href; } else { cta.removeAttribute('href'); }
        q('.fdb-cmodal-cta-label').textContent = it.cta || '';
        q('.fdb-cmodal-soldout').hidden = !it.soldOut;

        q('.fdb-cmodal-nav').hidden = items.length < 2;
        q('.fdb-cmodal-count').textContent = (cur + 1) + ' of ' + items.length;
    }

    function open(trigger) {
        var block = trigger.closest('.fdb-catalog');
        var island = block ? block.querySelector('.fdb-catalog-data') : null;
        modal = document.getElementById('fdCatalogModal');
        if (!island || !modal) { return; }
        try { items = JSON.parse(island.textContent) || []; } catch (err) { items = []; }
        if (!items.length) { return; }
        card = q('.fdb-cmodal-card');
        // A thumb is aria-hidden and unfocusable; hand focus back to its card's
        // title button on close so a keyboard user lands somewhere real.
        var li = trigger.closest('.fdb-catalog-card');
        lastTrigger = (li && li.querySelector('.fdb-catalog-open')) || trigger;
        paint(parseInt(trigger.getAttribute('data-fdb-cat-open'), 10) || 0);
        modal.hidden = false;
        modal.classList.add('is-open');
        setBackgroundInert(true);
        document.body.style.overflow = 'hidden';
        card.focus();
    }

    function close() {
        if (!modal || !modal.classList.contains('is-open')) { return; }
        modal.classList.remove('is-open');
        modal.hidden = true;
        setBackgroundInert(false);
        document.body.style.overflow = '';
        if (lastTrigger && typeof lastTrigger.focus === 'function') { lastTrigger.focus(); }
        lastTrigger = null;
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest) { return; }
        var t = e.target.closest('[data-fdb-cat-open]');
        if (t) { e.preventDefault(); open(t); return; }
        if (!modal || !modal.classList.contains('is-open')) { return; }
        if (e.target.closest('[data-fdb-cat-close]')) { close(); return; }
        var step = e.target.closest('[data-fdb-cat-step]');
        if (step) { paint(cur + (parseInt(step.getAttribute('data-fdb-cat-step'), 10) || 0)); }
    });

    document.addEventListener('keydown', function (e) {
        if (!modal || !modal.classList.contains('is-open')) { return; }
        if (e.key === 'Escape') { close(); return; }
        if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && items.length > 1) {
            paint(cur + (e.key === 'ArrowLeft' ? -1 : 1));
            return;
        }
        if (e.key === 'Tab') {
            var f = Array.prototype.filter.call(
                card.querySelectorAll('button, [href]'),
                function (el) { return el.offsetParent !== null; }
            );
            if (!f.length) { e.preventDefault(); card.focus(); return; }
            var first = f[0], last = f[f.length - 1], active = document.activeElement;
            if (e.shiftKey && (active === first || active === card)) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && active === last) { e.preventDefault(); first.focus(); }
        }
    });
})();

// ---- Park finder: "Find Amtgard near you" (blocks/park_finder.tpl) -----------
// The visitor shares their location or types a place; FinderAjax/near answers
// with the nearest parks and this draws them as cards. Everything from the
// server goes in through textContent, and a link is used only when it is
// http(s), so no park data is ever parsed as HTML.
(function () {
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = text; }
        return n;
    }
    function safeUrl(u) { return typeof u === 'string' && /^https?:\/\//i.test(u) ? u : ''; }
    // Usage events for the site's own analytics, when it is loaded: that a
    // search ran and what it found, and which link on a card was followed.
    // Never the place typed or any coordinates.
    function track(name, params) {
        if (typeof window.gtag !== 'function') { return; }
        try { window.gtag('event', name, params); } catch (e) { /* analytics must never break the finder */ }
    }

    // Which unit leads, from the visitor's own browser language: Fahrenheit
    // first only where it is the everyday unit (the US and a few others), miles
    // first there and in the UK. Everyone else gets Celsius and kilometres
    // first. Both units are always shown; this only decides the order.
    var region = ((navigator.languages && navigator.languages[0]) || navigator.language || '').split('-')[1] || '';
    region = region.toUpperCase();
    var fahrenheitFirst = ['US', 'LR', 'MM', 'BS', 'BZ', 'KY', 'PW'].indexOf(region) >= 0;
    var milesFirst = fahrenheitFirst || region === 'GB';
    function temp(c, f) { return fahrenheitFirst ? f + '°F / ' + c + '°C' : c + '°C / ' + f + '°F'; }
    // The search radius is set in miles; in kilometres it is rounded to the nearest 10 so it reads as a radius.
    function reach(mi) { return milesFirst ? mi + ' miles' : (Math.round(mi * 1.609344 / 10) * 10 || 1) + ' km'; }
    function dist(mi, km) { return milesFirst ? mi + ' mi (' + km + ' km)' : km + ' km (' + mi + ' mi)'; }
    function link(text, href, newTab, onFollow) {
        var a = el('a', 'fd-link', text);
        a.href = href;
        if (newTab) { a.target = '_blank'; a.rel = 'noopener'; }
        if (onFollow) { a.addEventListener('click', onFollow); }
        return a;
    }

    function card(p, rank) {
        var c = el('article', 'fdb-finder-card');
        function followed(kind) {
            return function () { track('finder_click', { link_type: kind, park_id: p.id, rank: rank }); };
        }
        var home = safeUrl(p.siteUrl) || safeUrl(p.profileUrl);

        var head = el('div', 'fdb-finder-head');
        if (safeUrl(p.heraldry)) {
            var img = el('img', 'fdb-finder-crest');
            img.src = p.heraldry;
            img.alt = '';
            img.loading = 'lazy';
            img.addEventListener('error', function () { img.remove(); });
            head.appendChild(img);
        }
        var titles = el('div');
        var name = el('h3', 'fdb-finder-name');
        if (home) {
            var a = el('a', '', p.name);
            a.href = home;
            a.addEventListener('click', followed('name'));
            name.appendChild(a);
        } else {
            name.textContent = p.name;
        }
        titles.appendChild(name);
        var where = [p.place, p.kingdom].filter(Boolean).join(' · ');
        // A province or state search has no distance to show.
        var far = (typeof p.miles === 'number') ? dist(p.miles, p.km) + ' away' : '';
        var sub = [where, far].filter(Boolean).join(' · ');
        if (sub) { titles.appendChild(el('div', 'fdb-finder-sub', sub)); }
        head.appendChild(titles);
        c.appendChild(head);

        if (p.next) {
            var when = (p.next.isToday ? 'Today, ' : '') + p.next.dateLabel + (p.next.time ? ' at ' + p.next.time : '');
            c.appendChild(el('div', 'fdb-finder-when', 'Next meeting: ' + when));
            var place = p.next.online ? 'Meets online' : [p.next.venue, p.next.address].filter(Boolean).join(', ');
            if (place) { c.appendChild(el('div', 'fdb-finder-where', place)); }
        } else {
            c.appendChild(el('div', 'fdb-finder-sub', 'No meeting day is listed for this park yet.'));
        }

        if (typeof p.players === 'number' && p.players > 0) {
            var months = Math.max(1, Math.round((p.playerWeeks || 13) / 4.33));
            c.appendChild(el('div', 'fdb-finder-sub', 'About ' + p.players + ' players in the last '
                + (months === 1 ? 'month' : months + ' months')));
        } else if (p.players === null) {
            // Too few recorded sign-ins to give a figure. That is as often late
            // record keeping as a quiet park, so it is said gently and with the
            // one useful thing to do about it.
            // "Get in touch" is only said when the card offers a way to: the
            // park's own website or social page, or its Amtgard site.
            var reachable = !!(safeUrl(p.websiteUrl) || safeUrl(p.siteUrl));
            c.appendChild(el('div', 'fdb-finder-sub', p.anySignIns === false
                ? 'No recent sign-ins recorded.' + (reachable ? ' Contact the park before visiting.' : '')
                : 'A smaller group.' + (reachable ? ' Get in touch before your first visit.' : '')));
        }

        if (p.weather) {
            var wx = 'Forecast: high ' + temp(p.weather.highC, p.weather.highF);
            if (p.weather.lowC !== null) { wx += ', low ' + temp(p.weather.lowC, p.weather.lowF); }
            if (p.weather.precip !== null) { wx += ' · ' + p.weather.precip + '% chance of rain or snow'; }
            c.appendChild(el('div', 'fdb-finder-wx', wx));
        }

        var links = el('div', 'fdb-finder-links');
        if (p.next && !p.next.online && safeUrl(p.next.mapUrl)) { links.appendChild(link('Directions', p.next.mapUrl, true, followed('directions'))); }
        if (safeUrl(p.siteUrl)) { links.appendChild(link('Amtgard site', p.siteUrl, false, followed('park_site'))); }
        if (safeUrl(p.websiteUrl)) { links.appendChild(link(p.websiteLabel || 'Website', p.websiteUrl, true, followed('own_website'))); }
        if (safeUrl(p.profileUrl)) { links.appendChild(link('Park page on the ORK', p.profileUrl, false, followed('ork_page'))); }
        if (links.childNodes.length) { c.appendChild(links); }
        return c;
    }

    document.querySelectorAll('[data-fdb-finder]').forEach(function (root) {
        var form = root.querySelector('[data-fdb-finder-form]');
        var input = root.querySelector('.fdb-finder-input');
        var locate = root.querySelector('[data-fdb-finder-locate]');
        var go = root.querySelector('.fdb-finder-go');
        var status = root.querySelector('[data-fdb-finder-status]');
        var results = root.querySelector('[data-fdb-finder-results]');
        var endpoint = root.getAttribute('data-endpoint');
        if (!form || !input || !status || !results || !endpoint) { return; }
        var run = 0;

        function say(text, isError) {
            status.textContent = text;
            status.classList.toggle('is-error', !!isError);
        }
        function busy(on) {
            if (locate) { locate.disabled = on; }
            if (go) { go.disabled = on; }
        }
        function search(params, what, method) {
            var mine = ++run;
            busy(true);
            say('Looking for parks near ' + what + '…');
            var url = endpoint + '&miles=' + encodeURIComponent(root.getAttribute('data-miles') || '')
                + '&limit=' + encodeURIComponent(root.getAttribute('data-limit') || '') + params;
            fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (mine !== run) { return; }
                    busy(false);
                    results.textContent = '';
                    if (!d || !d.ok) { say((d && d.error) || 'That search did not work. Please try again.', true); return; }
                    var near = (d.origin && d.origin.label) || what;
                    var found = (d.parks && d.parks.length) || 0;
                    if (d.region) {
                        track('finder_search', { method: 'region', results: d.total || found, nearest_miles: -1 });
                        if (!found) {
                            say('No active parks are listed in ' + d.region + '. Try a city or postal code, or the map below.');
                            return;
                        }
                        d.parks.forEach(function (p, i) { results.appendChild(card(p, i + 1)); });
                        say(d.total > found
                            ? 'Showing ' + found + ' of ' + d.total + ' parks in ' + d.region + ', by city. Type a city or postal code to see the ones nearest you.'
                            : (found === 1 ? '1 park' : found + ' parks') + ' in ' + d.region + ', by city.');
                        return;
                    }
                    track('finder_search', { method: method, results: found, nearest_miles: found ? Math.round(d.parks[0].miles) : -1 });
                    if (!found) {
                        say('No active parks within ' + reach(d.miles) + ' of ' + near + '. The map below shows every park.');
                        return;
                    }
                    d.parks.forEach(function (p, i) { results.appendChild(card(p, i + 1)); });
                    say((d.parks.length === 1 ? '1 park' : d.parks.length + ' parks') + ' within ' + reach(d.miles)
                        + ' of ' + near + ', nearest first.');
                })
                .catch(function () {
                    if (mine !== run) { return; }
                    busy(false);
                    say('That search did not work. Please check your connection and try again.', true);
                });
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var q = input.value.trim();
            if (q.length < 2) { say('Enter a city, region or postal code.', true); input.focus(); return; }
            search('&q=' + encodeURIComponent(q), q, 'typed');
        });

        if (locate) {
            if (!navigator.geolocation) {
                locate.hidden = true;
                var or = root.querySelector('.fdb-finder-or');
                if (or) { or.hidden = true; }
            } else {
                locate.addEventListener('click', function () {
                    busy(true);
                    say('Asking your browser for your location…');
                    navigator.geolocation.getCurrentPosition(function (pos) {
                        search('&lat=' + encodeURIComponent(pos.coords.latitude) + '&lng=' + encodeURIComponent(pos.coords.longitude), 'you', 'locate');
                    }, function () {
                        busy(false);
                        say('We could not get your location. Type a city, region or postal code instead.', true);
                        input.focus();
                    }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 600000 });
                });
            }
        }
    });
})();

// Contact form: send without leaving the page, so a refusal never loses what
// the visitor typed. Without this script the form posts normally.
document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.matches || !form.matches('[data-fd-contact]') || !window.fetch) { return; }
    e.preventDefault();
    var note = form.querySelector('[role="status"]');
    var button = form.querySelector('button');
    function say(text, bad) {
        note.textContent = text;
        note.classList.toggle('fdb-is-error', !!bad);
    }
    button.disabled = true;
    say('Sending…');
    fetch(form.getAttribute('action'), {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body: new URLSearchParams(new FormData(form))
    }).then(function (r) { return r.json(); }).then(function (res) {
        button.disabled = false;
        if (res.ok) { form.reset(); }
        say(res.ok ? 'Sent. The officers will reply by email.' : res.error, !res.ok);
    }).catch(function () {
        button.disabled = false;
        say('Your message could not be sent. Check your connection and try again.', true);
    });
});
