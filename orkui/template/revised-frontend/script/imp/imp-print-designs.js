/*
 * Print Studio Designs (ImpPrint_designs.tpl): the scope's saved designs
 * (spec §5.5 PS-30; print-design §8.2, §8.9).
 *
 * Two parts in one file:
 *
 * 1. ImpPrintDesignsCore (pure; module.exports under node, for
 *    tests/js/imp-print-designs.test.js):
 *      duplicateTarget(reply, useNext) -> {design, occ?} | null
 *          what a Duplicate opens: the copy, on the next occurrence of its
 *          event when the reply has one and the option is ticked. Reads the
 *          Ajax reply ({design_id, next: {detail_id, start}}) or the lib's
 *          payload ({DesignId, Next: {DetailId, Start}}).
 *      nextOf(reply) -> {detailId, start} | null
 *      dateText('2027-06-19[ hh:mm:ss]') -> 'Saturday, June 19, 2027' ('' when it isn't a date)
 *      nextOptionText(start), deleteText(name)   the inline rows' words
 *      copyKeptText(name)   the status line when a duplicate row closes
 *          without opening the copy (the copy is already saved)
 *      thumbPhotoId(doc) -> the first placed photo's id, or 0
 *      templateLabel(on), templateTip(on)   the template toggle's words
 *      templateText(on, name, scopeName, level)   the status line after it:
 *          a park's template is for the park; a kingdom's (or Amtgard's) is
 *          for it "and its parks" (print-design §9.11)
 *
 * 2. The page (browser only, when #imppd-root is present): the DataTable
 *    over the PHP-rendered rows (columnDefs target bare class names), the
 *    thumbnails drawn lazily (IntersectionObserver) through
 *    ImpPrintPaint.thumb from each design's doc (the photo's thumb file, the
 *    group's mark or the phoenix, the doc's faces), and Rename, Delete and
 *    Duplicate through ImpPrintAjax, each in one inline row under its row
 *    (filled from the page's <template>s). Officers publish a design as a
 *    template (or stop sharing it) in place through ImpPrintAjax/template;
 *    the button, its tip and the row's Template badge follow. Outcomes show
 *    in place and focus returns to the row. No native dialogs.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.ImpPrintDesignsCore = factory();
    }
})(this, function () {
    'use strict';

    var DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var NEXT_OPTION = 'Use the next occurrence of this event';

    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function posInt(v) {
        var s = typeof v === 'number' ? String(v) : (typeof v === 'string' ? v.trim() : '');
        if (!/^[0-9]{1,10}$/.test(s)) return 0;
        var n = parseInt(s, 10);
        return n > 0 ? n : 0;
    }
    function pick(o, a, b) { return o[a] !== undefined ? o[a] : o[b]; }

    /** {detailId, start} of the reply's next occurrence; null when there is none. */
    function nextOf(reply) {
        if (!isObj(reply)) return null;
        var n = pick(reply, 'next', 'Next');
        if (!isObj(n)) return null;
        var id = posInt(pick(n, 'detail_id', 'DetailId'));
        if (!id) return null;
        var start = pick(n, 'start', 'Start');
        return { detailId: id, start: typeof start === 'string' ? start : '' };
    }

    /** What Duplicate opens: {design} or {design, occ}; null without a copy id. */
    function duplicateTarget(reply, useNext) {
        if (!isObj(reply)) return null;
        var id = posInt(pick(reply, 'design_id', 'DesignId'));
        if (!id) return null;
        var n = nextOf(reply);
        return useNext === true && n ? { design: id, occ: n.detailId } : { design: id };
    }

    /** 'Saturday, June 19, 2027' from 'YYYY-MM-DD' (a time after it is ignored); '' when it isn't a real date. */
    function dateText(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T]|$)/.exec(typeof s === 'string' ? s.trim() : '');
        if (!m) return '';
        var y = +m[1], mo = +m[2], d = +m[3];
        var dt = new Date(Date.UTC(y, mo - 1, d));
        if (dt.getUTCFullYear() !== y || dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) return '';
        return DAYS[dt.getUTCDay()] + ', ' + MONTHS[mo - 1] + ' ' + d + ', ' + y;
    }

    function nextOptionText(start) {
        var d = dateText(start);
        return d ? NEXT_OPTION + ' (' + d + ')' : NEXT_OPTION;
    }

    function deleteText(name) {
        return 'Delete “' + String(name == null ? '' : name) + '”? It leaves the Designs list for everyone.';
    }

    function copyKeptText(name) {
        return 'A copy of “' + String(name == null ? '' : name) + '” is saved. Reload the page to see it in the list.';
    }

    function templateLabel(on) { return on ? 'Stop sharing as a template' : 'Publish as a template'; }
    function templateTip(on) {
        return on ? 'Groups below this one stop seeing it. Copies they made stay theirs.'
            : 'Groups below this one can start from a copy. Only officers here can change it.';
    }
    function templateText(on, name, scopeName, level) {
        var n = '“' + String(name == null ? '' : name) + '”';
        if (!on) return n + ' is no longer shared as a template. Copies already made are not affected.';
        var g = String(scopeName == null ? '' : scopeName);
        return n + ' is now a template for ' + (level === 'park' ? g : g + ' and its parks') + '. Only officers here can change it.';
    }

    function thumbPhotoId(doc) {
        if (!isObj(doc) || !Array.isArray(doc.photos) || !doc.photos.length || !isObj(doc.photos[0])) return 0;
        return posInt(doc.photos[0].id);
    }

    return {
        NEXT_OPTION: NEXT_OPTION,
        nextOf: nextOf,
        duplicateTarget: duplicateTarget,
        dateText: dateText,
        nextOptionText: nextOptionText,
        deleteText: deleteText,
        copyKeptText: copyKeptText,
        templateLabel: templateLabel,
        templateTip: templateTip,
        templateText: templateText,
        thumbPhotoId: thumbPhotoId
    };
});

