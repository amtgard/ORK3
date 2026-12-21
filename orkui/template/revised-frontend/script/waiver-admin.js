/* Digital waivers admin UI (kingdom Digital Waivers panel, Expire Waivers tool, printable waiver QR).
 *
 * Loaded after revised.js by _waiver_admin_assets.tpl, on the Kingdom and Park profile pages.
 * Reads window.WvAdminConfig = {uir, scope:'kingdom'|'park', scopeId, kingdomId, scopeName, canConfig, parks}.
 * Never shows native dialogs; secrets are write-only (the server only ever sends a mask). All server text is
 * rendered with textContent. */
(function () {
    'use strict';
    var cfg = window.WvAdminConfig;
    if (!cfg) return;

    // ── helpers ─────────────────────────────────────────────
    function $(id) { return document.getElementById(id); }

    function el(tag, attrs, kids) {
        var n = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            if (k === 'text') n.textContent = attrs[k];
            else if (k === 'class') n.className = attrs[k];
            else n.setAttribute(k, attrs[k]);
        });
        (kids || []).forEach(function (c) { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return n;
    }

    function clear(n) { while (n && n.firstChild) n.removeChild(n.firstChild); }

    function show(n, on) { if (n) n.style.display = on ? '' : 'none'; }

    function feedback(id, msg, ok) {
        var f = $(id);
        if (!f) return;
        f.textContent = msg;
        f.className = 'kn-admin-feedback ' + (ok ? 'kn-admin-ok' : 'kn-admin-err');
        f.style.display = '';
        clearTimeout(f._t);
        if (ok) f._t = setTimeout(function () { f.style.display = 'none'; }, 6000);
    }

    function encode(data) {
        var p = new URLSearchParams();
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (Array.isArray(v)) v.forEach(function (x) { p.append(k + '[]', x); });
            else if (v !== null && typeof v === 'object') Object.keys(v).forEach(function (s) { p.append(k + '[' + s + ']', v[s]); });
            else p.append(k, v);
        });
        return p.toString();
    }

    function request(method, url, data) {
        var opts = { method: method, credentials: 'same-origin', headers: {} };
        if (method === 'POST') {
            opts.headers['Content-Type'] = 'application/x-www-form-urlencoded; charset=UTF-8';
            opts.body = encode(data);
        }
        return fetch(url, opts).then(function (r) { return r.json(); }).then(function (r) {
            if (r && r.status === 5) r.error = r.error || 'Please sign in again.';
            return r;
        }).catch(function () { return { status: 1, error: 'Request failed. Please try again.' }; });
    }

    function confirmDo(message, onOk, title) {
        if (typeof window.knConfirm === 'function' && $('kn-confirm-overlay')) window.knConfirm(message, onOk, title);
        else onOk();   // no confirm dialog on this page; callers only reach here from pages that have one
    }

    function openOverlay(id) { var o = $(id); if (o) { o.classList.add('wv-open'); document.body.style.overflow = 'hidden'; } }
    function closeOverlay(id) { var o = $(id); if (o) { o.classList.remove('wv-open'); document.body.style.overflow = ''; } }

    function fmtDate(s) { return s ? String(s).slice(0, 10) : ''; }

    var WAIVER_AJAX = cfg.uir + 'WaiverAjax/kingdom/' + cfg.kingdomId + '/';

    // ══ Expire Waivers tool ══════════════════════════════════
    var expire = { previewed: null, busy: false };

    function expireBase() {
        return cfg.uir + (cfg.scope === 'park' ? 'ParkAjax/park/' : 'KingdomAjax/kingdom/') + cfg.scopeId + '/';
    }

    function expireFeedbackId() { return cfg.scope === 'park' ? 'pk-admin-ops-feedback' : 'kn-admin-ops-feedback'; }

    function expireFields() {
        var d = {
            SigninBefore: $('wv-signin-before').value || '',
            IncludeNeverSignedIn: $('wv-never-signed').checked ? 1 : 0,
            SignedBefore: $('wv-signed-before').value || '',
            IncludeLegacyUnsigned: $('wv-legacy').checked ? 1 : 0,
            Notify: $('wv-notify').checked ? 1 : 0
        };
        if (cfg.scope === 'kingdom') {
            d.ParkIds = Array.prototype.map.call(document.querySelectorAll('#wv-park-list input:checked'), function (c) { return c.value; });
        }
        return d;
    }

    function invalidatePreview() {
        expire.previewed = null;
        $('wv-expire-go').disabled = true;
        $('wv-expire-go').lastChild.textContent = ' Expire waivers';
        show($('wv-preview-result'), false);
    }

    function buildParkList() {
        var list = $('wv-park-list');
        if (!list) return;
        clear(list);
        (cfg.parks || []).forEach(function (p) {
            var cb = el('input', { type: 'checkbox', value: String(p.ParkId), checked: 'checked' });
            cb.checked = true;
            cb.addEventListener('change', invalidatePreview);
            list.appendChild(el('label', {}, [cb, el('span', { text: p.Name })]));
        });
    }

    function setAllParks(on) {
        Array.prototype.forEach.call(document.querySelectorAll('#wv-park-list input'), function (c) { c.checked = on; });
        invalidatePreview();
    }

    function openExpire() {
        invalidatePreview();
        show($('wv-expire-feedback'), false);
        var today = new Date();
        var iso = today.getFullYear() + '-' + ('0' + (today.getMonth() + 1)).slice(-2) + '-' + ('0' + today.getDate()).slice(-2);
        $('wv-signin-before').max = iso;
        $('wv-signed-before').max = iso;
        openOverlay('wv-expire-overlay');
    }

    function renderPreview(r) {
        var n = r.count || 0;
        $('wv-preview-count').textContent = n === 0 ? 'No waivers match these filters.'
            : n + ' waiver' + (n === 1 ? '' : 's') + ' will expire.';
        var tb = $('wv-preview-tbody');
        clear(tb);
        (r.sample || []).forEach(function (s) {
            tb.appendChild(el('tr', {}, [
                el('td', { text: s.Persona }), el('td', { text: s.ParkName }),
                el('td', { text: s.LastSignIn ? fmtDate(s.LastSignIn) : 'never' }),
                el('td', { text: s.SignedAt ? fmtDate(s.SignedAt) : 'legacy (no date)' }),
                el('td', { text: s.Source })
            ]));
        });
        show($('wv-preview-table'), (r.sample || []).length > 0);
        var more = n - (r.sample || []).length;
        $('wv-preview-more').textContent = more > 0 ? 'and ' + more + ' more.' : '';
        show($('wv-preview-result'), true);
    }

    function doPreview() {
        if (expire.busy) return;
        expire.busy = true;
        $('wv-preview-btn').disabled = true;
        show($('wv-expire-feedback'), false);
        request('POST', expireBase() + 'expirewaiverspreview', expireFields()).then(function (r) {
            expire.busy = false;
            $('wv-preview-btn').disabled = false;
            if (!r || r.status !== 0) {
                invalidatePreview();
                feedback('wv-expire-feedback', (r && r.error) || 'Preview failed.', false);
                return;
            }
            expire.previewed = r.count;
            renderPreview(r);
            var go = $('wv-expire-go');
            go.disabled = !(r.count > 0);
            go.lastChild.textContent = ' Expire ' + r.count + ' waiver' + (r.count === 1 ? '' : 's');
        });
    }

    function doExpire() {
        if (expire.previewed === null || expire.busy) return;
        var n = expire.previewed;
        confirmDo('Expire ' + n + ' waiver' + (n === 1 ? '' : 's') + '? Those players will be asked to sign again. This cannot be undone.', function () {
            expire.busy = true;
            $('wv-expire-go').disabled = true;
            var d = expireFields();
            d.ExpectedCount = n;
            request('POST', expireBase() + 'expirewaivers', d).then(function (r) {
                expire.busy = false;
                if (r && r.status === 0) {
                    closeOverlay('wv-expire-overlay');
                    feedback(expireFeedbackId(), r.message || 'Waivers expired.', true);
                    if (cfg.scope === 'kingdom' && roster.loaded) loadRoster();
                } else {
                    // Selection changed (or any failure): the old preview no longer applies.
                    invalidatePreview();
                    feedback('wv-expire-feedback', (r && r.error) || 'Expire failed.', false);
                }
            });
        }, 'Expire Waivers');
    }

    function wireExpire() {
        var btn = $(cfg.scope === 'park' ? 'pk-admin-reset-waivers-btn' : 'kn-admin-reset-waivers-btn');
        if (btn) btn.addEventListener('click', openExpire);
        if (cfg.scope === 'kingdom') {
            buildParkList();
            $('wv-park-all').addEventListener('click', function () { setAllParks(true); });
            $('wv-park-none').addEventListener('click', function () { setAllParks(false); });
        }
        ['wv-signin-before', 'wv-never-signed', 'wv-signed-before', 'wv-legacy', 'wv-notify'].forEach(function (id) {
            $(id).addEventListener('change', invalidatePreview);
            $(id).addEventListener('input', invalidatePreview);
        });
        $('wv-preview-btn').addEventListener('click', doPreview);
        $('wv-expire-go').addEventListener('click', doExpire);
        $('wv-expire-close').addEventListener('click', function () { closeOverlay('wv-expire-overlay'); });
        $('wv-expire-cancel').addEventListener('click', function () { closeOverlay('wv-expire-overlay'); });
        $('wv-expire-overlay').addEventListener('click', function (e) { if (e.target === this) closeOverlay('wv-expire-overlay'); });
    }

    // ══ Printable QR ═════════════════════════════════════════
    function openQr(kind, id, name) {
        var img = $('wv-qr-img');
        show($('wv-qr-error'), false);
        img.style.display = 'none';
        img.removeAttribute('src');
        $('wv-qr-print').disabled = true;
        $('wv-qr-name').textContent = name || '';
        $('wv-qr-caption').textContent = 'Loading…';
        openOverlay('wv-qr-overlay');
        request('GET', cfg.uir + 'QR/waiver/' + kind + '/' + id).then(function (r) {
            if (!r || r.status !== 0) {
                $('wv-qr-caption').textContent = '';
                var e = $('wv-qr-error');
                e.textContent = (r && r.error) || 'Could not create the QR code.';
                show(e, true);
                return;
            }
            img.src = 'data:image/png;base64,' + r.data;
            img.style.display = '';
            $('wv-qr-caption').textContent = 'Scan to sign the waiver for ' + (name || 'this group') + '.';
            $('wv-qr-print').disabled = false;
        });
    }

    function wireQr() {
        $('wv-qr-close').addEventListener('click', function () { closeOverlay('wv-qr-overlay'); });
        $('wv-qr-done').addEventListener('click', function () { closeOverlay('wv-qr-overlay'); });
        $('wv-qr-overlay').addEventListener('click', function (e) { if (e.target === this) closeOverlay('wv-qr-overlay'); });
        $('wv-qr-print').addEventListener('click', function () {
            document.body.classList.add('wv-printing');
            var done = function () { document.body.classList.remove('wv-printing'); window.removeEventListener('afterprint', done); };
            window.addEventListener('afterprint', done);
            window.print();
        });
        var pkBtn = $('pk-admin-waiver-qr-btn');
        if (pkBtn) pkBtn.addEventListener('click', function () { openQr('park', cfg.scopeId, cfg.scopeName); });
        var knBtn = $('wv-qr-btn');
        if (knBtn) knBtn.addEventListener('click', function () { openQr('kingdom', cfg.kingdomId, cfg.scopeName); });
    }

    // ══ Kingdom config panel ═════════════════════════════════
    var st = { config: null, modes: [], loaded: false, vals: {}, templates: [], renderedMode: '' };
    var roster = { filter: 'pending', loaded: false };

    function modeDef(id) {
        for (var i = 0; i < st.modes.length; i++) if (st.modes[i].Id === id) return st.modes[i];
        return null;
    }

    function curMode() { return $('wv-mode').value; }

    function stashFormValues() {
        var m = st.renderedMode;
        if (!m) return;
        var v = st.vals[m] || (st.vals[m] = {});
        Array.prototype.forEach.call(document.querySelectorAll('#wv-mode-fields [data-key]'), function (inp) {
            var k = inp.getAttribute('data-key');
            if (inp.type === 'checkbox') v[k] = inp.checked;
            else if (inp.getAttribute('data-secret') === '1') { if (inp.value !== '') v[k] = inp.value; }
            else v[k] = inp.value;
        });
    }

    function renderStatus() {
        var c = st.config, box = $('wv-status');
        if (!c) return;
        var msg, cls = '';
        if (c.Mode === 'none') {
            msg = 'Digital waivers are off. Officers set the waiver checkbox on each player.';
        } else if (c.Mode === 'manual') {
            msg = 'Officers record signed waivers by hand.';
            cls = 'wv-ok';
        } else if (c.Ready) {
            msg = c.ProviderLabel + ' is connected.' + (c.LastSyncAt ? ' Last sync: ' + c.LastSyncAt + '.' : '');
            cls = 'wv-ok';
        } else {
            msg = c.ProviderLabel + ' is not set up yet' + (c.SecretKeyConfigured === false && c.Mode === 'smartwaiver'
                ? ' (the ORK administrator must set WAIVER_SECRET_KEY first).' : '. Fill in the settings below and save.');
            cls = 'wv-warn';
        }
        if (c.Inherited) msg += ' These settings are inherited from the parent kingdom until you save your own.';
        if (c.LastError) msg += ' Last error: ' + c.LastError + (c.LastErrorAt ? ' (' + c.LastErrorAt + ')' : '');
        box.className = 'wv-status ' + cls;
        box.textContent = msg;
    }

    function renderModeOptions() {
        var sel = $('wv-mode');
        clear(sel);
        st.modes.forEach(function (m) { sel.appendChild(el('option', { value: m.Id, text: m.Label })); });
        sel.value = st.config.Mode;
    }

    function fieldInput(f, val) {
        var key = f.Key, inp;
        if (f.Type === 'bool') {
            inp = el('input', { type: 'checkbox', 'data-key': key });
            inp.checked = (val === true || val === 1 || val === '1');
        } else if (f.Type === 'select') {
            inp = el('select', { 'data-key': key });
            (f.Options || []).forEach(function (o) { inp.appendChild(el('option', { value: o.Value, text: o.Label })); });
            inp.value = val;
        } else if (f.Type === 'textarea') {
            inp = el('textarea', { 'data-key': key, rows: '3' });
            inp.value = val == null ? '' : val;
        } else if (f.Type === 'secret') {
            var mask = (st.config.SecretMasks || {})[key];
            inp = el('input', { type: 'password', 'data-key': key, 'data-secret': '1', autocomplete: 'new-password',
                placeholder: mask ? mask + '  (leave blank to keep)' : 'Not set' });
            inp.value = '';
            if (val) inp.value = val;
        } else {
            inp = el('input', { type: f.Type === 'url' ? 'url' : 'text', 'data-key': key });
            inp.value = val == null ? '' : val;
        }
        return inp;
    }

    function renderModeFields() {
        var box = $('wv-mode-fields');
        clear(box);
        var m = curMode(), def = modeDef(m), c = st.config;
        st.renderedMode = m;
        var schema = def ? (def.Schema || []) : [];
        var saved = (c.Mode === m) ? (c.Settings || {}) : {};
        var edits = st.vals[m] || {};
        schema.forEach(function (f) {
            var val = Object.prototype.hasOwnProperty.call(edits, f.Key) ? edits[f.Key]
                : (Object.prototype.hasOwnProperty.call(saved, f.Key) ? saved[f.Key] : f.Default);
            var inp = fieldInput(f, val);
            var label = el('label', { text: f.Label + (f.Required ? ' *' : '') });
            if (f.Type === 'secret') {
                var isSet = !!((c.SecretMasks || {})[f.Key]) && c.Mode === m;
                label.appendChild(el('span', { class: 'wv-badge ' + (isSet ? 'wv-badge-set' : 'wv-badge-unset'), text: isSet ? 'set' : 'not set' }));
            }
            var wrap = el('div', { class: 'kn-admin-field' });
            if (f.Type === 'bool') {
                wrap.appendChild(el('label', { class: 'wv-inline' }, [inp, f.Label]));
            } else {
                wrap.appendChild(label);
                wrap.appendChild(inp);
            }
            if (f.Help) wrap.appendChild(el('div', { class: 'wv-help', text: f.Help }));
            if (f.Key === 'template_id') {
                wrap.appendChild(el('select', { id: 'wv-template-pick', 'aria-label': 'Pick a template', style: 'display:none;margin-top:6px' }));
            }
            box.appendChild(wrap);
        });
        fillTemplatePick();
        var urlInp = box.querySelector('[data-key="url_template"]');
        if (urlInp) {
            var timer;
            urlInp.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(previewLink, 500); });
            previewLink();
        } else {
            show($('wv-link-preview'), false);
        }
        show($('wv-test-btn'), m === 'link' || m === 'smartwaiver');
        renderWebhook();
    }

    function fillTemplatePick() {
        var pick = $('wv-template-pick');
        if (!pick || !st.templates.length) return;
        clear(pick);
        pick.appendChild(el('option', { value: '', text: 'Choose a template…' }));
        st.templates.forEach(function (t) { pick.appendChild(el('option', { value: t.Id, text: t.Title + ' (' + t.Id + ')' })); });
        show(pick, true);
        pick.onchange = function () {
            var inp = document.querySelector('#wv-mode-fields [data-key="template_id"]');
            if (inp && pick.value) inp.value = pick.value;
        };
    }

    function previewLink() {
        var inp = document.querySelector('#wv-mode-fields [data-key="url_template"]');
        var box = $('wv-link-preview');
        if (!inp || !inp.value.trim()) { show(box, false); return; }
        request('POST', WAIVER_AJAX + 'preview', { UrlTemplate: inp.value }).then(function (r) {
            if (r && r.status === 0) { box.className = 'wv-note wv-ok'; box.textContent = 'Example link (for you): ' + r.url; }
            else { box.className = 'wv-note wv-err'; box.textContent = (r && r.error) || 'Could not preview the link.'; }
            show(box, true);
        });
    }

    function renderWebhook() {
        var c = st.config, row = $('wv-webhook-row');
        var on = curMode() === 'smartwaiver' && c.Mode === 'smartwaiver' && c.WebhookUrl;
        show(row, !!on);
        if (on) {
            $('wv-webhook-url').value = c.WebhookUrl;
            $('wv-done-url').textContent = cfg.uir + 'Waiver/done';
        }
    }

    function renderExpiry() {
        var c = st.config;
        if (c.ExpireDays === null || c.ExpireDays === undefined) {
            $('wv-expire-never-opt').checked = true;
        } else {
            $('wv-expire-days-opt').checked = true;
            $('wv-expire-days').value = c.ExpireDays;
        }
        $('wv-expire-days').disabled = $('wv-expire-never-opt').checked;
        $('wv-warn-days').value = c.WarnDays;
        $('wv-park-move').value = c.ParkMovePolicy;
        $('wv-instructions').value = c.Instructions || '';
    }

    function renderCounts(counts) {
        Array.prototype.forEach.call(document.querySelectorAll('#wv-roster-pills .wv-count'), function (s) {
            var k = s.getAttribute('data-count');
            s.textContent = counts && counts[k] !== undefined ? String(counts[k]) : '';
        });
    }

    function applyConfig(config) {
        st.config = config;
        st.vals = {};
        renderModeOptions();
        renderStatus();
        renderExpiry();
        renderModeFields();
        show($('wv-roster-section'), config.Mode !== 'none');
    }

    function loadConfig() {
        request('GET', WAIVER_AJAX + 'config').then(function (r) {
            if (!r || r.status !== 0) {
                $('wv-status').className = 'wv-status wv-warn';
                $('wv-status').textContent = (r && r.error) || 'Could not load the waiver settings.';
                return;
            }
            st.loaded = true;
            st.modes = r.modes || [];
            applyConfig(r.config);
            renderCounts(r.counts);
            if (r.config.Mode !== 'none') { loadPending(); loadRoster(); }
        });
    }

    function collect() {
        stashFormValues();
        var m = curMode(), v = st.vals[m] || {}, d = { Mode: m, Settings: {} };
        d.ExpireDays = $('wv-expire-never-opt').checked ? '' : $('wv-expire-days').value;
        d.WarnDays = $('wv-warn-days').value;
        d.ParkMovePolicy = $('wv-park-move').value;
        d.Instructions = $('wv-instructions').value;
        Object.keys(v).forEach(function (k) {
            var val = v[k];
            d.Settings[k] = (val === true) ? '1' : (val === false ? '0' : val);
        });
        return d;
    }

    function doSave() {
        var d = collect();
        var was = st.config.Mode;
        var go = function () {
            var b = $('wv-save-btn'); b.disabled = true;
            request('POST', WAIVER_AJAX + 'saveconfig', d).then(function (r) {
                b.disabled = false;
                if (!r || r.status !== 0) { feedback('wv-feedback', (r && r.error) || 'Could not save.', false); return; }
                applyConfig(r.config);
                var msg = 'Waiver settings saved.';
                if (r.legacyDated > 0) {
                    var days = r.config.ExpireDays;
                    var when = '';
                    if (days) { var t = new Date(); t.setDate(t.getDate() + days); when = ' and now expire on ' + t.toLocaleDateString(); }
                    msg = r.legacyDated + ' existing waiver' + (r.legacyDated === 1 ? ' was' : 's were') + ' dated from today' + when + '. ' + msg;
                }
                feedback('wv-feedback', msg, true);
                show($('wv-test-result'), false);
                if (r.config.Mode !== 'none') { loadPending(); loadRoster(); }
            });
        };
        if ((was === 'link' || was === 'smartwaiver') && d.Mode === 'none') {
            confirmDo('Turn off digital waivers? Players will no longer be able to sign online. Waivers already on file stay as they are.', go, 'Turn off waivers');
        } else {
            go();
        }
    }

    function doTest() {
        var d = collect(), b = $('wv-test-btn'), out = $('wv-test-result');
        b.disabled = true;
        request('POST', WAIVER_AJAX + 'test', d).then(function (r) {
            b.disabled = false;
            clear(out);
            if (!r || r.status !== 0) {
                out.className = 'wv-note wv-err'; out.textContent = (r && r.error) || 'Test failed.'; show(out, true); return;
            }
            out.className = 'wv-note ' + (r.ok ? 'wv-ok' : 'wv-err');
            out.appendChild(document.createTextNode(r.message || (r.ok ? 'Connected.' : 'The connection failed.')));
            (r.warnings || []).forEach(function (w) { out.appendChild(el('div', { text: '⚠ ' + w })); });
            show(out, true);
            if ((r.templates || []).length) { st.templates = r.templates; fillTemplatePick(); }
        });
    }

    function copyWebhook() {
        var inp = $('wv-webhook-url');
        var ok = function () { feedback('wv-feedback', 'Webhook URL copied.', true); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(inp.value).then(ok, function () { inp.select(); });
        } else { inp.select(); }
    }

    function rotateWebhook() {
        confirmDo('Rotate the webhook URL? The old webhook URL stops working immediately.', function () {
            request('POST', WAIVER_AJAX + 'rotatewebhook', {}).then(function (r) {
                if (r && r.status === 0) {
                    st.config.WebhookUrl = r.webhookUrl;
                    renderWebhook();
                    feedback('wv-feedback', 'New webhook URL created. Paste it into SmartWaiver.', true);
                } else feedback('wv-feedback', (r && r.error) || 'Could not rotate.', false);
            });
        }, 'Rotate webhook');
    }

    function refreshAll() { loadPending(); loadRoster(); request('GET', WAIVER_AJAX + 'config').then(function (r) { if (r && r.status === 0) renderCounts(r.counts); }); }

    function loadPending() {
        request('GET', WAIVER_AJAX + 'pending').then(function (r) {
            var tb = $('wv-pending-tbody');
            clear(tb);
            if (!r || r.status !== 0) { return; }
            var rows = r.rows || [];
            show($('wv-pending-empty'), rows.length === 0);
            rows.forEach(function (w) {
                var actions = el('td');
                var approve = el('button', { type: 'button', class: 'wv-mini-btn wv-approve', text: 'Approve' });
                var reject = el('button', { type: 'button', class: 'wv-mini-btn wv-reject', text: 'Reject' });
                actions.appendChild(approve);
                actions.appendChild(reject);
                var reasonRow = null;
                approve.addEventListener('click', function () {
                    approve.disabled = true;
                    request('POST', cfg.uir + 'WaiverAjax/waiver/' + w.WaiverId + '/approve', {}).then(function (x) {
                        if (x && x.status === 0) refreshAll();
                        else { approve.disabled = false; feedback('wv-feedback', (x && x.error) || 'Could not approve.', false); }
                    });
                });
                reject.addEventListener('click', function () {
                    if (reasonRow) return;
                    var inp = el('input', { type: 'text', maxlength: '200', placeholder: 'Reason (optional)', 'aria-label': 'Reject reason' });
                    var send = el('button', { type: 'button', class: 'wv-mini-btn wv-reject', text: 'Send' });
                    reasonRow = el('div', { class: 'wv-reject-row' }, [inp, send]);
                    actions.appendChild(reasonRow);
                    inp.focus();
                    send.addEventListener('click', function () {
                        send.disabled = true;
                        request('POST', cfg.uir + 'WaiverAjax/waiver/' + w.WaiverId + '/reject', { Reason: inp.value }).then(function (x) {
                            if (x && x.status === 0) refreshAll();
                            else { send.disabled = false; feedback('wv-feedback', (x && x.error) || 'Could not reject.', false); }
                        });
                    });
                });
                var who = el('a', { href: cfg.uir + 'Player/profile/' + w.MundaneId, text: w.Persona });
                tb.appendChild(el('tr', {}, [el('td', {}, [who]), el('td', { text: w.ParkName }), el('td', { text: w.Source }),
                    el('td', { text: fmtDate(w.CreatedAt) }), actions]));
            });
        });
    }

    function loadRoster() {
        roster.loaded = true;
        var park = $('wv-roster-park').value || '0';
        request('GET', WAIVER_AJAX + 'roster&filter=' + encodeURIComponent(roster.filter) + '&park_id=' + encodeURIComponent(park)).then(function (r) {
            var tb = $('wv-roster-tbody');
            clear(tb);
            if (!r || r.status !== 0) { show($('wv-roster-empty'), false); return; }
            var rows = r.rows || [];
            show($('wv-roster-empty'), rows.length === 0);
            rows.forEach(function (p) {
                tb.appendChild(el('tr', {}, [
                    el('td', {}, [el('a', { href: cfg.uir + 'Player/profile/' + p.MundaneId, text: p.Persona })]),
                    el('td', { text: p.ParkName }), el('td', { text: p.ExpiresOn ? fmtDate(p.ExpiresOn) : '—' }), el('td', { text: p.Source })
                ]));
            });
        });
    }

    function wirePanel() {
        var hdr = $('wv-hdr');
        if (!hdr) return;
        hdr.addEventListener('click', function () {
            var body = $('wv-body'), open = body.style.display !== 'none';
            body.style.display = open ? 'none' : '';
            $('wv-chev').classList.toggle('kn-admin-chevron-open', !open);
            hdr.setAttribute('aria-expanded', String(!open));
            if (!open && !st.loaded) loadConfig();
        });
        var park = $('wv-roster-park');
        (cfg.parks || []).forEach(function (p) { park.appendChild(el('option', { value: String(p.ParkId), text: p.Name })); });
        park.addEventListener('change', loadRoster);
        Array.prototype.forEach.call(document.querySelectorAll('#wv-roster-pills .wv-pill'), function (b) {
            b.addEventListener('click', function () {
                roster.filter = b.getAttribute('data-filter');
                Array.prototype.forEach.call(document.querySelectorAll('#wv-roster-pills .wv-pill'), function (x) { x.classList.toggle('wv-pill-on', x === b); });
                loadRoster();
            });
        });
        $('wv-mode').addEventListener('change', function () {
            stashFormValues();   // keep edits of the mode being left (st.renderedMode); the new mode's fields come from its schema
            renderModeFields();
        });
        $('wv-expire-days-opt').addEventListener('change', function () { $('wv-expire-days').disabled = false; });
        $('wv-expire-never-opt').addEventListener('change', function () { $('wv-expire-days').disabled = true; });
        $('wv-save-btn').addEventListener('click', doSave);
        $('wv-test-btn').addEventListener('click', doTest);
        $('wv-webhook-copy').addEventListener('click', copyWebhook);
        $('wv-webhook-rotate').addEventListener('click', rotateWebhook);
    }

    // ── init ────────────────────────────────────────────────
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var c = $('kn-confirm-overlay');
        if (c && c.classList.contains('kn-open')) return;
        ['wv-qr-overlay', 'wv-expire-overlay'].forEach(function (id) { var o = $(id); if (o && o.classList.contains('wv-open')) closeOverlay(id); });
    });

    function init() {
        if ($('wv-expire-overlay')) wireExpire();
        if ($('wv-qr-overlay')) wireQr();
        if (cfg.scope === 'kingdom' && $('wv-panel')) wirePanel();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
