/*
 * ImpBrandUi: small DOM helpers every Marketing module shares for the brand
 * (brand-design §7.3). Loaded by the header's quick-panel partial on every
 * gated page and by the public brand page.
 *
 *   ImpBrandUi.current()                 -> window.ImpBrand || null
 *   ImpBrandUi.copy(text, spoken)        -> Promise; writes the clipboard and says `spoken`
 *                                           ("Copied #5E2D79") in the one polite live region it owns.
 *                                           Rejects (after saying so) when the browser refuses.
 *   ImpBrandUi.swatch(color, opts)       -> <button class="imp-bsw">: the true hex, a 1px token border,
 *                                           44px, data-tip; a tap copies '#RRGGBB'.
 *                                           color: '#5e2d79' or {hex, label}; opts {label, tip, onCopy(promise)}
 *   ImpBrandUi.loadFont(key, fontsUrl)   -> Promise<cssFamily>; resolves 'Open Sans' on failure
 *   ImpBrandUi.watch({scope, onChange})  -> stop(). On window focus, at most once a minute, posts
 *                                           ImpBrandAjax/get {scope, etag}; on a new brand calls onChange(brand)
 *   ImpBrandUi.changedBar(host, onApply) -> the bar "Your group's brand was updated. Apply it?" [Apply] [Not now]
 *   ImpBrandUi.captionHelper(host, opts) -> "Add our hashtags" and "Tag {nearest ancestor} too" buttons;
 *                                           opts {brand, platform:'instagram', getText(), setText(text)}.
 *                                           Adds only what is missing, on a new line. Returns {el, update(opts)}.
 *
 * Never uses `title` (tooltips are data-tip) and never a native dialog.
 * Depends on ImpBrandCore (hashtagLine, alsoTagLine) and, for watch, ImpApi;
 * both are read at call time.
 */
