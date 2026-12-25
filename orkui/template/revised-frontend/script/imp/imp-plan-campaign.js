/*
 * Planner campaigns (ImpPlan_campaigns.tpl and ImpPlan_campaign.tpl; spec
 * PL-M9; planner-design §8.1).
 *
 * Two parts in one file:
 *
 * 1. ImpPlanCampaignCore (pure; module.exports under node, pinned in
 *    tests/js/imp-plan-channels.test.js):
 *      countsLine(counts) -> '12 planned · 7 posted · 1 skipped'
 *      swatches(brand, defaults, current) -> [{hex, label, brand}]
 *          the brand's palette first (ImpBrandCore's order and words when it
 *          is loaded), then the defaults, no duplicates; the current color is
 *          always offered. Campaign colors are the only user-chosen colors on
 *          the Planner's pages.
 *      timelinePos(start, end, date) -> 0..100 | null   a date's place in the range
 *      hashtagsFrom(text) -> ['Tag', …]   space or comma separated, '#' optional
 *      campaignError(c) -> '' | the lib's words, checked before a request
 *
 * 2. The pages (browser only):
 *    - #impla-campaigns-root: the DataTable of campaigns and the New campaign
 *      inline form (campaignsave, then the new campaign's page);
 *    - #impla-campaign-root: the header edited in place with Save (and
 *      Ctrl/Cmd+S) and the conflict bar "… Reload their version / Keep mine";
 *      the mini-timeline and the item list drawn from the config through
 *      ImpPlanCore (status is icon + word + color); the channel icons; the
 *      retro form; Copy campaign; Delete behind an in-page confirm.
 *    Dates use Flatpickr altInput. No native dialogs.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.ImpPlanCampaignCore = factory();
    }
})(this, function () {
    'use strict';

    // Neutral defaults that read on light and dark grounds; navy is the suite default.
    var DEFAULT_COLORS = ['#14285a', '#2b6cb0', '#2f855a', '#b7791f', '#c05621', '#c53030', '#6b46c1', '#319795', '#4a5568'];
    var SPAN_MAX_DAYS = 366;   // ImpPlanCampaign::SPAN_MAX_DAYS

    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function str(v) { return v == null ? '' : String(v); }
    function num(v) { var n = +v; return isFinite(n) && n > 0 ? Math.floor(n) : 0; }

    /** Day number of a real 'YYYY-MM-DD', else null. */
    function dayNum(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(str(s).slice(0, 10));
        if (!m) return null;
        var y = +m[1], mo = +m[2], d = +m[3];
        var t = Date.UTC(y, mo - 1, d);
        var dt = new Date(t);
        if (dt.getUTCFullYear() !== y || dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) return null;
        return Math.round(t / 86400000);
    }

    function countsLine(c) {
        c = isObj(c) ? c : {};
        return num(c.Planned) + ' planned · ' + num(c.Posted) + ' posted · ' + num(c.Skipped) + ' skipped';
    }

    function normHex(h) {
        var s = str(h).trim().toLowerCase();
        return /^#[0-9a-f]{6}$/.test(s) ? s : '';
    }

    function swatches(brand, defaults, current) {
        var out = [], seen = {};
        function add(hex, label, isBrand) {
            hex = normHex(hex);
            if (!hex || seen[hex]) return;
            seen[hex] = 1;
            out.push({ hex: hex, label: label || hex.toUpperCase(), brand: isBrand });
        }
        var palette = isObj(brand) && Array.isArray(brand.palette) ? brand.palette : [];
        palette.forEach(function (p) {
            if (!isObj(p)) return;
            var hex = normHex(p.hex);
            add(hex, (p.name ? p.name + ' ' : '') + '(' + hex.toUpperCase() + ')', true);
        });
        (Array.isArray(defaults) ? defaults : []).forEach(function (h) { add(h, '', false); });
        add(current, '', false);
        return out;
    }

    function timelinePos(start, end, date) {
        var a = dayNum(start), b = dayNum(end), d = dayNum(date);
        if (a === null || b === null || d === null || b < a) return null;
        if (b === a) return 50;
        var p = (d - a) / (b - a) * 100;
        return Math.max(0, Math.min(100, Math.round(p * 100) / 100));
    }

    function hashtagsFrom(text) {
        var out = [], seen = {};
        str(text).split(/[\s,]+/).forEach(function (t) {
            t = t.replace(/^#+/, '');
            if (!t || seen[t.toLowerCase()]) return;
            seen[t.toLowerCase()] = 1;
            out.push(t);
        });
        return out;
    }

    function campaignError(c) {
        c = isObj(c) ? c : {};
        if (!str(c.Name).trim()) return 'Give the campaign a name.';
        var a = dayNum(c.StartDate), b = dayNum(c.EndDate);
        if (a === null) return 'Choose a start date.';
        if (b === null) return 'Choose an end date.';
        if (b < a) return 'The end date must be on or after the start date.';
        if (b - a > SPAN_MAX_DAYS) return 'A campaign can run for a year at most.';
        if (c.Color !== undefined && str(c.Color) !== '' && !normHex(c.Color)) return 'Choose a color.';
        return '';
    }

    return {
        DEFAULT_COLORS: DEFAULT_COLORS,
        countsLine: countsLine,
        swatches: swatches,
        timelinePos: timelinePos,
        hashtagsFrom: hashtagsFrom,
        campaignError: campaignError
    };
});

