/*
 * Planner channels (ImpPlan_channels.tpl, managers): the accounts a group
 * posts to, and the scope's default post time (spec PL-M3; planner-design
 * §8.1). The ORK never posts by itself and never stores a password.
 *
 * Two parts in one file:
 *
 * 1. ImpPlanChannelsCore (pure; module.exports under node, for
 *    tests/js/imp-plan-channels.test.js):
 *      startersFromBrand(brand, starters) -> [{platform, name, link, ticked}]
 *          one row per starter platform, in order. A handle in the brand's
 *          OWN list (brand.words.handles; never words.alsoTag, the
 *          ancestors') on a starter platform ticks and prefills that row:
 *          name '@handle' (Discord keeps its name bare), link = the handle's
 *          http(s) URL. A Brand 'facebook' handle prefills 'facebook_page'.
 *          The first handle per platform wins. No brand -> every row unticked.
 *      starterRows(rows) -> [{Platform, Name, Link}]  the ticked rows, trimmed,
 *          as ImpPlanAjax/channelstarters takes them (a blank name takes the
 *          platform's label on the server).
 *      channelError(channel) -> '' | the lib's words, checked before a request.
 *
 * 2. The page (browser only, when #impla-channels-root is present): the
 *    starter tick-list (prefilled once, from window.ImpBrand, when the group
 *    has no channels), the DataTable of channels with Edit / Archive / Bring
 *    back / Remove in an inline row under the channel, the Add a channel
 *    form, and the settings (default post time with Flatpickr altInput;
 *    "Posts need an officer's OK before Ready"). Every write goes
 *    through ImpApi to ImpPlanAjax and reloads the page; confirmations are
 *    in-page rows; no native dialogs.
 *    Second wave (Task 86): the recurring items DataTable with Stop behind
 *    an inline confirm row (ImpPlanAjax/seriesstop, then reload), and
 *    hand-over (ImpPlanAjax/reassign): Next: check how many asks for the
 *    dry-run count; only the inline confirm's "Hand over {person}'s items"
 *    applies it.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.ImpPlanChannelsCore = factory();
    }
})(this, function () {
    'use strict';

    var CADENCE_MAX = 21;                       // ImpPlanChannel::CADENCE_MAX
    var BRAND_TO_PLANNER = { facebook: 'facebook_page' };
    var BARE_NAME = { discord: true };          // a server name, not an @handle

    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function str(v) { return v == null ? '' : String(v); }
    function httpUrl(v) { var s = str(v).trim(); return /^https?:\/\/\S+$/i.test(s) ? s : ''; }

    function startersFromBrand(brand, starters) {
        var list = Array.isArray(starters) ? starters : [];
        var handles = isObj(brand) && isObj(brand.words) && Array.isArray(brand.words.handles) ? brand.words.handles : [];
        var found = {};
        handles.forEach(function (h) {
            if (!isObj(h)) return;
            var key = str(h.platform);
            key = BRAND_TO_PLANNER[key] || key;
            if (found[key] || list.indexOf(key) === -1) return;
            var handle = str(h.handle).trim().replace(/^@+/, '');
            var link = httpUrl(h.url);
            if (!handle && !link) return;
            found[key] = { name: handle ? (BARE_NAME[key] ? handle : '@' + handle) : '', link: link };
        });
        return list.map(function (p) {
            var f = found[p];
            return { platform: String(p), name: f ? f.name : '', link: f ? f.link : '', ticked: !!f };
        });
    }

    function starterRows(rows) {
        return (Array.isArray(rows) ? rows : []).filter(function (r) { return isObj(r) && r.ticked === true; }).map(function (r) {
            return { Platform: str(r.platform), Name: str(r.name).trim(), Link: str(r.link).trim() };
        });
    }

    function channelError(c) {
        c = isObj(c) ? c : {};
        if (!str(c.Name).trim()) return 'Give the channel a name.';
        if (!str(c.Platform).trim()) return 'Choose a site or app.';
        var cad = str(c.CadencePerWeek).trim();
        if (cad !== '' && (!/^[0-9]{1,2}$/.test(cad) || +cad > CADENCE_MAX)) return 'Choose 0 to ' + CADENCE_MAX + ' posts a week.';
        return '';
    }

    /** What to paste for a channel, and where to find it; conn = its connection now, or null. */
    function connectHow(platform, conn) {
        var how = platform === 'discord'
            ? 'In Discord, open the channel’s settings, then Integrations, then Webhooks. Make one and copy its link. A webhook link from Zapier or Make works too.'
            : 'In Zapier, start a Zap with “Webhooks by Zapier” and pick Catch Hook. In Make, add a “Custom webhook”. Copy the link it gives you.';
        return (conn ? 'Connected to ' + str(conn.Label) + '. To change it, paste a new link. ' : '') + how;
    }

    return {
        connectHow: connectHow,
        startersFromBrand: startersFromBrand,
        starterRows: starterRows,
        channelError: channelError
    };
});