(function (root) {
    'use strict';

    if (root.ImpBrandUi) return;

    var doc = root.document;
    var WATCH_GAP_MS = 60 * 1000;
    var COPY_FAILED = "Couldn't copy. Select the text and copy it yourself.";

    function core() { return root.ImpBrandCore || null; }

    function current() { return root.ImpBrand || null; }

    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }

    // ---- copy, with one polite live region ----

    var live = null;
    function liveRegion() {
        if (live && doc.body.contains(live)) return live;
        live = el('div', 'rp-sr-only');
        live.id = 'imp-brand-live';
        live.setAttribute('role', 'status');
        live.setAttribute('aria-live', 'polite');
        live.setAttribute('aria-atomic', 'true');
        doc.body.appendChild(live);
        return live;
    }

    var sayTimer = 0;
    function say(message) {
        var r = liveRegion();
        // Clear first so the same words twice in a row are read twice.
        r.textContent = '';
        clearTimeout(sayTimer);
        sayTimer = setTimeout(function () { r.textContent = String(message || ''); }, 60);
    }

    function legacyCopy(text) {
        var ta = el('textarea', 'rp-sr-only');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.setAttribute('aria-hidden', 'true');
        var active = doc.activeElement;
        doc.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = doc.execCommand('copy'); } catch (e) { ok = false; }
        doc.body.removeChild(ta);
        if (active && typeof active.focus === 'function') active.focus();
        return ok;
    }

    function copy(text, spoken) {
        var t = String(text == null ? '' : text);
        var done = function () { say(spoken || 'Copied.'); return true; };
        var fail = function () {
            if (legacyCopy(t)) return done();
            say(COPY_FAILED);
            throw new Error(COPY_FAILED);
        };
        var nav = root.navigator;
        if (nav && nav.clipboard && typeof nav.clipboard.writeText === 'function' && root.isSecureContext !== false) {
            return nav.clipboard.writeText(t).then(done, fail);
        }
        return new Promise(function (resolve) { resolve(fail()); });
    }

    // ---- swatch ----

    function hexOf(color) {
        var h = String((color && typeof color === 'object' ? color.hex : color) || '').trim().toLowerCase();
        if (/^[0-9a-f]{6}$/.test(h)) h = '#' + h;
        return /^#[0-9a-f]{6}$/.test(h) ? h : '';
    }

    function swatch(color, opts) {
        var o = opts || {};
        var hex = hexOf(color);
        var HEX = hex.toUpperCase();
        var name = o.label || (color && typeof color === 'object' && color.label) || HEX;
        var b = el('button', 'imp-bsw');
        b.type = 'button';
        if (hex) b.style.backgroundColor = hex;
        else b.disabled = true;
        b.setAttribute('data-hex', HEX);
        b.setAttribute('data-tip', o.tip || (name.indexOf(HEX) === -1 ? name + ' (' + HEX + ')' : name) + '. Tap to copy.');
        b.setAttribute('aria-label', 'Copy ' + (name.indexOf(HEX) === -1 ? name + ' ' + HEX : name));
        b.addEventListener('click', function () {
            if (!hex) return;
            var p = copy(HEX, 'Copied ' + HEX);
            b.classList.add('is-copied');
            setTimeout(function () { b.classList.remove('is-copied'); }, 1200);
            if (typeof o.onCopy === 'function') o.onCopy(p, HEX);
            p.catch(function () { /* already said */ });
        });
        return b;
    }

    // ---- fonts ----

    function loadFont(key, fontsUrl) {
        var F = root.ImpFonts;
        if (!F || typeof F.load !== 'function') return Promise.resolve('Open Sans');
        if (fontsUrl && typeof F.configure === 'function') F.configure({ fontsUrl: String(fontsUrl) });
        var face = F.byKey(key);
        return F.load(face.key).then(function () {
            return F.state(face.key) === 'failed' ? 'Open Sans' : face.family;
        }, function () { return 'Open Sans'; });
    }

    // ---- brand-changed watcher (S2) ----

    function watch(opts) {
        var o = opts || {};
        var b = current();
        var scope = String(o.scope || (b && b.scope && b.scope.token) || '');
        var seen = (b && b.etag) || '';
        var last = Date.now();   // the page's brand was resolved as it opened
        var busy = false;
        var stopped = false;

        function check() {
            if (stopped || busy || !scope) return;
            if (doc.hidden) return;
            if (Date.now() - last < WATCH_GAP_MS) return;
            var api = root.ImpApi;
            if (!api || typeof api.post !== 'function') return;
            busy = true;
            last = Date.now();
            api.post('ImpBrandAjax/get', { scope: scope, etag: seen }).then(function (r) {
                busy = false;
                if (stopped || !r) return;
                var nb = r.brand;
                if (!nb || typeof nb !== 'object') return;            // {changed:false, etag}
                if (r.changed === false || (nb.etag && nb.etag === seen)) return;
                seen = nb.etag || seen;
                if (typeof o.onChange === 'function') o.onChange(nb);
            }, function () { busy = false; /* offline or signed out: try again on a later focus */ });
        }

        root.addEventListener('focus', check);
        return function stop() {
            stopped = true;
            root.removeEventListener('focus', check);
        };
    }

    function changedBar(host, onApply) {
        if (!host) return null;
        var old = host.querySelector('.imp-bchanged');
        if (old) old.parentNode.removeChild(old);
        var bar = el('div', 'imp-bchanged');
        bar.setAttribute('role', 'status');
        var icon = el('i', 'fas fa-palette');
        icon.setAttribute('aria-hidden', 'true');
        bar.appendChild(icon);
        bar.appendChild(el('span', 'imp-bchanged-text', "Your group's brand was updated. Apply it?"));
        var apply = el('button', 'imp-btn imp-btn-primary', 'Apply');
        apply.type = 'button';
        var later = el('button', 'imp-btn imp-btn-secondary', 'Not now');
        later.type = 'button';
        function close() { if (bar.parentNode) bar.parentNode.removeChild(bar); }
        apply.addEventListener('click', function () {
            close();
            if (typeof onApply === 'function') onApply();
        });
        later.addEventListener('click', close);
        var actions = el('span', 'imp-bchanged-actions');
        actions.appendChild(apply);
        actions.appendChild(later);
        bar.appendChild(actions);
        host.appendChild(bar);
        return { el: bar, close: close };
    }

    // ---- caption helper (S5) ----

    function hasToken(text, token) {
        var esc = token.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        return new RegExp('(^|[^A-Za-z0-9_])' + esc + '(?![A-Za-z0-9_])', 'i').test(text);
    }

    /** -> the tokens of `line` (space-separated) not already in `text`, case-insensitive. */
    function missingTokens(line, text) {
        var s = String(text == null ? '' : text);
        return String(line || '').split(/\s+/).filter(function (t) { return t && !hasToken(s, t); });
    }

    function appendLine(text, add) {
        var t = String(text == null ? '' : text).replace(/\s+$/, '');
        return t ? t + '\n' + add : add;
    }

    function nearestAncestorName(brand, platform) {
        var rows = (brand && brand.words && Array.isArray(brand.words.alsoTag)) ? brand.words.alsoTag : [];
        for (var i = 0; i < rows.length; i++) {
            if (rows[i] && rows[i].platform === platform) {
                var name = brand.sources && brand.sources[rows[i].from];
                if (name) return name;
            }
        }
        return '';
    }

    function captionHelper(host, opts) {
        if (!host) return null;
        var o = {};
        var wrap = el('div', 'imp-bcap');
        var tagsBtn = el('button', 'imp-btn imp-btn-secondary imp-bcap-btn');
        tagsBtn.type = 'button';
        var alsoBtn = el('button', 'imp-btn imp-btn-secondary imp-bcap-btn');
        alsoBtn.type = 'button';
        wrap.appendChild(tagsBtn);
        wrap.appendChild(alsoBtn);
        host.appendChild(wrap);

        function label(btn, icon, text) {
            btn.textContent = '';
            var i = el('i', 'fas ' + icon);
            i.setAttribute('aria-hidden', 'true');
            btn.appendChild(i);
            btn.appendChild(el('span', '', text));
        }

        function lines() {
            var C = core();
            var brand = o.brand || current();
            if (!C || !brand) return { tags: '', also: '', name: '' };
            var platform = o.platform || 'instagram';
            return {
                tags: C.hashtagLine(brand),
                also: platform === 'website' ? '' : C.alsoTagLine(brand, platform),
                name: nearestAncestorName(brand, platform)
            };
        }

        function add(line, doneMsg, noneMsg) {
            var text = typeof o.getText === 'function' ? String(o.getText() || '') : '';
            var miss = missingTokens(line, text);
            if (!miss.length) { say(noneMsg); return; }
            if (typeof o.setText === 'function') o.setText(appendLine(text, miss.join(' ')));
            say(doneMsg);
        }

        tagsBtn.addEventListener('click', function () {
            add(lines().tags, 'Added your hashtags.', 'Your hashtags are already in.');
        });
        alsoBtn.addEventListener('click', function () {
            var l = lines();
            add(l.also, 'Added ' + l.also + '.', 'They are already tagged.');
        });

        function update(next) {
            var n = next || {};
            ['brand', 'platform', 'getText', 'setText'].forEach(function (k) { if (k in n) o[k] = n[k]; });
            var l = lines();
            label(tagsBtn, 'fa-hashtag', 'Add our hashtags');
            tagsBtn.hidden = !l.tags;
            label(alsoBtn, 'fa-at', l.name ? 'Tag ' + l.name + ' too' : 'Tag our wider group too');
            alsoBtn.hidden = !l.also;
            wrap.hidden = !l.tags && !l.also;
        }
        update(opts);
        return { el: wrap, update: update };
    }

    root.ImpBrandUi = {
        current: current,
        copy: copy,
        say: say,
        swatch: swatch,
        loadFont: loadFont,
        watch: watch,
        changedBar: changedBar,
        captionHelper: captionHelper
    };
})(window);
