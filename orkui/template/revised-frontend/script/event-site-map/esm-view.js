/*
 * EvSiteMapView: the Map tab's site map for everyone (spec 6.8).
 *
 * Draws markers over the picture from EvConfig.siteMap, places each marker's label
 * with EvSiteMapCore.placeLabel, zooms by resizing the stage, opens the marker
 * popover, and owns the places list. Geometry lives in esm-core.js; place names
 * and keys come from EvBoardCore (the schedule board's place index).
 *
 * Contract with the editor (esm-edit.js): whoever changes markers REPLACES
 * EvConfig.siteMap.pois with a new array and dispatches 'esm:changed' on document;
 * this file re-renders on it. User text only ever goes in through textContent.
 */
(function (win) {
    'use strict';
    if (!win.EvConfig || !win.EvConfig.siteMap) return;   // a config flag, never getElementById

    var Core = win.EvSiteMapCore;
    var Board = win.EvBoardCore;
    var doc = win.document;
    if (!Core || !Board) return;

    // Two-finger pinch zoom ships OFF: it was never tried on a real phone, and the touch-action it sets takes
    // the browser's own page zoom away over a map that can fill the screen. While false, bindPinch returns before
    // it sets touch-action or adds a single listener. Flip to true only after trying it on real devices.
    var PINCH_ENABLED = false;
    var PAD = 16;                      // the stage's frame, in px
    var MAX_ITEMS = 6;                  // schedule items the popover lists
    var RING_MS = 3000;
    var PHONE_QUERY = '(max-width: 700px)';
    var DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    var FALLBACK_ICON = { key: 'shape-pin', fa: 'fa-location-dot', style: 'glyph', anchor: 'bottom', color: '#c0392b' };

    var els = {};                       // root, viewport, stage, img, list, ... (looked up each render)
    var curZ = 1;                       // the zoom factor the user last chose
    var fitMode = true;                 // the view follows Fit until the user zooms
    var openPoiId = null;               // the marker whose popover is open
    var ringTimer = null;
    var rafId = 0;
    var pendingIds = null;              // null = all; else { id: true }
    var pendingAll = false;
    var suppressChanged = false;
    var lastWheel = 0;
    var observer = null;
    var observedStage = null;           // the nodes the observer is attached to
    var observedViewport = null;
    var firstRenderDone = false;
    var resizeRaf = 0;
    var TOP_BAR = 48;                   // the site's fixed menu, in px

    function cfg() { return win.EvConfig.siteMap || {}; }
    function pois() { return Array.isArray(cfg().pois) ? cfg().pois : []; }
    function catalogue() { return cfg().catalogue && cfg().catalogue.groups ? cfg().catalogue : null; }
    function reduced() { return !!(win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches); }

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function lookup() {
        els.root = doc.getElementById('esm-root');
        els.viewport = doc.getElementById('esm-viewport');
        els.stage = doc.getElementById('esm-stage');
        els.img = doc.getElementById('esm-img');
        els.list = doc.getElementById('esm-markers');
        els.places = doc.getElementById('esm-places');
        els.popover = doc.getElementById('esm-popover');
        els.live = doc.getElementById('esm-live');
        return els;
    }

    // ---- The catalogue ----------------------------------------------------------

    function iconDef(key) {
        var cat = catalogue();
        if (!cat) return null;
        var pin = null;
        for (var g = 0; g < cat.groups.length; g++) {
            var icons = cat.groups[g].icons || [];
            for (var i = 0; i < icons.length; i++) {
                if (icons[i].key === key) return icons[i];
                if (icons[i].key === 'shape-pin') pin = icons[i];
            }
        }
        return pin || FALLBACK_ICON;     // an unknown key draws as the pin
    }

    function colorHex(colorKey) {
        var cat = catalogue();
        if (!cat || !colorKey || !cat.colors) return '';
        for (var i = 0; i < cat.colors.length; i++) if (cat.colors[i].key === colorKey) return cat.colors[i].hex;
        return '';
    }

    function fillFor(def, colorKey) { return colorHex(colorKey) || def.color; }

    // The marker's pin: the same markup in the viewer, the picker (T9) and the schedule (T10).
    function iconHtml(iconKey, colorKey) {
        var def = iconDef(iconKey) || FALLBACK_ICON;
        return '<span class="esm-pin esm-pin--' + esc(def.style) + '" style="--esm-fill:' + esc(fillFor(def, colorKey)) +
            '"><i class="fas ' + esc(def.fa) + '" aria-hidden="true"></i></span>';
    }

    // ---- Places and the schedule ---------------------------------------------------

    function schedule() { return Array.isArray(win.EvConfig.schedule) ? win.EvConfig.schedule : []; }

    function places() { return Board.placesFromPois(pois()); }

    function placeIdx() {
        var seen = Object.create(null), locs = [];
        schedule().forEach(function (it) {
            var l = String(it.Location || '').trim();
            if (l && !seen[l]) { seen[l] = true; locs.push(l); }
        });
        return Board.placeIndex(places(), locs);
    }

    function placeByName(name) {
        var list = places();
        for (var i = 0; i < list.length; i++) if (list[i].name === name) return list[i];
        return null;
    }

    // {name, key, icon, color, poiIds} for a map place (by name or any alias), else null.
    function placeFor(text) {
        var key = Board.placeKey(text);
        if (!key) return null;
        var e = placeIdx().map[key];
        if (!e || !e.onMap) return null;
        var pl = placeByName(e.name);
        return pl ? { name: pl.name, key: pl.key, icon: pl.icon, color: pl.color, poiIds: pl.poiIds.slice() } : null;
    }

    function parseStart(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(s || ''));
        if (!m) return null;
        return { y: +m[1], mo: +m[2], d: +m[3], h: +m[4], mi: +m[5] };
    }

    // 'Sat 4:00 PM', as the schedule list prints it.
    function timeText(s) {
        var p = parseStart(s);
        if (!p) return '';
        var dow = DAYS[new Date(p.y, p.mo - 1, p.d).getDay()];
        var h12 = p.h % 12 === 0 ? 12 : p.h % 12;
        return dow + ' ' + h12 + ':' + (p.mi < 10 ? '0' : '') + p.mi + ' ' + (p.h < 12 ? 'AM' : 'PM');
    }

    // Schedule items held at a place, soonest first (a place's name or any alias counts).
    function itemsFor(place) {
        var idx = placeIdx().map;
        return schedule().filter(function (it) {
            var e = idx[Board.placeKey(it.Location || '')];
            return e && e.onMap && e.name === place.name;
        }).sort(function (a, b) {
            return String(a.StartTime) < String(b.StartTime) ? -1 : String(a.StartTime) > String(b.StartTime) ? 1 : 0;
        });
    }

    function placeOfPoi(poi) {
        var k = Board.placeKey(poi.label);
        var list = places();
        for (var i = 0; i < list.length; i++) if (list[i].key === k) return list[i];
        return null;
    }

    function countText(n) { return n + ' schedule item' + (n === 1 ? '' : 's') + ' here'; }

    // ---- Markers -----------------------------------------------------------------

    function markerEl(id) {
        return els.list ? els.list.querySelector('.esm-poi[data-id="' + (+id) + '"]') : null;
    }

    function buildMarker(poi) {
        var li = doc.createElement('li');
        li.className = 'esm-poi';
        li.setAttribute('data-id', String(poi.id));
        var btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = 'esm-marker';
        var pin = doc.createElement('span');          // replaced by fillMarker with the icon markup
        btn.appendChild(pin);
        var label = doc.createElement('span');
        label.className = 'esm-label';
        btn.appendChild(label);
        var desc = doc.createElement('span');
        desc.className = 'esm-sr';
        li.appendChild(btn);
        li.appendChild(desc);
        return li;
    }

    function fillMarker(li, poi) {
        var def = iconDef(poi.icon) || FALLBACK_ICON;
        var btn = li.querySelector('.esm-marker');
        var descId = 'esm-poi-' + poi.id + '-desc';
        li.style.left = poi.x + '%';
        li.style.top = poi.y + '%';
        li.style.zIndex = String(Math.round(poi.y * 10));
        btn.setAttribute('data-anchor', def.anchor === 'bottom' ? 'bottom' : 'center');
        btn.setAttribute('aria-describedby', descId);
        var pinHost = btn.firstElementChild;
        var wanted = 'esm-pin esm-pin--' + def.style;
        if (!pinHost || pinHost.className !== wanted || pinHost.getAttribute('data-icon') !== def.fa) {
            var tmp = doc.createElement('div');
            tmp.innerHTML = iconHtml(poi.icon, poi.color);          // catalogue values only, never user text
            var fresh = tmp.firstElementChild;
            fresh.setAttribute('data-icon', def.fa);
            btn.replaceChild(fresh, pinHost);
            pinHost = fresh;
        }
        pinHost.style.setProperty('--esm-fill', fillFor(def, poi.color));
        btn.querySelector('.esm-label').textContent = String(poi.label);
        var desc = li.querySelector('.esm-sr');
        desc.id = descId;
        var pl = placeOfPoi(poi);
        desc.textContent = countText(pl ? itemsFor(pl).length : 0);
    }

    function renderMarker(poi) {
        if (!lookup().list) return null;
        var li = markerEl(poi.id);
        if (!li) {
            li = buildMarker(poi);
            els.list.appendChild(li);
        }
        fillMarker(li, poi);
        placeLabels([poi.id]);
        return li;
    }

    function removeMarker(id) {
        var li = markerEl(id);
        if (li && li.parentNode) li.parentNode.removeChild(li);
        if (openPoiId === +id) closePopover(false);
    }

    // Read every size first, then write every transform, in one animation frame.
    function placeLabels(ids) {
        if (ids && !pendingAll) {
            pendingIds = pendingIds || {};
            ids.forEach(function (id) { pendingIds[id] = true; });
        } else {
            pendingAll = true;
            pendingIds = null;
        }
        if (rafId) return;
        rafId = win.requestAnimationFrame(function () {
            rafId = 0;
            var all = pendingAll, set = pendingIds;
            pendingAll = false; pendingIds = null;
            runPlacement(all, set);
        });
    }

    function runPlacement(all, set) {
        if (!lookup().list || !els.img) return;
        var W = els.img.clientWidth, H = els.img.clientHeight;
        if (!W || !H) return;                                    // hidden tab or not loaded yet
        els.list.style.setProperty('--esm-w', W + 'px');
        var nodes = all ? Array.prototype.slice.call(els.list.querySelectorAll('.esm-poi'))
            : Object.keys(set || {}).map(markerEl).filter(Boolean);
        var jobs = nodes.map(function (li) {                     // reads
            var pin = li.querySelector('.esm-pin'), label = li.querySelector('.esm-label');
            var btn = li.querySelector('.esm-marker');
            var p = poiById(+li.getAttribute('data-id'));
            if (!pin || !label || !p) return null;
            return {
                label: label, p: p, iw: pin.offsetWidth, ih: pin.offsetHeight, lw: label.offsetWidth, lh: label.offsetHeight,
                anchor: btn.getAttribute('data-anchor') === 'bottom' ? 'bottom' : 'center'
            };
        });
        jobs.forEach(function (j) {                              // writes
            if (!j) return;
            var ax = j.p.x / 100 * W, ay = j.p.y / 100 * H;
            var r = Core.placeLabel({ W: W, H: H, ax: ax, ay: ay, iw: j.iw, ih: j.ih, anchor: j.anchor, lw: j.lw, lh: j.lh });
            j.label.style.transform = 'translate(' + (r.left - ax) + 'px,' + (r.top - ay) + 'px)';
        });
    }

    function poiById(id) {
        var list = pois();
        for (var i = 0; i < list.length; i++) if (+list[i].id === id) return list[i];
        return null;
    }

    // ---- Zoom --------------------------------------------------------------------

    function viewportMaxHeight() {
        var mh = parseFloat(win.getComputedStyle(els.viewport).maxHeight);
        return mh > 0 ? mh : win.innerHeight * 0.75;
    }

    function fitValue() {
        var m = cfg().map;
        if (!els.viewport || !m || !m.width || !m.height) return 1;
        var vw = els.viewport.clientWidth;
        return vw ? Core.fitZoom(vw, viewportMaxHeight(), m.width, m.height, PAD) : 1;
    }

    function zoom() {
        if (!els.viewport || !els.stage) return 1;
        var vw = els.viewport.clientWidth;
        return vw ? els.stage.offsetWidth / vw : 1;
    }

    function setZoom(z, fx, fy, asFit) {
        if (!lookup().viewport || !els.stage) return;
        var vw = els.viewport.clientWidth;
        if (!vw) return;
        var z0 = zoom();
        var fit = fitValue();
        z = Math.max(Math.min(fit, 1), Math.min(4, z));
        if (fx == null) fx = vw / 2;
        if (fy == null) fy = els.viewport.clientHeight / 2;
        var sl = Core.zoomScroll(els.viewport.scrollLeft, fx, z0, z, PAD);
        var st = Core.zoomScroll(els.viewport.scrollTop, fy, z0, z, PAD);
        fitMode = !!asFit;
        curZ = z;
        els.stage.style.width = Math.abs(z - 1) < 1e-6 ? '' : Math.round(z * vw) + 'px';
        els.viewport.scrollLeft = Math.max(0, sl);
        els.viewport.scrollTop = Math.max(0, st);
        syncZoomButtons();
        placeLabels();
        positionPopover();
    }

    // Zoom in and out are off when they would do nothing. A focused button that goes off passes focus to the map.
    function syncZoomButtons() {
        var lo = Math.min(fitValue(), 1);
        [['in', 1], ['out', -1]].forEach(function (d) {
            var b = doc.querySelector('#esm-toolbar [data-esm-zoom="' + d[0] + '"]');
            if (!b) return;
            var off = !Core.canStep(curZ, d[1], lo), had = doc.activeElement === b;
            b.disabled = off;
            if (off && had) els.viewport.focus({ preventScroll: true });
        });
    }

    function zoomTo(z, fx, fy) { setZoom(z, fx, fy, false); }

    function zoomFit() { setZoom(fitValue(), null, null, true); }

    function zoomStep(dir, fx, fy) {
        // Step from the logical zoom, not the pixel-rounded one, whenever they still agree.
        var measured = zoom();
        var base = Math.abs(curZ - measured) / measured < 0.01 ? curZ : measured;
        setZoom(Core.nextZoom(base, dir), fx, fy, false);
    }

    // After the viewport or the stage changes size: keep Fit fitted, redo label placement.
    function onResize() {
        if (!lookup().viewport || !els.stage) return;
        var vw = els.viewport.clientWidth;
        if (vw) {
            var target = fitMode ? fitValue() : curZ;      // keep the same zoom factor as the view's width changes
            var w = Math.abs(target - 1) < 1e-6 ? '' : Math.round(target * vw) + 'px';
            if (els.stage.style.width !== w) els.stage.style.width = w;
            if (fitMode) curZ = target;
            syncZoomButtons();
        }
        placeLabels();
        positionPopover();
    }

    function bindZoomControls() {
        var tb = doc.getElementById('esm-toolbar');
        if (!tb || tb.getAttribute('data-bound')) return;
        tb.setAttribute('data-bound', '1');
        tb.addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-esm-zoom]') : null;
            if (!b) return;
            var k = b.getAttribute('data-esm-zoom');
            if (k === 'fit') zoomFit();
            else zoomStep(k === 'in' ? 1 : -1);
        });
    }

    function isEditing() { return !!(els.root && els.root.classList.contains('esm-editing')); }

    function bindViewport() {
        var vp = els.viewport;
        if (!vp || vp.getAttribute('data-bound')) return;
        vp.setAttribute('data-bound', '1');
        vp.addEventListener('wheel', function (e) {
            if (!(e.ctrlKey || e.metaKey)) return;                 // plain wheel scrolls the page / the view
            e.preventDefault();
            var now = Date.now();
            if (now - lastWheel < 120) return;
            lastWheel = now;
            var r = vp.getBoundingClientRect();
            zoomStep(e.deltaY < 0 ? 1 : -1, e.clientX - r.left, e.clientY - r.top);
        }, { passive: false });
        vp.addEventListener('dblclick', function (e) {
            if (isEditing() || (e.target.closest && e.target.closest('.esm-marker'))) return;
            var r = vp.getBoundingClientRect();
            var z = zoom();
            if (z >= 4 - 1e-6) zoomFit();
            else zoomStep(1, e.clientX - r.left, e.clientY - r.top);
        });
        vp.addEventListener('scroll', positionPopover, { passive: true });
        bindPinch(vp);
    }

    // ---- Pinch to zoom (touch only; set PINCH_ENABLED false to switch it off) ------
    //
    // Two simultaneous touch pointers on the viewport scale the zoom by the ratio of their
    // distances, keeping the midpoint put (Core.zoomScroll via setZoom). Mouse and pen are
    // ignored; one finger is untouched (browser pan / editor drag / tap). touch-action is set
    // on the viewport only, so the rest of the page still pinch-zooms. Listeners never
    // preventDefault or stop propagation, so esm-edit.js sees every event as before.

    function pinchScale(z0, d0, d) { return d0 > 0 ? z0 * d / d0 : z0; }

    function bindPinch(vp) {
        if (!PINCH_ENABLED || !win.PointerEvent) return;
        vp.style.touchAction = 'pan-x pan-y';        // pan yes; the browser's own pinch-zoom no
        var pts = {};                                // pointerId -> { x, y } (client coords), touch only
        var g = null;                                // { ids, z0, d0, mx, my } while pinching
        var raf = 0, lastEnd = 0;

        function two() {
            var ids = Object.keys(pts);
            return ids.length === 2 ? ids : null;
        }
        function measure(ids) {
            var a = pts[ids[0]], b = pts[ids[1]];
            return { d: Math.sqrt(Math.pow(a.x - b.x, 2) + Math.pow(a.y - b.y, 2)), mx: (a.x + b.x) / 2, my: (a.y + b.y) / 2 };
        }
        function begin() {
            var ids = two();
            if (!ids) return;
            var m = measure(ids);
            if (m.d < 10) return;                    // fingers on top of each other: no usable baseline
            g = { ids: ids, z0: zoom(), d0: m.d, mx: m.mx, my: m.my };
        }
        function apply() {
            raf = 0;
            if (!g) return;
            var m = measure(g.ids);
            var r = vp.getBoundingClientRect();
            var dx = g.mx - m.mx, dy = g.my - m.my;  // the fingers dragged: follow them
            g.mx = m.mx; g.my = m.my;
            setZoom(pinchScale(g.z0, g.d0, m.d), m.mx - r.left, m.my - r.top, false);
            vp.scrollLeft = Math.max(0, vp.scrollLeft + dx);
            vp.scrollTop = Math.max(0, vp.scrollTop + dy);
        }
        function drop(e) {
            if (!pts[e.pointerId]) return;
            delete pts[e.pointerId];
            if (g) {
                g = null;
                lastEnd = Date.now();
                if (raf) { win.cancelAnimationFrame(raf); raf = 0; }
            }
        }

        vp.addEventListener('pointerdown', function (e) {
            if (e.pointerType !== 'touch') return;
            // In edit mode a finger on a marker drags it; only the picture pinches.
            if (isEditing() && e.target.closest && e.target.closest('.esm-marker')) return;
            pts[e.pointerId] = { x: e.clientX, y: e.clientY };
            if (!g) begin();
        });
        vp.addEventListener('pointermove', function (e) {
            if (!pts[e.pointerId]) return;
            pts[e.pointerId].x = e.clientX; pts[e.pointerId].y = e.clientY;
            if (g && !raf) raf = win.requestAnimationFrame(apply);   // coalesce: one relayout per frame
        });
        vp.addEventListener('pointerup', drop);
        vp.addEventListener('pointercancel', drop);   // the browser took the gesture (e.g. a pan): stop pinching
        // The lift that ends a pinch must not count as a tap/click on whatever is under the finger.
        vp.addEventListener('click', function (e) {
            if (Date.now() - lastEnd < 350) { e.stopPropagation(); e.preventDefault(); }
        }, true);
    }

    // ---- Popover -----------------------------------------------------------------

    function closePopover(refocus) {
        var pop = els.popover;
        var id = openPoiId;
        openPoiId = null;
        if (pop) { pop.hidden = true; pop.textContent = ''; }
        if (refocus && id != null) {
            var li = markerEl(id);
            var b = li && li.querySelector('.esm-marker');
            if (b) b.focus();
        }
    }

    function positionPopover() {
        var pop = els.popover;
        if (!pop || pop.hidden || openPoiId == null || !els.root) return;
        var li = markerEl(openPoiId);
        var pin = li && li.querySelector('.esm-pin');
        if (!pin) return;
        var rr = els.root.getBoundingClientRect(), pr = pin.getBoundingClientRect();
        var w = pop.offsetWidth, h = pop.offsetHeight;
        var left = pr.right - rr.left + 8;
        if (left + w > rr.width - 4) left = pr.left - rr.left - w - 8;
        left = Math.max(4, Math.min(left, rr.width - w - 4));
        var top = Core.popoverTop({ pinTop: pr.top, rootTop: rr.top, rootH: rr.height, h: h, winTop: TOP_BAR, winH: win.innerHeight });
        pop.style.left = left + 'px';
        pop.style.top = top + 'px';
    }

    function openPopover(poi, focusIn) {
        var pop = lookup().popover;
        if (!pop) return;
        var pl = placeOfPoi(poi);
        var items = pl ? itemsFor(pl) : [];
        pop.textContent = '';
        var title = doc.createElement('p');
        title.className = 'esm-pop-title';
        title.textContent = String(poi.label);
        pop.appendChild(title);
        var sub = doc.createElement('p');
        sub.className = 'esm-pop-sub';
        sub.textContent = 'On the schedule here';
        pop.appendChild(sub);
        if (!items.length) {
            var none = doc.createElement('p');
            none.className = 'esm-pop-none';
            none.textContent = 'Nothing scheduled here.';
            pop.appendChild(none);
        } else {
            var ul = doc.createElement('ul');
            ul.className = 'esm-pop-list';
            items.slice(0, MAX_ITEMS).forEach(function (it) {
                var row = doc.createElement('li');
                var b = doc.createElement('button');
                b.type = 'button';
                b.className = 'esm-pop-item';
                b.setAttribute('data-schedule-id', String(it.EventScheduleId));
                var t = doc.createElement('span');
                t.className = 'esm-pop-time';
                t.textContent = timeText(it.StartTime);
                b.appendChild(t);
                b.appendChild(doc.createTextNode(String(it.Title || '')));
                row.appendChild(b);
                ul.appendChild(row);
            });
            pop.appendChild(ul);
            if (items.length > MAX_ITEMS) {
                var more = doc.createElement('p');
                more.className = 'esm-pop-more';
                more.textContent = 'and ' + (items.length - MAX_ITEMS) + ' more';
                pop.appendChild(more);
            }
        }
        openPoiId = +poi.id;
        pop.hidden = false;
        positionPopover();
        if (focusIn) {                       // only for a user action; showPlace and re-renders never steal focus
            var first = pop.querySelector('.esm-pop-item');
            if (first) first.focus();
            else { pop.tabIndex = -1; pop.focus(); }
        }
    }

    function gotoScheduleItem(id) {
        closePopover(false);
        if (typeof win.evShowTab === 'function') {
            win.evShowTab(doc.querySelector('[data-tab="ev-tab-schedule"]'), 'ev-tab-schedule');
        }
        win.setTimeout(function () {
            var row = doc.getElementById('ev-schedule-row-' + id);
            // The row only exists in the list view's first day; if it is absent or hidden, stay on the Schedule tab.
            if (row && row.scrollIntoView && row.getClientRects().length) row.scrollIntoView({ block: 'center', behavior: reduced() ? 'auto' : 'smooth' });
        }, 0);
    }

    function bindPopover() {
        if (!els.root || els.root.getAttribute('data-esm-bound')) return;
        els.root.setAttribute('data-esm-bound', '1');
        els.root.addEventListener('click', function (e) {
            var item = e.target.closest ? e.target.closest('.esm-pop-item') : null;
            if (item) { gotoScheduleItem(item.getAttribute('data-schedule-id')); return; }
            var row = e.target.closest ? e.target.closest('.esm-place-row') : null;
            if (row) { showPlace(row.getAttribute('data-place')); return; }
            var mk = e.target.closest ? e.target.closest('.esm-poi') : null;
            if (mk && !isEditing()) {
                var id = +mk.getAttribute('data-id');
                if (openPoiId === id) { closePopover(true); return; }
                var poi = poiById(id);
                if (poi) openPopover(poi, true);
            }
        });
    }

    // ---- Places list and the picture ------------------------------------------------

    function renderPlaces() {
        var host = lookup().places;
        var list = places();
        if (!els.stage) return;
        if (!list.length) { if (host) host.hidden = true; return; }
        if (!host) {
            host = doc.createElement('details');
            host.id = 'esm-places';
            host.className = 'esm-places';
            host.open = !(win.matchMedia && win.matchMedia(PHONE_QUERY).matches);
            els.viewport.parentNode.insertBefore(host, els.viewport.nextSibling);
            els.places = host;
        }
        host.hidden = false;
        if (!firstRenderDone && win.matchMedia && win.matchMedia(PHONE_QUERY).matches) host.open = false;
        var sum = host.querySelector('summary') || host.appendChild(doc.createElement('summary'));
        sum.textContent = 'Places on this map (' + list.length + ')';
        var wrap = host.querySelector('.esm-place-list');
        if (!wrap) { wrap = doc.createElement('div'); wrap.className = 'esm-place-list'; host.appendChild(wrap); }
        wrap.textContent = '';
        list.forEach(function (pl) {
            var b = doc.createElement('button');
            b.type = 'button';
            b.className = 'esm-place-row';
            b.setAttribute('data-place', pl.name);
            var host2 = doc.createElement('div');
            host2.innerHTML = iconHtml(pl.icon, pl.color);
            var pin = host2.firstElementChild;
            pin.className += ' esm-pin--inline';
            b.appendChild(pin);
            var nm = doc.createElement('span');
            nm.className = 'esm-place-name';
            nm.textContent = pl.name;
            b.appendChild(nm);
            var ct = doc.createElement('span');
            ct.className = 'esm-place-count';
            ct.textContent = String(itemsFor(pl).length);
            b.appendChild(ct);
            wrap.appendChild(b);
        });
    }

    // The schedule changed: redraw what counts or lists its items. The markers stay put (one may be being dragged).
    function onSchedule() {
        if (!lookup().root || !cfg().map || !els.list) return;
        renderPlaces();
        pois().forEach(function (p) {
            var li = markerEl(p.id), pl = li && placeOfPoi(p);
            if (li) li.querySelector('.esm-sr').textContent = countText(pl ? itemsFor(pl).length : 0);
        });
        var open = openPoiId != null && poiById(openPoiId);
        if (open) openPopover(open, false);
    }

    function ensureViewport() {
        var m = cfg().map;
        lookup();
        if (!els.root) return false;
        if (!m) {
            unobserve();                                    // the observed nodes are about to go; a later upload builds new ones
            if (els.viewport) els.viewport.parentNode.removeChild(els.viewport);
            if (els.places && els.places.parentNode) els.places.parentNode.removeChild(els.places);
            var tb0 = doc.getElementById('esm-toolbar');
            if (tb0) tb0.hidden = true;
            lookup();
            return false;
        }
        if (!els.viewport) {
            var vp = doc.createElement('div');
            vp.id = 'esm-viewport'; vp.className = 'esm-viewport'; vp.tabIndex = 0;
            vp.setAttribute('role', 'region'); vp.setAttribute('aria-label', 'Site map, scrollable');
            var st = doc.createElement('div'); st.id = 'esm-stage'; st.className = 'esm-stage';
            var img = doc.createElement('img'); img.id = 'esm-img'; img.className = 'esm-img';
            var ul = doc.createElement('ul'); ul.id = 'esm-markers'; ul.className = 'esm-markers';
            st.appendChild(img); st.appendChild(ul); vp.appendChild(st);
            var anchor = doc.getElementById('esm-empty') || doc.getElementById('esm-editbar');
            if (anchor && anchor.parentNode === els.root) els.root.insertBefore(vp, anchor.nextSibling);
            else els.root.appendChild(vp);
            var tb = doc.getElementById('esm-toolbar');
            if (tb) tb.hidden = false;
            lookup();
        }
        var ver = m.version + '|' + m.url + '|' + (m.smallUrl || '');
        if (els.img.getAttribute('data-ver') !== ver) {
            els.img.setAttribute('data-ver', ver);
            els.img.width = m.width; els.img.height = m.height;
            if (m.smallUrl) {
                els.img.setAttribute('srcset', m.smallUrl + ' 1200w, ' + m.url + ' ' + m.width + 'w');
                els.img.setAttribute('sizes', '100vw');
            } else {
                els.img.removeAttribute('srcset'); els.img.removeAttribute('sizes');
            }
            els.img.addEventListener('error', function onErr() {
                els.img.removeEventListener('error', onErr);      // one shot: no loop
                if (els.img.getAttribute('srcset')) {
                    els.img.removeAttribute('srcset');
                    els.img.removeAttribute('sizes');
                    els.img.src = cfg().map ? cfg().map.url : els.img.src;   // the master
                }
            });
            els.img.src = m.url;
            els.img.alt = 'Site map of ' + (win.EvConfig.eventName || 'the event');
        }
        return true;
    }

    // Full render from EvConfig.siteMap: same markup as the server's, built here.
    function render() {
        if (!lookup().root) return;
        var hasPicture = ensureViewport();
        bindZoomControls();
        bindPopover();
        if (hasPicture) {
            bindViewport();
            observe();
            if (catalogue()) {
                var want = Core.tabOrder(pois());
                var seen = {};
                var prev = null;
                want.forEach(function (id) {
                    var p = poiById(id);
                    var li = markerEl(id) || buildMarker(p);
                    fillMarker(li, p);
                    var at = prev ? prev.nextSibling : els.list.firstChild;
                    if (li !== at) els.list.insertBefore(li, at);
                    seen[id] = true;
                    prev = li;
                });
                Array.prototype.slice.call(els.list.querySelectorAll('.esm-poi')).forEach(function (li) {
                    if (!seen[li.getAttribute('data-id')]) removeMarker(li.getAttribute('data-id'));
                });
            }
            renderPlaces();
            if (openPoiId != null) {
                var op = poiById(openPoiId);
                if (op) openPopover(op, false); else closePopover(false);
            }
            onResize();
            placeLabels();
        }
        firstRenderDone = true;
    }

    function unobserve() {
        if (observer) observer.disconnect();
        if (resizeRaf) { win.cancelAnimationFrame(resizeRaf); resizeRaf = 0; }
        observer = null;
        observedStage = observedViewport = null;
    }

    // Observe the CURRENT stage and viewport; when they were rebuilt (remove, then upload) re-attach to the new nodes.
    function observe() {
        if (!els.stage || !els.viewport || !win.ResizeObserver) return;
        if (observer && observedStage === els.stage && observedViewport === els.viewport) return;
        unobserve();
        // In the next frame: onResize sizes the stage this observer watches, which the browser reports as a loop error.
        observer = new win.ResizeObserver(function () {
            if (!resizeRaf) resizeRaf = win.requestAnimationFrame(function () { resizeRaf = 0; onResize(); });
        });
        observer.observe(els.stage);
        observer.observe(els.viewport);
        observedStage = els.stage;
        observedViewport = els.viewport;
    }

    // ---- Showing a place ----------------------------------------------------------

    function showMapTab() {
        var li = doc.querySelector('[data-tab="ev-tab-map"]');
        if (li && typeof win.evShowTab === 'function') win.evShowTab(li, 'ev-tab-map');
    }

    function showPlace(name) {
        var pl = placeFor(name);
        if (!pl || !lookup().list) return false;
        showMapTab();
        closePopover(false);
        var ids = pl.poiIds;
        win.requestAnimationFrame(function () {
            var first = markerEl(ids[0]);
            if (first && first.scrollIntoView) {
                first.scrollIntoView({ block: 'center', inline: 'center', behavior: reduced() ? 'auto' : 'smooth' });
            }
            Array.prototype.forEach.call(els.list.querySelectorAll('.esm-ring'), function (n) { n.classList.remove('esm-ring'); });
            ids.forEach(function (id) { var li = markerEl(id); if (li) li.classList.add('esm-ring'); });
            win.clearTimeout(ringTimer);
            ringTimer = win.setTimeout(function () {
                Array.prototype.forEach.call(els.list.querySelectorAll('.esm-ring'), function (n) { n.classList.remove('esm-ring'); });
            }, RING_MS);
        });
        announce(pl.name + ' on the map');
        return true;
    }

    // ---- Public odds and ends --------------------------------------------------------

    function setMode(mode) {
        if (!lookup().root) return;
        var edit = mode === 'edit';
        els.root.classList.toggle('esm-editing', edit);
        if (edit) closePopover(false);
        doc.dispatchEvent(new win.CustomEvent('esm:mode', { detail: { mode: edit ? 'edit' : 'view' } }));
    }

    function announce(text) {
        var live = lookup().live;
        if (!live) return;
        live.textContent = '';
        win.requestAnimationFrame(function () { live.textContent = String(text); });
    }

    // Re-read the page's #esm-data (a fresh fetch of this URL), swap it in, redraw, tell the others.
    function refresh() {
        return win.fetch(win.location.href, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.text(); })
            .then(function (html) {
                var d = new win.DOMParser().parseFromString(html, 'text/html');
                var node = d.getElementById('esm-data');
                if (!node) throw new Error('No site map data in the reply');
                var next = JSON.parse(node.textContent);
                win.EvConfig.siteMap = next;
                suppressChanged = true;
                try {
                    render();
                    doc.dispatchEvent(new win.CustomEvent('esm:changed', { detail: { pois: next.pois } }));
                } finally { suppressChanged = false; }
                return next;
            });
    }

    // ---- Wiring ------------------------------------------------------------------

    // A closed <details> prints closed: open the places list for the print, then put it back.
    var reopen = null;
    win.addEventListener('beforeprint', function () {
        var d = doc.getElementById('esm-places');
        if (d && !d.open) { d.open = true; reopen = d; }
    });
    win.addEventListener('afterprint', function () { if (reopen) { reopen.open = false; reopen = null; } });

    doc.addEventListener('esm:changed', function () { if (!suppressChanged) render(); });
    doc.addEventListener('ev:schedule', onSchedule);          // evb-view.js, whenever EvConfig.schedule is replaced

    doc.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && openPoiId != null) { e.preventDefault(); closePopover(true); }
    });
    doc.addEventListener('mousedown', function (e) {
        if (openPoiId == null) return;
        var t = e.target;
        if (t.closest && (t.closest('#esm-popover') || t.closest('.esm-poi'))) return;
        // Focus goes back to the opening marker only if it was inside the popover; the click then moves it on.
        closePopover(!!(els.popover && els.popover.contains(doc.activeElement)));
    });
    // A simple focus trap: Tab and Shift+Tab cycle inside the open popover.
    doc.addEventListener('keydown', function (e) {
        if (e.key !== 'Tab' || openPoiId == null || !els.popover || !els.popover.contains(doc.activeElement) && doc.activeElement !== els.popover) return;
        var f = Array.prototype.slice.call(els.popover.querySelectorAll('.esm-pop-item'));
        if (!f.length) { e.preventDefault(); return; }
        var i = f.indexOf(doc.activeElement);
        var n = e.shiftKey ? (i <= 0 ? f.length - 1 : i - 1) : (i === f.length - 1 ? 0 : i + 1);
        e.preventDefault();
        f[n].focus();
    });
    doc.addEventListener('click', function (e) {
        var link = e.target.closest ? e.target.closest('.esm-place-link[data-place]') : null;
        if (!link) return;
        e.preventDefault();
        showPlace(link.getAttribute('data-place'));
    });

    function onReady() {
        lookup();
        render();
        // A srcset candidate that already failed before this script ran: fall back to the master.
        if (els.img && els.img.complete && !els.img.naturalWidth && els.img.getAttribute('srcset') && cfg().map) {
            els.img.removeAttribute('srcset'); els.img.removeAttribute('sizes'); els.img.src = cfg().map.url;
        }
        if (els.img && !els.img.complete) els.img.addEventListener('load', function () { onResize(); });
        if (doc.fonts && doc.fonts.ready) doc.fonts.ready.then(function () { placeLabels(); });
        var raw = win.location.hash.replace('#', '');
        var tab = raw.split('?')[0];
        var wanted = win.evHashParams && win.evHashParams.place;
        if (wanted && tab === 'ev-tab-map') {
            if (els.img && !els.img.complete) els.img.addEventListener('load', function () { showPlace(wanted); }, { once: true });
            else showPlace(wanted);
        }
    }

    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', onReady);
    else onReady();

    win.EvSiteMapView = {
        render: render, renderMarker: renderMarker, removeMarker: removeMarker, placeLabels: placeLabels,
        markerEl: markerEl,
        imgEl: function () { return lookup().img; },
        viewportEl: function () { return lookup().viewport; },
        stageEl: function () { return lookup().stage; },
        rootEl: function () { return lookup().root; },
        zoom: zoom, zoomTo: zoomTo, showPlace: showPlace, placeFor: placeFor, iconHtml: iconHtml,
        iconDef: iconDef, setMode: setMode, refresh: refresh, announce: announce
    };
})(window);