/* ===================================================================== */
/* The pages                                                             */
/* ===================================================================== */
(function (root) {
    'use strict';
    if (typeof module === 'object' && module.exports) return;   // node: the pure core only
    if (typeof document === 'undefined') return;
    var listRoot = document.getElementById('impla-campaigns-root');
    var pageRoot = document.getElementById('impla-campaign-root');
    if (!listRoot && !pageRoot) return;

    var K = root.ImpPlanCampaignCore, Api = root.ImpApi, PC = root.ImpPlanCore || null;
    var BC = root.ImpBrandCore || null, Shell = root.ImpShell || null;
    var C = root.ImpConfig || {};
    var P = C.planner || {};
    var jq = root.jQuery;
    var BRAND = root.ImpBrand && typeof root.ImpBrand === 'object' ? root.ImpBrand : null;

    function $(id) { return document.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || document).querySelectorAll(sel)); }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    var statusEl = $('impla-status'), errorEl = $('impla-error');
    function say(el, text) {
        if (!el) return;
        if (!text) { el.hidden = true; el.innerHTML = ''; return; }
        var icon = el.classList.contains('imp-msg-error') ? 'fa-circle-exclamation' : 'fa-circle-check';
        el.innerHTML = '<i class="fas ' + icon + '" aria-hidden="true"></i><span>' + esc(text) + '</span>';
        el.hidden = false;
    }
    function formError(form, text) { say(form && form.querySelector('.imp-msg-error'), text); }
    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            btn.setAttribute('data-was', btn.innerHTML);
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i><span>' + esc(label) + '</span>';
        } else {
            btn.disabled = false;
            if (btn.hasAttribute('data-was')) btn.innerHTML = btn.getAttribute('data-was');
            btn.removeAttribute('data-was');
        }
    }
    function go(url) {
        if (Shell && typeof Shell.go === 'function') Shell.go(url);
        else root.location.href = url;
    }

    if (!K || !Api) {
        say(errorEl, "This page couldn't start. Reload the page to try again.");
        return;
    }
    Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });
    var UIR = String(C.uir || '');
    var SCOPE = String(C.scope || '');

    function campaignUrl(token, id) { return UIR + 'ImpPlan/campaign/' + token + '&id=' + id; }

    function datePicker(el) {
        if (!el) return;
        if (typeof root.flatpickr !== 'function') { el.type = 'date'; return; }
        root.flatpickr(el, { altInput: true, altFormat: 'D, M j, Y', dateFormat: 'Y-m-d', allowInput: false, disableMobile: true });
        Shell.labelPicker(el);
    }

    // ---- Color swatches: the brand's palette first, then the defaults, then any color ----

    /** Builds the radio group in `box` around the hidden input `[data-field="color"]`. */
    function swatchGroup(box) {
        if (!box) return;
        var input = box.querySelector('[data-field="color"]');
        var list = box.querySelector('.impla-swatch-list');
        var custom = box.querySelector('[data-field="custom-color"]');
        if (!input || !list) return;
        var brandForSwatches = BRAND;
        if (BRAND && BC && typeof BC.brandSwatches === 'function') {
            try {
                brandForSwatches = { palette: BC.brandSwatches(BRAND).map(function (s) { return { hex: s.hex, name: String(s.label || '').replace(/\s*\(#[0-9A-F]{6}\)$/i, '') }; }) };
            } catch (e) { brandForSwatches = BRAND; }
        }
        function render() {
            var cur = String(input.value || '').toLowerCase();
            var sw = K.swatches(brandForSwatches, K.DEFAULT_COLORS, cur);
            list.innerHTML = sw.map(function (s) {
                var on = s.hex === cur;
                return '<button type="button" class="impla-swatch' + (s.brand ? ' impla-swatch-brand' : '') + '" role="radio" aria-checked="' + (on ? 'true' : 'false') + '"'
                    + ' tabindex="' + (on ? '0' : '-1') + '" data-hex="' + s.hex + '" data-tip="' + esc((s.brand ? 'Brand: ' : '') + s.label) + '"'
                    + ' aria-label="' + esc((s.brand ? 'Brand color ' : 'Color ') + s.label) + '">'
                    + '<span class="impla-swatch-chip" style="background-color: ' + s.hex + '"></span></button>';
            }).join('');
            if (custom) custom.value = cur || '#14285a';
        }
        function pick(hex) {
            input.value = hex;
            input.dispatchEvent(new Event('change', { bubbles: true }));
            render();
            var b = list.querySelector('[data-hex="' + hex + '"]');
            if (b) b.focus();
        }
        list.addEventListener('click', function (ev) {
            var b = ev.target.closest ? ev.target.closest('[data-hex]') : null;
            if (b) pick(b.getAttribute('data-hex'));
        });
        list.addEventListener('keydown', function (ev) {
            var all = qa('[data-hex]', list);
            var i = all.indexOf(document.activeElement);
            if (i === -1) return;
            var step = ev.key === 'ArrowRight' || ev.key === 'ArrowDown' ? 1 : (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp' ? -1 : 0);
            if (!step) return;
            ev.preventDefault();
            pick(all[(i + step + all.length) % all.length].getAttribute('data-hex'));
        });
        if (custom) custom.addEventListener('change', function () { pick(String(custom.value || '').toLowerCase()); });
        render();
    }

    // ===================================================================
    // The campaign list
    // ===================================================================
    if (listRoot) {
        var table = $('impla-campaigns');
        if (table && jq && jq.fn && jq.fn.DataTable) {
            try {
                jq(table).DataTable({
                    dom: 'frtip',
                    autoWidth: false,
                    pageLength: 25,
                    order: [],
                    columnDefs: [
                        { targets: 'impla-col-counts', orderable: false },
                        { targets: 'impla-col-state', searchable: true }
                    ],
                    language: {
                        search: '',
                        searchPlaceholder: 'Filter\u2026',
                        emptyTable: 'No campaigns yet.',
                        zeroRecords: 'No campaigns match.',
                        info: '_START_–_END_ of _TOTAL_',
                        infoEmpty: '',
                        infoFiltered: '(of _MAX_)'
                    }
                });
                var f = table.parentNode && table.parentNode.querySelector('.dataTables_filter input');
                if (f) f.setAttribute('aria-label', 'Filter campaigns');
            } catch (e) { /* the plain table still reads */ }
        }

        var newBtn = $('impla-new');
        var newForm = $('impla-new-form');
        var newClean = '';
        function newSnap() { return newForm ? qa('input, select', newForm).map(function (el) { return el.value; }).join('\u0001') : ''; }
        if (newForm) {
            datePicker($('impla-new-start'));
            datePicker($('impla-new-end'));
            swatchGroup(newForm.querySelector('.impla-swatches'));
            newClean = newSnap();
            if (Shell && typeof Shell.registerDirty === 'function') {
                Shell.registerDirty('new campaign', function () { return !newForm.hidden && newSnap() !== newClean; });
            }
        }
        qa('[data-act="new-campaign"]').forEach(function (b) {
            b.addEventListener('click', function () {
                if (!newForm) return;
                newForm.hidden = false;
                qa('[data-act="new-campaign"]').forEach(function (x) { x.setAttribute('aria-expanded', 'true'); });
                var name = $('impla-new-name');
                if (name) name.focus();
            });
        });
        if (newForm) {
            newForm.addEventListener('click', function (ev) {
                if (!(ev.target.closest && ev.target.closest('[data-act="cancel"]'))) return;
                newForm.hidden = true;
                qa('[data-act="new-campaign"]').forEach(function (x) { x.setAttribute('aria-expanded', 'false'); });
                if (newBtn) newBtn.focus();
            });
            newForm.addEventListener('submit', function (ev) {
                ev.preventDefault();
                function val(id) { var el = $(id); return el ? String(el.value || '').trim() : ''; }
                var c = {
                    CampaignId: 0,
                    Name: val('impla-new-name'),
                    Goal: val('impla-new-goal'),
                    StartDate: val('impla-new-start'),
                    EndDate: val('impla-new-end'),
                    Color: val('impla-new-color'),
                    OwnerId: +val('impla-new-owner') || 0
                };
                var err = K.campaignError(c);
                if (err) { formError(newForm, err); return; }
                formError(newForm, '');
                var btn = newForm.querySelector('[type="submit"]');
                busy(btn, true, 'Creating…');
                Api.post('ImpPlanAjax/campaignsave', { scope: SCOPE, version: 0, campaign: c }).then(function (r) {
                    newClean = newSnap();
                    root.location.href = campaignUrl(SCOPE, +r.campaign_id);
                }, function (e) {
                    busy(btn, false);
                    formError(newForm, e.message);
                });
            });
        }
        return;
    }

    // ===================================================================
    // One campaign
    // ===================================================================
    var camp = isObj(P.campaign) ? P.campaign : {};
    var ID = +camp.CampaignId || 0;
    var TOKEN = String(camp.Token || SCOPE);
    var EDIT = P.access === 'edit';
    var version = +camp.Version || 0;

    // ---- channel icons in the mix (ImpPlanCore.PLATFORMS is the one table) ----
    if (PC && PC.PLATFORMS) {
        qa('#impla-mix [data-platform]').forEach(function (el) {
            var meta = PC.PLATFORMS[el.getAttribute('data-platform')];
            if (!meta || el.querySelector('i')) return;
            var i = document.createElement('i');
            i.className = meta.icon;
            i.setAttribute('aria-hidden', 'true');
            el.insertBefore(i, el.firstChild);
            el.setAttribute('data-tip', meta.label);
        });
    }

    // ---- mini-timeline and item list ----

    function itemUrl(chip) { return UIR + 'ImpPlan/item/' + String(chip.Token || TOKEN) + '&id=' + (+chip.ItemId); }
    function statusOf(key) {
        var s = PC && PC.STATUS && PC.STATUS[key];
        return s ? { label: s.label, icon: s.icon } : { label: String(key || ''), icon: 'fas fa-circle' };
    }
    function whenText(chip) {
        if (PC && typeof PC.fmtWhen === 'function') return PC.fmtWhen(chip.Date, chip.HasTime ? chip.Time : '');
        return String(chip.Date || '');
    }
    var items = Array.isArray(camp.Items) ? camp.Items.filter(isObj) : [];

    var tl = $('impla-timeline-track');
    if (tl) {
        var start = String(camp.StartDate || ''), end = String(camp.EndDate || '');
        var html = '';
        (Array.isArray(camp.Gaps) ? camp.Gaps : []).forEach(function (g) {
            var a = K.timelinePos(start, end, g.From), b = K.timelinePos(start, end, g.To);
            if (a === null || b === null) return;
            html += '<span class="impla-tl-gap" style="left: ' + a + '%; width: ' + Math.max(0.8, b - a) + '%"></span>';
        });
        (Array.isArray(camp.Events) ? camp.Events : []).forEach(function (e) {
            var x = K.timelinePos(start, end, String(e.Start || '').slice(0, 10));
            if (x === null) return;
            html += '<span class="impla-tl-event" style="left: ' + x + '%" data-tip="' + esc(e.Name) + '"><i class="fas fa-calendar" aria-hidden="true"></i></span>';
        });
        items.forEach(function (chip) {
            var x = K.timelinePos(start, end, chip.Date);
            if (x === null) return;
            if (chip.ItemId === undefined) {
                html += '<span class="impla-tl-dot impla-tl-private" style="left: ' + x + '%" data-tip="Private item"></span>';
                return;
            }
            var st = statusOf(chip.Status);
            html += '<span class="impla-tl-dot impl-status-' + esc(chip.Status) + '" style="left: ' + x + '%" data-tip="'
                + esc(whenText(chip) + ' · ' + chip.Title + ' — ' + st.label) + '"></span>';
        });
        tl.innerHTML = html;
    }

    var listEl = $('impla-items-list');
    if (listEl) {
        if (!items.length) {
            listEl.innerHTML = '<li class="impla-item-empty">No items in this campaign yet.</li>';
        } else {
            listEl.innerHTML = items.map(function (chip) {
                if (chip.ItemId === undefined) {
                    return '<li class="impla-item impla-item-private"><span class="impla-item-when">' + esc(whenText(chip)) + '</span>'
                        + '<span class="impla-item-title"><i class="fas fa-lock" aria-hidden="true"></i> Private item</span></li>';
                }
                var st = statusOf(chip.Status);
                var type = PC && PC.TYPES && PC.TYPES[chip.Type];
                var chans = Array.isArray(chip.ChannelNames) && chip.ChannelNames.length ? chip.ChannelNames.join(', ') : '';
                return '<li class="impla-item">'
                    + '<span class="impla-item-when">' + esc(whenText(chip)) + '</span>'
                    + '<span class="impl-status impl-status-' + esc(chip.Status) + '"><i class="' + esc(st.icon) + '" aria-hidden="true"></i>' + esc(st.label) + '</span>'
                    + '<a class="impla-item-title" href="' + esc(itemUrl(chip)) + '" data-imp-guard>'
                    + (type ? '<i class="' + esc(type.icon) + '" aria-hidden="true"></i> ' : '') + esc(chip.Title || 'Untitled') + '</a>'
                    + (chip.PastDue ? '<span class="impla-pastdue">Past due</span>' : '')
                    + (chans ? '<span class="impla-item-meta">' + esc(chans) + '</span>' : '')
                    + (chip.AssigneePersona ? '<span class="impla-item-meta"><i class="fas fa-user" aria-hidden="true"></i> ' + esc(chip.AssigneePersona) + '</span>' : '')
                    + '</li>';
            }).join('');
        }
    }

    if (!EDIT) return;

    // ---- the header, edited in place ----

    var head = $('impla-head');
    var saveBtn = $('impla-save');
    var conflictBar = $('impla-conflict');
    swatchGroup(head && head.querySelector('.impla-swatches'));
    datePicker($('impla-start'));
    datePicker($('impla-end'));

    function readHead() {
        function val(id) { var el = $(id); return el ? String(el.value || '').trim() : ''; }
        var target = val('impla-target');
        return {
            CampaignId: ID,
            Name: val('impla-name'),
            Goal: val('impla-goal'),
            TargetValue: target === '' ? 0 : target,
            TargetUnit: val('impla-unit'),
            StartDate: val('impla-start'),
            EndDate: val('impla-end'),
            Color: val('impla-color'),
            Hashtags: K.hashtagsFrom(val('impla-hashtags')),
            OwnerId: +val('impla-owner') || 0,
            EventDetailIds: qa('input[name="event"]:checked', head).map(function (b) { return +b.value; })
        };
    }
    var clean = JSON.stringify(readHead());
    function isDirty() { return !!head && JSON.stringify(readHead()) !== clean; }
    function showDirty() {
        root.ImpSave.dirty(saveBtn, isDirty());
        if (head) head.classList.toggle('impla-dirty', isDirty());
        var band = $('impla-band');
        var color = $('impla-color');
        if (band && color && /^#[0-9a-f]{6}$/i.test(color.value)) band.style.backgroundColor = color.value;
    }
    if (head) {
        head.addEventListener('input', showDirty);
        head.addEventListener('change', showDirty);
        showDirty();
    }
    if (Shell && typeof Shell.registerDirty === 'function') {
        Shell.registerDirty('campaign', isDirty);
    }

    // The other edit's version, learned from a conflict. Only "Keep mine"
    // (a forced save) sends it; a plain Save keeps the version this page
    // loaded, so it can never overwrite the other edit unseen.
    var conflictVersion = 0;
    function conflictShown() { return !!conflictBar && !conflictBar.hidden; }
    function focusConflict() {
        var keep = conflictBar && conflictBar.querySelector('[data-act="keep"]');
        if (keep) keep.focus();
    }

    function save(force) {
        if (!force && conflictShown()) { focusConflict(); return; }
        if (!force && !isDirty()) { root.ImpSave.done(saveBtn, 'Campaign saved'); return; }   // nothing new to send
        var c = readHead();
        var err = K.campaignError(c);
        if (!err && c.EventDetailIds.length > 20) err = 'Link up to 20 events.';
        if (err) { say(errorEl, err); return; }
        if (!/^[0-9]{0,7}$/.test(String(c.TargetValue))) { say(errorEl, 'Enter the target as a whole number of zero or more.'); return; }
        c.TargetValue = +c.TargetValue || 0;
        say(errorEl, '');
        if (conflictBar) conflictBar.hidden = true;
        say(statusEl, '');
        root.ImpSave.saving(saveBtn, true);
        var sendVersion = force && conflictVersion ? conflictVersion : version;
        var sent = JSON.stringify(readHead());
        return Api.post('ImpPlanAjax/campaignsave', { scope: SCOPE, version: sendVersion, force: !!force, campaign: c }).then(function (r) {
            version = +r.version || version;
            conflictVersion = 0;
            clean = sent;   // anything typed since the press is still unsaved
            root.ImpSave.done(saveBtn, 'Campaign saved');
            showDirty();
            return true;
        }, function (e) {
            root.ImpSave.saving(saveBtn, false);
            showDirty();
            if (e.data && e.data.conflict && conflictBar) {
                var text = conflictBar.querySelector('[data-fill="conflict"]');
                if (text) text.textContent = e.message;
                if (e.data.version) conflictVersion = +e.data.version;
                conflictBar.hidden = false;
                focusConflict();
                return;
            }
            say(errorEl, e.message);
        });
    }
    /** Before a form that leaves or reloads the page: the header's own changes are saved first. Resolves true when there are none left. */
    function saveHeadFirst() {
        if (!isDirty()) return Promise.resolve(true);
        return Promise.resolve(save(false)).then(function (ok) { return ok === true && !isDirty(); });
    }
    var HEAD_FIRST = 'Your changes to the campaign above aren’t saved yet. Save them first, then try again.';
    if (head) {
        head.addEventListener('submit', function (ev) { ev.preventDefault(); save(false); });
    }
    document.addEventListener('keydown', function (ev) {
        if ((ev.ctrlKey || ev.metaKey) && !ev.altKey && String(ev.key).toLowerCase() === 's' && head) {
            ev.preventDefault();
            if (conflictShown()) { focusConflict(); return; }
            if (isDirty()) save(false);
        }
    });
    if (conflictBar) {
        conflictBar.addEventListener('click', function (ev) {
            var b = ev.target.closest ? ev.target.closest('[data-act]') : null;
            if (!b) return;
            if (b.getAttribute('data-act') === 'reload') { conflictVersion = 0; clean = JSON.stringify(readHead()); root.location.reload(); }
            if (b.getAttribute('data-act') === 'keep') save(true);
        });
    }

    // ---- How did it go? ----

    var retroForm = $('impla-retro-form');
    var retroEdit = $('impla-retro-edit');
    if (retroEdit && retroForm) {
        retroEdit.addEventListener('click', function () {
            retroForm.hidden = false;
            retroEdit.setAttribute('aria-expanded', 'true');
            var note = $('impla-retro-note');
            if (note) note.focus();
        });
    }
    if (retroForm) {
        root.ImpSave.watch(retroForm, retroForm.querySelector('[type="submit"]'));
        retroForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var note = String(($('impla-retro-note') || {}).value || '').trim();
            var result = String(($('impla-retro-result') || {}).value || '').trim();
            if (result !== '' && !/^[0-9]{1,7}$/.test(result)) { formError(retroForm, 'Enter the result as a whole number of zero or more.'); return; }
            if (!note && result === '') { formError(retroForm, 'Write how it went, or enter the result.'); return; }
            formError(retroForm, '');
            var btn = retroForm.querySelector('[type="submit"]');
            root.ImpSave.saving(btn, true);
            saveHeadFirst().then(function (ok) {
                if (!ok) throw new Error(HEAD_FIRST);
                return Api.post('ImpPlanAjax/campaignretro', { campaign_id: ID, note: note, result: result });
            }).then(function () {
                return root.ImpSave.done(btn).then(function () { root.location.reload(); });
            }, function (e) {
                root.ImpSave.saving(btn, false);
                formError(retroForm, e.message);
            });
        });
    }

    // ---- Copy campaign ----

    var copyForm = $('impla-copy-form');
    var copyOpen = $('impla-copy-open');
    if (copyForm) {
        datePicker($('impla-copy-start'));
        if (copyOpen) {
            copyOpen.addEventListener('click', function () {
                var show = copyForm.hidden;
                copyForm.hidden = !show;
                copyOpen.setAttribute('aria-expanded', show ? 'true' : 'false');
                if (show) { var n = $('impla-copy-name'); if (n) n.focus(); }
            });
        }
        copyForm.addEventListener('click', function (ev) {
            if (!(ev.target.closest && ev.target.closest('[data-act="cancel"]'))) return;
            copyForm.hidden = true;
            if (copyOpen) { copyOpen.setAttribute('aria-expanded', 'false'); copyOpen.focus(); }
        });
        copyForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var startVal = String(($('impla-copy-start') || {}).value || '').trim();
            if (!/^\d{4}-\d{2}-\d{2}$/.test(startVal)) { formError(copyForm, 'Choose a start date.'); return; }
            formError(copyForm, '');
            var btn = copyForm.querySelector('[type="submit"]');
            busy(btn, true, 'Copying…');
            saveHeadFirst().then(function (ok) {
                if (!ok) throw new Error(HEAD_FIRST);
                return Api.post('ImpPlanAjax/campaigncopy', {
                    campaign_id: ID,
                    new_start: startVal,
                    new_name: String(($('impla-copy-name') || {}).value || '').trim()
                });
            }).then(function (r) {
                go(campaignUrl(TOKEN, +r.campaign_id));
            }, function (e) {
                busy(btn, false);
                formError(copyForm, e.message);
            });
        });
    }

    // ---- Delete, confirmed in the page ----

    var delBtn = $('impla-delete');
    var delBox = $('impla-delete-confirm');
    if (delBtn && delBox) {
        delBtn.addEventListener('click', function () {
            delBox.hidden = false;
            delBtn.setAttribute('aria-expanded', 'true');
            var keep = delBox.querySelector('[data-act="keep"]');
            if (keep) keep.focus();
        });
        delBox.addEventListener('click', function (ev) {
            var b = ev.target.closest ? ev.target.closest('[data-act]') : null;
            if (!b) return;
            if (b.getAttribute('data-act') === 'keep') {
                delBox.hidden = true;
                delBtn.setAttribute('aria-expanded', 'false');
                delBtn.focus();
                return;
            }
            if (b.getAttribute('data-act') !== 'delete') return;
            busy(b, true, 'Deleting…');
            Api.post('ImpPlanAjax/campaigndelete', { campaign_id: ID }).then(function () {
                clean = JSON.stringify(readHead());
                root.location.href = UIR + 'ImpPlan/campaigns/' + TOKEN;
            }, function (e) {
                busy(b, false);
                formError(delBox, e.message);
            });
        });
    }
})(typeof window !== 'undefined' ? window : this);