/* ===================================================================== */
/* The page                                                              */
/* ===================================================================== */
(function (root) {
    'use strict';
    if (typeof module === 'object' && module.exports) return;   // node: the pure core only
    if (typeof document === 'undefined' || !document.getElementById('impla-channels-root')) return;

    var CC = root.ImpPlanChannelsCore, Api = root.ImpApi, Core = root.ImpCore || null, Shell = root.ImpShell;
    var C = root.ImpConfig || {};
    var P = C.planner || {};
    var jq = root.jQuery;

    function $(id) { return document.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || document).querySelectorAll(sel)); }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    var Ui = root.ImpUi;
    var say = Ui.say, formError = Ui.formError, busy = Ui.busy;

    var statusEl = $('impla-status'), errorEl = $('impla-error');
    /** After a write: reload so the server's list is what shows (nothing is left unsaved). */
    function reload() { root.location.reload(); }

    if (!CC || !Api) {
        say(errorEl, "This page couldn't start. Reload the page to try again.");
        return;
    }
    Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });
    var SCOPE = String(C.scope || '');
    var PLATFORMS = isObj(P.platforms) ? P.platforms : {};
    var channels = {};
    (Array.isArray(P.channels) ? P.channels : []).forEach(function (c) {
        if (isObj(c) && +c.ChannelId > 0) channels[+c.ChannelId] = c;
    });

    // ---- Image size words from ImpCore.SIZES (one source) ----

    function sizeText(key) {
        var z = Core && Core.SIZES && Core.SIZES[key];
        return z ? z.label + ' (' + z.w + '×' + z.h + ')' : '';
    }
    function relabelSizes(scope) {
        qa('option[data-size]', scope).forEach(function (o) { var t = sizeText(o.value); if (t) o.textContent = t; });
        qa('[data-size-cell]', scope).forEach(function (el) {
            var t = sizeText(el.getAttribute('data-size-cell'));
            if (t) el.textContent = t;
        });
    }
    relabelSizes(document);

    // ---- Unsaved work (the shell's leave guard) ----

    var dirtyForms = [];
    function snapshot(form) {
        return qa('input, select, textarea', form).map(function (el) {
            return el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value;
        }).join('\u0001');
    }
    function watch(form) {
        if (!form) return;
        form._implaClean = snapshot(form);
        if (dirtyForms.indexOf(form) === -1) dirtyForms.push(form);
    }
    function settle(form) { if (form) form._implaClean = snapshot(form); }
    Shell.registerDirty('channel', function () {
        return dirtyForms.some(function (f) { return document.body.contains(f) && f._implaClean !== snapshot(f); });
    });

    // ---- Starter tick-list (a group with no channels) ----

    var startersForm = $('impla-starters');
    if (startersForm) {
        var rows = CC.startersFromBrand(isObj(root.ImpBrand) ? root.ImpBrand : null, Array.isArray(P.starters) ? P.starters : []);
        var prefilled = 0;
        rows.forEach(function (r) {
            var li = startersForm.querySelector('li[data-platform="' + r.platform + '"]');
            if (!li) return;
            var box = li.querySelector('input[type="checkbox"]');
            var name = li.querySelector('[data-field="name"]');
            var link = li.querySelector('[data-field="link"]');
            if (r.ticked) {
                prefilled++;
                if (box) box.checked = true;
                if (name && !name.value) name.value = r.name;
                if (link && !link.value) link.value = r.link;
            }
        });
        var note = $('impla-starters-brand');
        if (note) note.hidden = prefilled === 0;
        var addBtn = $('impla-starters-add');
        var countStarters = function () {
            var n = qa('input[type="checkbox"]:checked', startersForm).length;
            if (addBtn) {
                addBtn.disabled = n === 0;
                var label = addBtn.querySelector('span');
                if (label) label.textContent = n === 1 ? 'Add 1 channel' : 'Add ' + n + ' channels';
            }
        };
        startersForm.addEventListener('change', countStarters);
        // A name typed into an unticked row ticks it.
        startersForm.addEventListener('input', function (ev) {
            var li = ev.target.closest ? ev.target.closest('li[data-platform]') : null;
            var box = li && li.querySelector('input[type="checkbox"]');
            if (box && !box.checked && ev.target.value.trim()) { box.checked = true; countStarters(); }
        });
        countStarters();
        watch(startersForm);
        startersForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var picked = qa('li[data-platform]', startersForm).map(function (li) {
                var box = li.querySelector('input[type="checkbox"]');
                return {
                    platform: li.getAttribute('data-platform'),
                    name: (li.querySelector('[data-field="name"]') || {}).value || '',
                    link: (li.querySelector('[data-field="link"]') || {}).value || '',
                    ticked: !!(box && box.checked)
                };
            });
            var send = CC.starterRows(picked);
            if (!send.length) { formError(startersForm, 'Tick at least one channel.'); return; }
            formError(startersForm, '');
            busy(addBtn, true, 'Adding…');
            Api.post('ImpPlanAjax/channelstarters', { scope: SCOPE, rows: send }).then(function () {
                settle(startersForm);
                reload();
            }, function (e) {
                busy(addBtn, false);
                formError(startersForm, e.message);
            });
        });
    }

    // ---- The channel fields (the Add form and each Edit row) ----

    function readChannel(form) {
        function val(f) { var el = form.querySelector('[data-field="' + f + '"]'); return el ? el.value : ''; }
        return {
            Name: val('name').trim(),
            Platform: val('platform'),
            Link: val('link').trim(),
            DefaultSize: val('size'),
            CadencePerWeek: val('cadence').trim()
        };
    }
    function fillChannel(form, c) {
        function set(f, v) { var el = form.querySelector('[data-field="' + f + '"]'); if (el) el.value = v == null ? '' : String(v); }
        set('name', c.Name);
        set('platform', c.Platform);
        set('link', c.Link);
        set('size', c.DefaultSize);
        set('cadence', +c.CadencePerWeek > 0 ? c.CadencePerWeek : '');
    }
    /** A new channel takes its platform's default size until the size is chosen by hand. */
    function followPlatform(form) {
        var platform = form.querySelector('[data-field="platform"]');
        var size = form.querySelector('[data-field="size"]');
        if (!platform || !size) return;
        size.addEventListener('change', function () { size.setAttribute('data-picked', '1'); });
        platform.addEventListener('change', function () {
            if (size.getAttribute('data-picked')) return;
            var meta = PLATFORMS[platform.value];
            size.value = meta && typeof meta.default_size === 'string' ? meta.default_size : '';
        });
    }
    function saveChannel(form, channelId, btn) {
        var c = readChannel(form);
        var err = CC.channelError(c);
        if (err) { formError(form, err); return; }
        formError(form, '');
        c.ChannelId = channelId;
        c.CadencePerWeek = c.CadencePerWeek === '' ? 0 : +c.CadencePerWeek;
        root.ImpSave.saving(btn, true);
        Api.post('ImpPlanAjax/channelsave', { scope: SCOPE, channel: c }).then(function () {
            settle(form);
            // A new channel shows itself in the list; an edit gets its check first.
            if (!channelId) { reload(); return null; }
            return root.ImpSave.done(btn).then(reload);
        }, function (e) {
            root.ImpSave.saving(btn, false);
            formError(form, e.message);
        });
    }

    var addForm = $('impla-chform');
    if (addForm) {
        followPlatform(addForm);
        watch(addForm);
        addForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            saveChannel(addForm, 0, addForm.querySelector('[type="submit"]'));
        });
        // "Add channel" in the section head opens the form (open at once when there are no channels);
        // Cancel closes it and puts focus back on the button.
        var newBtn = $('impla-ch-new');
        function setAddOpen(show) {
            addForm.hidden = !show;
            if (newBtn) newBtn.setAttribute('aria-expanded', show ? 'true' : 'false');
        }
        if (newBtn) {
            newBtn.addEventListener('click', function () {
                setAddOpen(true);
                var name = addForm.querySelector('[data-field="name"]');
                if (name) name.focus();
            });
        }
        addForm.addEventListener('click', function (ev) {
            if (!(ev.target.closest && ev.target.closest('[data-act="cancel"]'))) return;
            // Cancel discards what was typed, so a closed form never counts as unsaved work.
            addForm.reset();
            var picked = addForm.querySelector('[data-field="size"]');
            if (picked) picked.removeAttribute('data-picked');
            formError(addForm, '');
            settle(addForm);
            setAddOpen(false);
            if (newBtn) newBtn.focus();
        });
        // A saved channel reloads the page, which closes the form again; the button then has the focus.
    }

    // ---- The table and its inline rows ----

    var tableEl = $('impla-channels');
    var dt = null;
    if (tableEl && jq && jq.fn && jq.fn.DataTable) {
        try {
            dt = jq(tableEl).DataTable({
                dom: 'frtip',
                autoWidth: false,
                pageLength: 50,
                order: [],
                columnDefs: [
                    { targets: 'imp-col-actions', orderable: false, searchable: false },
                    { targets: 'impla-col-cadence', searchable: false }
                ],
                language: {
                    search: '',
                    searchPlaceholder: 'Filter\u2026',
                    emptyTable: 'No channels yet.',
                    zeroRecords: 'No channels match.',
                    info: '_START_–_END_ of _TOTAL_',
                    infoEmpty: '',
                    infoFiltered: '(of _MAX_)'
                }
            });
            var filter = tableEl.parentNode && tableEl.parentNode.querySelector('.dataTables_filter input');
            if (filter) filter.setAttribute('aria-label', 'Filter channels');
        } catch (e) {
            dt = null;
        }
    }

    var seriesEl = $('impla-series-table');
    var sdt = null;
    if (seriesEl && jq && jq.fn && jq.fn.DataTable) {
        try {
            sdt = jq(seriesEl).DataTable({
                dom: 'frtip',
                autoWidth: false,
                pageLength: 25,
                order: [],
                columnDefs: [
                    { targets: 'imp-col-actions', orderable: false, searchable: false },
                    { targets: 'impla-col-next', orderable: false }
                ],
                language: {
                    search: '',
                    searchPlaceholder: 'Filter\u2026',
                    emptyTable: 'No recurring items yet.',
                    zeroRecords: 'No recurring items match.',
                    info: '_START_–_END_ of _TOTAL_',
                    infoEmpty: '',
                    infoFiltered: '(of _MAX_)'
                }
            });
            var sfilter = seriesEl.parentNode && seriesEl.parentNode.querySelector('.dataTables_filter input');
            if (sfilter) sfilter.setAttribute('aria-label', 'Filter recurring items');
        } catch (e) {
            sdt = null;
        }
    }
    /** The DataTable that draws $tr's table, or null (plain table). */
    function dtFor(tr) {
        var t = tr && tr.closest ? tr.closest('table') : null;
        return t === seriesEl ? sdt : (t === tableEl ? dt : null);
    }

    var formRow = Ui.inlineRows({ cls: 'impla-child', dtFor: dtFor });

    function startEdit(tr, btn, c) {
        var form = formRow.open(tr, btn, 'impla-chedit-tpl');
        if (!form) return;
        // Unique ids for the cloned labels.
        qa('[data-field]', form).forEach(function (el) {
            var id = 'impla-ch' + c.ChannelId + '-' + el.getAttribute('data-field');
            var label = form.querySelector('label[data-for="' + el.getAttribute('data-field') + '"]');
            el.id = id;
            if (label) label.setAttribute('for', id);
        });
        relabelSizes(form);
        fillChannel(form, c);
        var size = form.querySelector('[data-field="size"]');
        if (size) size.setAttribute('data-picked', '1');   // an existing channel keeps its size
        followPlatform(form);
        watch(form);
        root.ImpSave.watch(form, form.querySelector('[type="submit"]'));
        var name = form.querySelector('[data-field="name"]');
        if (name) name.focus();
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            saveChannel(form, c.ChannelId, form.querySelector('[type="submit"]'));
        });
        form.addEventListener('click', function (ev) {
            if (ev.target.closest && ev.target.closest('[data-act="cancel"]')) formRow.close(true);
        });
    }

    /** An inline "are you sure" row under tr; its submit button posts to route, then the page reloads. */
    function confirmRow(tr, btn, tplId, question, busyLabel, route, data) {
        var form = formRow.open(tr, btn, tplId);
        if (!form) return;
        var q = form.querySelector('[data-fill="question"]');
        if (q) q.textContent = question;
        var submit = form.querySelector('[type="submit"]');
        if (submit) submit.focus();
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            busy(submit, true, busyLabel);
            Api.post(route, data).then(reload, function (e) {
                busy(submit, false);
                formError(form, e.message);
            });
        });
        form.addEventListener('click', function (ev) {
            if (ev.target.closest && ev.target.closest('[data-act="cancel"]')) formRow.close(true);
        });
    }

    /**
     * Connect a channel to Discord, or to Zapier or Make, by its webhook link.
     * A new webhook connection stays open to show its signing secret and offer
     * a test; the page reloads when the panel closes.
     */
    function startConnect(tr, btn, c) {
        var form = formRow.open(tr, btn, 'impla-chconnect-tpl');
        if (!form) return;
        var conn = isObj(P.connections) && isObj(P.connections[c.ChannelId]) ? P.connections[c.ChannelId] : null;
        function part(sel) { return form.querySelector(sel); }
        var url = part('[data-field="url"]'), submit = part('[type="submit"]');
        var testBtn = part('[data-act="test"]'), dropBtn = part('[data-act="disconnect"]'), okMsg = part('.imp-msg-ok');
        var changed = false;
        url.id = 'impla-ch' + c.ChannelId + '-hook';
        part('label[data-for="url"]').setAttribute('for', url.id);
        part('[data-fill="how"]').textContent = CC.connectHow(c.Platform, conn);
        function paint() {
            submit.textContent = conn ? 'Replace connection' : 'Connect';
            testBtn.hidden = !conn || conn.Kind !== 'webhook';
            dropBtn.hidden = !conn;
        }
        paint();
        watch(form);
        url.focus();
        function run(b, label, route, data, done) {
            formError(form, '');
            say(okMsg, '');
            busy(b, true, label);
            Api.post(route, data).then(function (r) { busy(b, false); done(r); }, function (e) {
                busy(b, false);
                formError(form, e.message);
            });
        }
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var link = url.value.trim();
            if (!link) { formError(form, 'Paste the webhook link first.'); return; }
            run(submit, 'Connecting…', 'ImpPlanAjax/channelconnect', { scope: SCOPE, channel_id: c.ChannelId, url: link }, function (r) {
                url.value = '';
                settle(form);
                if (r.kind !== 'webhook') { reload(); return; }
                changed = true;
                conn = { Kind: r.kind, Label: r.label };
                part('[data-part="link"]').hidden = true;
                part('[data-part="secret"]').hidden = false;
                part('[data-fill="secret"]').textContent = r.signing_secret;
                paint();
                submit.hidden = true;
                testBtn.focus();
            });
        });
        form.addEventListener('click', function (ev) {
            var b = ev.target.closest ? ev.target.closest('button[data-act]') : null;
            if (!b) return;
            var act = b.getAttribute('data-act');
            if (act === 'test') {
                run(b, 'Sending…', 'ImpPlanAjax/channeltest', { scope: SCOPE, channel_id: c.ChannelId }, function () {
                    say(okMsg, 'Test sent. Zapier or Make now has a sample post to set up with.');
                });
            } else if (act === 'disconnect') {
                run(b, 'Disconnecting…', 'ImpPlanAjax/channeldisconnect', { scope: SCOPE, channel_id: c.ChannelId }, function () { settle(form); reload(); });
            } else if (act === 'cancel') {
                if (changed) reload(); else formRow.close(true);
            }
        });
    }

    function setArchived(btn, c, archived) {
        say(errorEl, '');
        busy(btn, true, archived ? 'Archiving…' : 'Bringing back…');
        Api.post('ImpPlanAjax/channelarchive', { scope: SCOPE, channel_id: c.ChannelId, archived: archived }).then(reload, function (e) {
            busy(btn, false);
            say(errorEl, e.message);
        });
    }

    if (tableEl) {
        tableEl.addEventListener('click', function (ev) {
            var btn = ev.target.closest ? ev.target.closest('button[data-act]') : null;
            if (!btn || !tableEl.contains(btn)) return;
            var tr = btn.closest('tr[data-id]');
            var c = tr && channels[+tr.getAttribute('data-id')];
            if (!c) return;
            var act = btn.getAttribute('data-act');
            if ((act === 'edit' || act === 'remove' || act === 'connect') && formRow.isOpen(tr, btn)) { formRow.close(true); return; }
            if (act === 'edit') startEdit(tr, btn, c);
            else if (act === 'connect') startConnect(tr, btn, c);
            else if (act === 'remove') {
                confirmRow(tr, btn, 'impla-chremove-tpl', 'Remove “' + String(c.Name || '') + '”? It was never on an item, so nothing else changes.',
                    'Removing…', 'ImpPlanAjax/channelremove', { scope: SCOPE, channel_id: c.ChannelId });
            } else if (act === 'archive') setArchived(btn, c, true);
            else if (act === 'unarchive') setArchived(btn, c, false);
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && formRow.isOpen()) formRow.close(true);
        });
    }

    // ---- Recurring items: Stop (its creator or an officer) ----

    var seriesById = {};
    (Array.isArray(P.series) ? P.series : []).forEach(function (r) {
        if (isObj(r) && +r.SeriesId > 0) seriesById[+r.SeriesId] = r;
    });
    if (seriesEl) {
        seriesEl.addEventListener('click', function (ev) {
            var btn = ev.target.closest ? ev.target.closest('button[data-act="stop"]') : null;
            if (!btn || !seriesEl.contains(btn)) return;
            var tr = btn.closest('tr[data-series]');
            var r = tr && seriesById[+tr.getAttribute('data-series')];
            if (!r) return;
            if (formRow.isOpen(tr, btn)) { formRow.close(true); return; }
            confirmRow(tr, btn, 'impla-seriesstop-tpl', 'Stop repeating “' + String(r.Title || '') + '”? Items already on the plan stay; no new ones are made.',
                'Stopping…', 'ImpPlanAjax/seriesstop', { series_id: r.SeriesId });
        });
        if (!tableEl) {
            document.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape' && formRow.isOpen()) formRow.close(true);
            });
        }
    }

    // ---- Hand-over: count first, then the inline confirm moves the items ----

    var hoForm = $('impla-handover');
    if (hoForm) {
        var hoFrom = $('impla-handover-from'), hoTo = $('impla-handover-to');
        var hoConfirm = $('impla-handover-confirm'), hoNone = $('impla-handover-none');
        var hoCount = $('impla-handover-count');
        var hoPending = null;   // {from, to, count} of the shown count
        var personaOf = function (sel) {
            var o = sel && sel.options[sel.selectedIndex];
            return o ? String(o.textContent || '').trim() : '';
        };
        var hoReset = function () {
            hoPending = null;
            if (hoConfirm) hoConfirm.hidden = true;
            if (hoNone) { hoNone.hidden = true; hoNone.textContent = ''; }
            formError(hoForm, '');
        };
        // A count belongs to one pair of people: changing either drops it.
        [hoFrom, hoTo].forEach(function (sel) { if (sel) sel.addEventListener('change', hoReset); });
        hoForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            hoReset();
            var from = hoFrom ? String(hoFrom.value) : '', to = hoTo ? String(hoTo.value) : '';
            if (!/^[1-9][0-9]*$/.test(from)) { formError(hoForm, 'Choose whose items to hand over.'); return; }
            if (!/^[0-9]+$/.test(to)) { formError(hoForm, 'Choose who takes them, or No one yet.'); return; }
            if (to === from) { formError(hoForm, 'Choose someone else to take the items.'); return; }
            var who = personaOf(hoFrom), whom = to === '0' ? '' : personaOf(hoTo);
            busy(hoCount, true, 'Counting…');
            Api.post('ImpPlanAjax/reassign', { scope: SCOPE, from_id: +from, to_id: +to, apply: false }).then(function (r) {
                busy(hoCount, false);
                var n = +r.count || 0;
                if (n < 1) {
                    if (hoNone) { hoNone.textContent = who + ' has no open items here.'; hoNone.hidden = false; }
                    return;
                }
                hoPending = { from: +from, to: +to, count: n, who: who };
                var items = n === 1 ? '1 open item' : n + ' open items';
                hoConfirm.querySelector('[data-fill="question"]').textContent = whom
                    ? 'Hand over ' + who + '’s ' + items + ' to ' + whom + '? Each item’s history notes the change, and ' + whom + ' gets one notice.'
                    : 'Take ' + who + ' off ' + items + '? They wait for someone to pick them up.';
                hoConfirm.querySelector('[data-fill="apply"]').textContent = 'Hand over ' + who + '’s items';
                hoConfirm.hidden = false;
                var go = hoConfirm.querySelector('[data-act="apply"]');
                if (go) go.focus();
            }, function (e) {
                busy(hoCount, false);
                formError(hoForm, e.message);
            });
        });
        if (hoConfirm) {
            hoConfirm.addEventListener('click', function (ev) {
                var btn = ev.target.closest ? ev.target.closest('button[data-act]') : null;
                if (!btn) return;
                if (btn.getAttribute('data-act') === 'cancel') { hoReset(); if (hoCount) hoCount.focus(); return; }
                if (btn.getAttribute('data-act') !== 'apply' || !hoPending) return;
                var job = hoPending;
                busy(btn, true, 'Handing over…');
                Api.post('ImpPlanAjax/reassign', { scope: SCOPE, from_id: job.from, to_id: job.to, apply: true }).then(function (r) {
                    busy(btn, false);
                    var n = +r.count || 0;
                    hoReset();
                    hoForm.reset();
                    say(statusEl, 'Handed over ' + (n === 1 ? '1 item' : n + ' items') + ' from ' + job.who + '.');
                    if (statusEl && statusEl.scrollIntoView) statusEl.scrollIntoView({ block: 'nearest' });
                }, function (e) {
                    busy(btn, false);
                    formError(hoForm, e.message);
                });
            });
        }
    }

    // ---- Scope settings: the default post time and officer sign-off ----

    var settingsForm = $('impla-settings-form');
    var timeInput = $('impla-posttime');
    if (settingsForm && timeInput) {
        if (typeof root.flatpickr === 'function') {
            root.flatpickr(timeInput, {
                enableTime: true, noCalendar: true, dateFormat: 'H:i', altInput: true, altFormat: 'h:i K',
                time_24hr: false, minuteIncrement: 15, disableMobile: true
            });
            root.ImpShell.labelPicker(timeInput);
        } else {
            timeInput.type = 'time';
        }
        watch(settingsForm);
        root.ImpSave.watch(settingsForm, settingsForm.querySelector('[type="submit"]'), function () {
            return settingsForm._implaClean !== snapshot(settingsForm);
        });
        settingsForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var t = String(timeInput.value || '').trim();
            if (!/^([01][0-9]|2[0-3]):[0-5][0-9]$/.test(t)) { formError(settingsForm, 'Choose a default post time.'); return; }
            formError(settingsForm, '');
            var btn = settingsForm.querySelector('[type="submit"]');
            root.ImpSave.saving(btn, true);
            var okBox = $('impla-needsok');
            var send = { scope: SCOPE, default_post_time: t };
            if (okBox) send.needs_ok = !!okBox.checked;
            Api.post('ImpPlanAjax/settingssave', send).then(function () {
                settle(settingsForm);
                root.ImpSave.done(btn, false);
                say(statusEl, okBox && okBox.checked
                    ? "Saved. New items start at that time, and a member's Ready posts wait for an officer's OK."
                    : 'Saved. New items start at that time.');
            }, function (e) {
                root.ImpSave.saving(btn, false);
                formError(settingsForm, e.message);
            });
        });
    }
})(typeof window !== 'undefined' ? window : this);