/* ===================================================================== */
/* The page                                                              */
/* ===================================================================== */
(function (root) {
    'use strict';
    if (typeof module === 'object' && module.exports) return;   // node: the pure core only
    if (typeof document === 'undefined' || !document.getElementById('imppd-root')) return;

    var DC = root.ImpPrintDesignsCore, PC = root.ImpPrintCore, Paint = root.ImpPrintPaint, Api = root.ImpApi;
    var Fonts = root.ImpFonts || null, BC = root.ImpBrandCore || null, Shell = root.ImpShell || null;
    var C = root.ImpConfig || {};
    var jq = root.jQuery;
    var hasDT = !!(jq && jq.fn && jq.fn.DataTable);

    function $(id) { return document.getElementById(id); }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function closest(el, sel) { return el && el.closest ? el.closest(sel) : null; }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    var statusEl = $('imppd-status'), errorEl = $('imppd-error');
    function say(el, text) {
        if (!el) return;
        if (!text) { el.hidden = true; el.innerHTML = ''; return; }
        var icon = el.classList.contains('imp-msg-error') ? 'fa-circle-exclamation' : 'fa-circle-check';
        el.innerHTML = '<i class="fas ' + icon + '" aria-hidden="true"></i><span>' + esc(text) + '</span>';
        el.hidden = false;
    }
    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            btn.setAttribute('data-was', btn.innerHTML);
            btn.disabled = true;
            // An icon-only desktop button keeps its words in .imp-btn-label (clipped on desktop, shown on touch).
            var lc = btn.classList.contains('imp-btn-icon-desk') ? ' class="imp-btn-label"' : '';
            btn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i><span' + lc + '>' + esc(label) + '</span>';
        } else {
            btn.disabled = false;
            if (btn.hasAttribute('data-was')) btn.innerHTML = btn.getAttribute('data-was');
            btn.removeAttribute('data-was');
        }
    }

    if (!DC || !Api) {
        say(errorEl, "This page couldn't start. Reload the page to try again.");
        return;
    }
    Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });
    if (Fonts && C.fontsUrl) Fonts.configure({ fontsUrl: C.fontsUrl });

    var SCOPE = String(C.scope || 'a');
    var LEVEL = SCOPE.charAt(0) === 'p' ? 'park' : (SCOPE.charAt(0) === 'k' ? 'kingdom' : 'amtgard');
    var BRAND = isObj(root.ImpBrand) ? root.ImpBrand : null;
    var BS = BRAND && isObj(BRAND.scope) ? BRAND.scope : {};
    var WORDMARK = { rank: String(BS.rank || ''), name: String(BS.name || C.scopeName || '') };
    var FILE = String(C.uir || '') + 'Imp/file/';

    var designs = {};
    (Array.isArray(C.designs) ? C.designs : []).forEach(function (d) {
        if (isObj(d) && +d.DesignId > 0) designs[+d.DesignId] = d;
    });

    /** The studio's URL for query ({design, occ}); through the shell when it is there. */
    function studioUrl(query) {
        var u = Shell && typeof Shell.url === 'function' ? Shell.url('print', query) : '';
        if (u) return u;
        var base = String(C.makeUrl || '');
        Object.keys(query).forEach(function (k) {
            if (query[k] !== undefined && query[k] !== null && query[k] !== '') base += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(String(query[k]));
        });
        return base;
    }
    function go(url) {
        if (Shell && typeof Shell.go === 'function') Shell.go(url);
        else root.location.href = url;
    }

    // ---- the table ----

    var tableEl = $('impp-designs');
    var countEl = $('imppd-n');
    var dt = null;
    if (tableEl && hasDT) {
        try {
            dt = jq(tableEl).DataTable({
                dom: 'frtip',
                autoWidth: false,
                pageLength: 25,
                lengthMenu: [[25, 50, 100, -1], [25, 50, 100, 'All']],
                order: [[3, 'desc']],
                columnDefs: [
                    { targets: 'imp-col-actions', orderable: false, searchable: false },
                    { targets: 'impp-col-when', searchable: false }
                ],
                language: {
                    search: '',
                    searchPlaceholder: 'Filter\u2026',
                    emptyTable: 'No designs yet. Make your first flyer.',
                    zeroRecords: 'No designs match.',
                    info: '_START_–_END_ of _TOTAL_',
                    infoEmpty: '',
                    infoFiltered: '(of _MAX_)'
                }
            });
            var filter = tableEl.parentNode && tableEl.parentNode.querySelector('.dataTables_filter input');
            if (filter) filter.setAttribute('aria-label', 'Filter designs');
        } catch (e) {
            dt = null;
        }
    }

    // ---- thumbnails: drawn from the doc, never stored ----

    var imgCache = {};
    function loadImage(url) {
        if (!url) return Promise.resolve(null);
        if (!imgCache[url]) {
            imgCache[url] = new Promise(function (resolve) {
                var img = new Image();
                img.decoding = 'async';
                img.onload = function () { resolve(img); };
                img.onerror = function () { resolve(null); };
                img.src = url;
            });
        }
        return imgCache[url];
    }
    var photoCache = {};
    /** {rec, img} for a placeable library photo, else null (taken down, hidden, or not reachable from here). */
    function photoFor(id) {
        if (!id) return Promise.resolve(null);
        if (!photoCache[id]) {
            photoCache[id] = Api.post('photo', { scope: SCOPE, photo_id: id }).then(function (r) {
                if (!r || !isObj(r.photo) || r.photo.CanPost === false) return null;
                var thumb = (r.urls && r.urls.thumb) || (FILE + id + '.thumb');
                return loadImage(thumb).then(function (img) { return img ? { rec: r.photo, img: img } : null; });
            }, function () { return null; });
        }
        return photoCache[id];
    }
    /** The group's mark for this ground (as Print Studio picks it), else the phoenix. */
    function badgeFor(doc) {
        var st = doc.style || {};
        var url = '';
        if (BRAND && BC && typeof BC.brandMarkFor === 'function') {
            var stops = st.fill && Array.isArray(st.fill.stops) ? st.fill.stops : [];
            var ground = st.mono ? '#ffffff' : (stops[0] || '#14285a');
            var markId = st.badge && st.badge.mark && st.badge.mark !== 'event' ? st.badge.mark : null;
            try {
                var m = BC.brandMarkFor(BRAND, ground, { print: true, mono: !!st.mono, markId: markId });
                if (m && m.file) url = String(m.file.url || m.file.master || '');
            } catch (e) { url = ''; }
        }
        return loadImage(url || String(C.phoenix || '')).then(function (img) {
            return img || (url && C.phoenix ? loadImage(String(C.phoenix)) : null);
        });
    }
    function fontsFor(doc) {
        if (!Fonts || !doc.style) return Promise.resolve();
        return Promise.all([doc.style.font, doc.style.bodyFont].map(function (k) {
            return k && Fonts.state(k) !== 'ready' ? Fonts.load(k) : null;
        }));
    }

    function paintThumb(canvas, doc, photo, badge) {
        var photos = {};
        if (photo) photos[DC.thumbPhotoId(doc)] = photo.rec;
        var ctx = {
            level: LEVEL, wordmark: WORDMARK, photos: photos, qr: null,
            badge: badge ? { w: badge.naturalWidth, h: badge.naturalHeight } : null
        };
        try {
            Paint.thumb(canvas, doc, ctx, { photo: photo ? photo.img : null, badge: badge || null });
        } catch (e) {
            canvas.classList.add('impp-dthumb-failed');
        }
    }

    function drawThumb(canvas) {
        if (canvas.getAttribute('data-drawn')) return;
        canvas.setAttribute('data-drawn', '1');
        var d = designs[+canvas.getAttribute('data-id')];
        if (!d || !PC || !Paint || !isObj(d.Doc)) { canvas.classList.add('impp-dthumb-failed'); return; }
        var dpr = Math.min(root.devicePixelRatio || 1, 2);
        canvas.width = Math.round((canvas.clientWidth || 56) * dpr);    // the box inside the border
        canvas.height = Math.round((canvas.clientHeight || 72) * dpr);
        var doc;
        try { doc = PC.normalizeDoc(d.Doc); } catch (e) { canvas.classList.add('impp-dthumb-failed'); return; }
        paintThumb(canvas, doc, null, null);   // the layout at once; the photo, mark and faces follow
        Promise.all([photoFor(DC.thumbPhotoId(doc)), badgeFor(doc), fontsFor(doc)]).then(function (got) {
            paintThumb(canvas, doc, got[0], got[1]);
        });
    }

    function allCanvases() {
        var rows = dt ? dt.rows().nodes().toArray() : (tableEl ? Array.prototype.slice.call(tableEl.tBodies[0].rows) : []);
        var out = [];
        rows.forEach(function (tr) {
            var c = tr.querySelector('canvas.impp-dthumb');
            if (c) out.push(c);
        });
        return out;
    }
    if (tableEl) {
        if ('IntersectionObserver' in root) {
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (en) {
                    if (!en.isIntersecting) return;
                    io.unobserve(en.target);
                    drawThumb(en.target);
                });
            }, { rootMargin: '200px 0px' });
            allCanvases().forEach(function (c) { io.observe(c); });
        } else {
            allCanvases().forEach(drawThumb);
        }
    }

    // ---- one inline row under a row ----

    var open = null;   // {tr, opener, row (DataTables row) | null, child (the inline <tr>), onClose?}
    function closeRow(refocus) {
        if (!open) return;
        var was = open;
        open = null;
        if (typeof was.onClose === 'function') was.onClose();
        if (was.row) was.row.child.remove();
        else if (was.child && was.child.parentNode) was.child.parentNode.removeChild(was.child);
        was.tr.classList.remove('imp-has-child');
        if (was.opener) {
            was.opener.setAttribute('aria-expanded', 'false');
            if (refocus && document.body.contains(was.opener)) was.opener.focus();
        }
    }
    /** Opens template tplId under tr; -> the form inside it. */
    function openRow(tr, opener, tplId) {
        closeRow(false);
        var tpl = $(tplId);
        if (!tpl || !tpl.content) return null;
        var holder = document.createElement('div');
        holder.className = 'impp-dchild';
        holder.appendChild(tpl.content.cloneNode(true));
        var child = null, row = null;
        if (dt) {
            row = dt.row(tr);
            row.child(holder, 'imp-child').show();
            child = tr.nextElementSibling;
        } else {
            child = document.createElement('tr');
            child.className = 'imp-child';
            var td = document.createElement('td');
            td.colSpan = tr.cells.length;
            td.appendChild(holder);
            child.appendChild(td);
            tr.parentNode.insertBefore(child, tr.nextSibling);
        }
        tr.classList.add('imp-has-child');
        if (opener) opener.setAttribute('aria-expanded', 'true');
        open = { tr: tr, opener: opener, row: row, child: child };
        return holder.querySelector('form');
    }
    function formError(form, text) { say(form && form.querySelector('.imp-msg-error'), text); }

    function setCount(n) { if (countEl) countEl.textContent = String(n); }
    function rowCount() { return dt ? dt.rows().count() : (tableEl ? tableEl.tBodies[0].rows.length : 0); }

    // ---- Rename ----

    function startRename(tr, btn, d) {
        var form = openRow(tr, btn, 'imppd-rename-tpl');
        if (!form) return;
        var input = form.querySelector('input');
        input.id = 'imppd-rename-' + d.DesignId;
        var label = form.querySelector('label');
        if (label) label.setAttribute('for', input.id);
        input.value = String(d.Name || '');
        var submit = form.querySelector('[type="submit"]');
        root.ImpSave.watch(form, submit);
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var name = input.value.trim();
            if (!name) { formError(form, 'Give the design a name.'); input.focus(); return; }
            if (name === String(d.Name || '')) { closeRow(true); return; }
            formError(form, '');
            root.ImpSave.saving(submit, true);
            Api.post('ImpPrintAjax/rename', { design_id: d.DesignId, name: name }).then(function (r) {
                var clean = String(r.name || name);
                d.Name = clean;
                var link = tr.querySelector('.impp-dname-text');
                if (link) link.textContent = clean;
                var cell = tr.querySelector('td.imp-col-name');
                if (cell) cell.setAttribute('data-order', clean);
                return root.ImpSave.done(submit, false).then(function () {
                    if (dt) dt.row(tr).invalidate('dom');
                    if (document.body.contains(form)) closeRow(true);
                    say(errorEl, '');
                    say(statusEl, 'Renamed to “' + clean + '”.');
                });
            }, function (e) {
                root.ImpSave.saving(submit, false);
                formError(form, e.message);
                input.focus();
            });
        });
        input.focus();
        input.select();
    }

    // ---- Delete ----

    function startDelete(tr, btn, d) {
        var form = openRow(tr, btn, 'imppd-del-tpl');
        if (!form) return;
        var q = form.querySelector('[data-fill="question"]');
        if (q) q.textContent = DC.deleteText(d.Name);
        var submit = form.querySelector('[type="submit"]');
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            formError(form, '');
            busy(submit, true, 'Deleting…');
            Api.post('ImpPrintAjax/delete', { design_id: d.DesignId }).then(function () {
                var name = String(d.Name || '');
                closeRow(false);
                var nextTr = tr.nextElementSibling;   // the row below, now that the inline row is gone
                delete designs[d.DesignId];
                if (dt) dt.row(tr).remove().draw(false);
                else if (tr.parentNode) tr.parentNode.removeChild(tr);
                setCount(rowCount());
                say(errorEl, '');
                say(statusEl, '“' + name + '” was deleted.');
                var focusTo = nextTr && document.body.contains(nextTr) ? nextTr.querySelector('[data-act="open"]') : null;
                if (!focusTo && dt) {
                    var first = dt.rows({ page: 'current' }).nodes()[0];
                    focusTo = first ? first.querySelector('[data-act="open"]') : null;
                }
                (focusTo || $('imppd-title')).focus();
            }, function (e) {
                busy(submit, false);
                formError(form, e.message);
                submit.focus();
            });
        });
        submit.focus();
    }

    // ---- Duplicate (for next year: on the event's next occurrence) ----

    function startDuplicate(tr, btn, d) {
        closeRow(false);
        say(errorEl, '');
        busy(btn, true, 'Copying…');
        Api.post('ImpPrintAjax/duplicate', { scope: SCOPE, design_id: d.DesignId }).then(function (reply) {
            busy(btn, false);
            var plain = DC.duplicateTarget(reply, false);
            if (!plain) { say(errorEl, 'Something went wrong. Please try again.'); btn.focus(); return; }
            var next = DC.nextOf(reply);
            if (!next) { go(studioUrl(plain)); return; }
            var form = openRow(tr, btn, 'imppd-dup-tpl');
            if (!form) { go(studioUrl(plain)); return; }
            // The copy is already saved: however this row closes without opening
            // it (Escape, Duplicate again, another row's action, a redraw), say so,
            // so nobody duplicates again thinking nothing happened.
            open.onClose = function () { say(statusEl, DC.copyKeptText(d.Name)); };
            var saved = form.querySelector('[data-fill="saved"]');
            if (saved) saved.textContent = 'A copy of “' + String(d.Name || '') + '” is saved here.';
            var box = form.querySelector('[data-fill="next"]');
            box.checked = true;
            box.id = 'imppd-next-' + d.DesignId;
            var text = form.querySelector('[data-fill="next-text"]');
            if (text) text.textContent = DC.nextOptionText(next.start);
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                go(studioUrl(DC.duplicateTarget(reply, box.checked)));
            });
            form.querySelector('[type="submit"]').focus();
        }, function (e) {
            busy(btn, false);
            say(errorEl, e.message);
            btn.focus();
        });
    }

    // ---- Publish as a template / Stop sharing (officers) ----

    function toggleTemplate(tr, btn, d) {
        closeRow(false);
        say(errorEl, '');
        var on = !d.IsTemplate;
        busy(btn, true, on ? 'Publishing…' : 'Stopping…');
        Api.post('ImpPrintAjax/template', { design_id: d.DesignId, on: on ? 1 : 0 }).then(function (r) {
            busy(btn, false);
            d.IsTemplate = r.is_template === true;
            btn.setAttribute('aria-pressed', d.IsTemplate ? 'true' : 'false');
            btn.setAttribute('data-tip', DC.templateTip(d.IsTemplate));
            var label = btn.querySelector('.imp-btn-label') || btn.querySelector('span');
            if (label) label.textContent = DC.templateLabel(d.IsTemplate);
            var main = tr.querySelector('.impp-dname-main');
            var badge = tr.querySelector('.impp-dtemplate');
            if (d.IsTemplate && !badge && main) {
                badge = document.createElement('span');
                badge.className = 'imp-badge imp-badge-wait impp-dtemplate';
                badge.setAttribute('data-tip', 'Parks and groups below this one can start from a copy');
                badge.innerHTML = '<i class="fas fa-layer-group" aria-hidden="true"></i>Template';
                main.appendChild(badge);
            } else if (!d.IsTemplate && badge) {
                badge.parentNode.removeChild(badge);
            }
            if (dt) dt.row(tr).invalidate('dom');
            say(statusEl, DC.templateText(d.IsTemplate, d.Name, C.scopeName, LEVEL));
            btn.focus();
        }, function (e) {
            busy(btn, false);
            say(errorEl, e.message);
            btn.focus();
        });
    }

    // ---- events ----

    if (tableEl) {
        tableEl.addEventListener('click', function (e) {
            var btn = closest(e.target, 'button[data-act]');
            if (!btn || !tableEl.contains(btn)) return;
            var act = btn.getAttribute('data-act');
            if (act === 'cancel') { closeRow(true); return; }
            if (act === 'stay') {
                // The copy is saved; reload so it shows in the list.
                closeRow(false);
                root.location.reload();
                return;
            }
            var tr = closest(btn, 'tr[data-id]');
            var d = tr ? designs[+tr.getAttribute('data-id')] : null;
            if (!d) return;
            if (open && open.tr === tr && open.opener === btn) { closeRow(true); return; }
            if (act === 'rename') startRename(tr, btn, d);
            else if (act === 'delete') startDelete(tr, btn, d);
            else if (act === 'duplicate') startDuplicate(tr, btn, d);
            else if (act === 'template') toggleTemplate(tr, btn, d);
        });
        tableEl.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' || !open || !closest(e.target, 'tr.imp-child')) return;
            e.preventDefault();
            closeRow(true);
        });
        if (dt) {
            // A redraw (sort, filter, page) drops the inline row's place; close it.
            jq(tableEl).on('order.dt search.dt page.dt', function () { closeRow(false); });
        }
    }
})(typeof window !== 'undefined' ? window : this);
