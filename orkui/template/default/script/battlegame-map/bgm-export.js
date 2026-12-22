/*
 * BgmExport (window.BgmExport): SVG, PNG and print exports of a field.
 *
 * Every export renders through the one renderer (bgm-render.js) with the print palette (explicit colours, so the
 * file needs no stylesheet), the scale bar and a legend. toSvgString() is pure: it serialises a vnode tree,
 * emitting only whitelisted tags and attributes and escaping & < > " ' in text and attribute values, so
 * a label of "<script>alert(1)</script>" comes out as &lt;script&gt;. No foreignObject, no scripts, no
 * external references (href only to #bgm- ids the renderer defines).
 *
 * Files are named field-<id>-v<version>.svg|png (layout-<id>.svg|png for a layout). print() fits one page; printTrueScale() tiles at 1 in = N ft.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(require('./bgm-core.js'), require('./bgm-render.js'));
    else root.BgmExport = factory(root.BgmCore, root.BgmRender);
})(this, function (Core, R) {
    'use strict';

    var MAX_SIDE = 16384, MAX_AREA = 16777216;        // 4096 x 4096: the most a canvas holds on iOS Safari (pngSize scales a bigger map down)
    var PX_PER_CELL = 12;                              // at scale 1
    var NS = 'http://www.w3.org/2000/svg';
    var XLINK = 'http://www.w3.org/1999/xlink';
    var G = typeof window !== 'undefined' ? window : {};
    var printing = null;                               // {at, done} while a print sheet is on the page

    function esc(s) {
        return String(s).replace(/[\x00-\x08\x0B\x0C\x0E-\x1F]/g, '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** Serialise a vnode tree to an SVG document string (pure). */
    function toSvgString(vnode, opts) {
        var tagOk = {}, attrOk = {};
        R.TAGS.forEach(function (t) { tagOk[t] = true; });
        R.ATTRS.forEach(function (a) { attrOk[a] = true; });
        function walk(v) {
            if (!tagOk[v.tag]) return '';
            var s = '<' + v.tag;
            var attrs = v.attrs || {};
            if (v.tag === 'svg') s += ' xmlns="' + NS + '" xmlns:xlink="' + XLINK + '"';
            Object.keys(attrs).forEach(function (k) {
                var val = attrs[k];
                if (!attrOk[k] || val === undefined || val === null) return;
                if (k === 'href' && !R.HREF_RE.test(String(val))) return;
                s += ' ' + k + '="' + esc(val) + '"';
                if (k === 'href') s += ' xlink:href="' + esc(val) + '"';   // older design tools only follow xlink:href
            });
            var kids = (v.children || []).map(walk).join('');
            var text = v.text !== null && v.text !== undefined ? esc(v.text) : '';
            if (!kids && !text) return s + '/>';
            return s + '>' + text + kids + '</' + v.tag + '>';
        }
        return '<?xml version="1.0" encoding="UTF-8"?>\n' + walk(vnode) + '\n';
    }

    function n(tag, attrs, children, text) { return { tag: tag, attrs: attrs || {}, children: children || [], text: text === undefined ? null : text }; }

    /** Break text into lines of at most max characters (on spaces; a longer word stands alone). */
    function wrap(text, max) {
        var words = String(text).split(/\s+/), lines = [], cur = '';
        words.forEach(function (w) {
            if (cur && (cur + ' ' + w).length > max) { lines.push(cur); cur = w; } else cur = cur ? cur + ' ' + w : w;
        });
        if (cur) lines.push(cur);
        return lines.length ? lines : [''];
    }

    var LEGEND = { row: 1.75, text: 1.05, note: 0.95, gap: 0.6, col: 17 };   // cells: row height, line heights, space under a note, and the least width of a column
    var CHAR = 0.54;   // the width of an average Helvetica character at font size 1

    /** The legend measured for columns `colW` cells wide: [{e, label: [line], note: [line], h}]. A long name or safety note wraps, never runs on. */
    function legendBlocks(legend, colW) {
        var room = colW - R.SWATCH_W - 1.6;
        return legend.map(function (e) {
            var label = wrap(e.label, Math.max(10, Math.floor(room / CHAR))), note = e.note ? wrap(e.note, Math.max(12, Math.floor(room / (CHAR * 0.85)))) : [];
            return { e: e, label: label, note: note, h: LEGEND.row + (label.length - 1) * LEGEND.text + (note.length ? note.length * LEGEND.note + LEGEND.gap : 0) };
        });
    }

    /** Deal blocks into columns no taller than maxH, in reading order, top to bottom. A block taller than maxH stands alone. */
    function intoColumns(blocks, maxH) {
        var cols = [], cur = [], used = 0;
        blocks.forEach(function (b) {
            if (cur.length && used + b.h > maxH + 1e-9) { cols.push(cur); cur = []; used = 0; }
            cur.push(b); used += b.h;
        });
        if (cur.length) cols.push(cur);
        return cols;
    }
    function heightOf(col) { return col.reduce(function (t, b) { return t + b.h; }, 0); }

    /** The shortest way to set the blocks in at most `count` columns. */
    function balance(blocks, count) {
        var h = Math.max(heightOf(blocks) / count, 0);
        for (;;) {
            var cols = intoColumns(blocks, h);
            if (cols.length <= count) return cols;
            h += 0.25;
        }
    }

    /** Draw columns of blocks from (sx, y), y the top of the first row. Returns {kids, y} (y is the foot of the tallest column). */
    function legendNodes(cols, sx, y, colW, prefix) {
        var P = R.PRINT, kids = [], foot = y;
        cols.forEach(function (col, i) {
            var x = Math.round((sx + i * colW) * 1000) / 1000, tx = x + R.SWATCH_W + 0.7, top = y;
            col.forEach(function (b) {
                var mid = top + LEGEND.row / 2, line = mid;
                kids.push(R.swatchNode(b.e.swatch, x, mid, prefix));
                b.label.forEach(function (t, k) {
                    line = mid + k * LEGEND.text;
                    kids.push(n('text', { x: tx, y: r4(line), 'font-size': 1, fill: P.label, 'dominant-baseline': 'central' }, [], t));
                });
                b.note.forEach(function (t) {
                    line += LEGEND.note;
                    kids.push(n('text', { x: tx, y: r4(line + 0.1), 'font-size': 0.85, fill: P.nogoInk, 'dominant-baseline': 'central' }, [], t));
                });
                top += b.h;
            });
            foot = Math.max(foot, top);
        });
        return { kids: kids, y: foot };
    }

    /** A title size that fits `width` cells, at most 1.6. */
    function titleSize(text, width) { return r4(Math.max(0.7, Math.min(1.6, width / (Math.max(1, String(text).length) * CHAR * 1.08)))); }

    /** The legend of an export input: a field's, or a layout's with its base field's no-go zones, hazards and terrain first. */
    function legendFor(input) {
        return input.layout ? R.layoutLegend({ layout: input.layout, base: input.base || null, game: input.game || {} }) : R.legend({ field: input.field });
    }

    /** The map plus a title row and a legend, as one vnode ready to serialise. */
    function exportVnode(input) {
        var doc = input.field;
        var isLayout = !!input.layout;
        var prefix = R.nextPrefix();
        var map = R.render(isLayout ? { layout: input.layout, base: input.base || null, game: input.game || {} } : { field: doc },
            { mode: 'export', palette: 'print', showGrid: true, crop: true, scaleBar: true, omitUi: true, idPrefix: prefix });
        var vb = map.attrs.viewBox.split(' ').map(Number);
        var legend = legendFor(input);
        var P = R.PRINT;
        var title = input.name ? String(input.name) : '';
        var titleH = title ? 3 : 0;
        // The legend runs in as many columns as the map is wide enough for, so a wide map does not become a tall strip.
        var width = vb[2] - 1, count = Math.max(1, Math.min(4, Math.floor(width / LEGEND.col))), colW = width / count;
        var ln = legendNodes(balance(legendBlocks(legend, colW), count), vb[0] + 0.5, vb[1] + vb[3] + 0.5, colW, prefix);
        var kids = ln.kids, totalH = ln.y + 0.8 - vb[1] + titleH;
        var nvb = [vb[0], vb[1] - titleH, vb[2], totalH];
        var root = n('svg', {
            viewBox: nvb.map(function (v) { return Math.round(v * 1000) / 1000; }).join(' '), preserveAspectRatio: 'xMidYMid meet',
            width: Math.round(nvb[2] * PX_PER_CELL), height: Math.round(nvb[3] * PX_PER_CELL), 'class': 'bgm-svg bgm-print', role: 'img',
            'font-family': 'Helvetica, Arial, sans-serif',
            'aria-label': (title ? title + ', ' : '') + 'field map'
        }, [], null);
        var bg = n('rect', { x: nvb[0], y: nvb[1], width: nvb[2], height: nvb[3], fill: P.bg });
        root.children.push(bg);
        map.children.forEach(function (c) { root.children.push(c); });
        if (title) root.children.push(n('text', { x: vb[0] + 0.5, y: vb[1] - titleH + 2, 'font-size': titleSize(title, vb[2] - 1), 'font-weight': 700, fill: P.label }, [], title));
        root.children.push(n('g', { 'class': 'bgm-legend' }, kids));
        return root;
    }

    function fileName(input, ext) {
        if (input.layout) return 'layout-' + (parseInt(input.id, 10) || 0) + '.' + ext;
        return 'field-' + (parseInt(input.id, 10) || 0) + '-v' + (parseInt(input.version, 10) || 1) + '.' + ext;
    }

    function svgString(input) { return toSvgString(exportVnode(input)); }
    function svgBlob(input) { return new Blob([svgString(input)], { type: 'image/svg+xml;charset=utf-8' }); }

    /** The pixel size of the PNG: clamped to the side and area limits. */
    function pngSize(vnode, scale) {
        var w = Number(vnode.attrs.width) * scale, h = Number(vnode.attrs.height) * scale;
        var k = Math.min(1, MAX_SIDE / Math.max(w, h), Math.sqrt(MAX_AREA / (w * h)));
        return [Math.max(1, Math.floor(w * k)), Math.max(1, Math.floor(h * k))];
    }

    function pngBlob(input, scale) {
        scale = scale || 2;
        var v = exportVnode(input);
        var size = pngSize(v, scale);
        var svg = new Blob([toSvgString(v)], { type: 'image/svg+xml;charset=utf-8' });
        var url = URL.createObjectURL(svg);
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.onload = function () {
                try {
                    var canvas = document.createElement('canvas');
                    canvas.width = size[0]; canvas.height = size[1];
                    var c = canvas.getContext('2d');
                    c.fillStyle = '#ffffff'; c.fillRect(0, 0, size[0], size[1]);
                    c.drawImage(img, 0, 0, size[0], size[1]);
                    canvas.toBlob(function (b) { URL.revokeObjectURL(url); if (b) resolve(b); else reject(new Error('png')); }, 'image/png');
                } catch (e) { URL.revokeObjectURL(url); reject(e); }
            };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('image')); };
            img.src = url;
        });
    }

    function save(blob, name) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url; a.download = name; a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { document.body.removeChild(a); URL.revokeObjectURL(url); }, 1000);
    }
    function downloadSvg(input) { save(svgBlob(input), fileName(input, 'svg')); }
    function downloadPng(input) { return pngBlob(input, 2).then(function (b) { save(b, fileName(input, 'png')); }); }

    /**
     * A print tree carries no screen styling: every class is removed except the root's, so battlegame-map.css (which paints the screen
     * theme, dark mode included) cannot override the print palette's explicit colours. Changes the tree in place and returns it.
     */
    function stripClasses(vnode) {
        R.walk(vnode, function (v) { if (v.attrs) delete v.attrs['class']; });
        vnode.attrs['class'] = 'bgm-svg bgm-print';
        return vnode;
    }

    /** Take the page over for printing: one sheet at a time, stale sheets removed, cleaned up on afterprint or when the print media query ends. */
    function startPrint(holder) {
        var old = document.querySelectorAll('.bgm-print-sheet');
        Array.prototype.forEach.call(old, function (el) { if (el.parentNode) el.parentNode.removeChild(el); });
        document.body.appendChild(holder);
        document.documentElement.classList.add('bgm-printing');
        var mq = window.matchMedia ? window.matchMedia('print') : null;
        var onMq = function (e) { if (!e.matches) done(); };
        var done = function () {
            window.removeEventListener('afterprint', done);
            if (mq && mq.removeEventListener) mq.removeEventListener('change', onMq);
            document.documentElement.classList.remove('bgm-printing');
            if (holder.parentNode) holder.parentNode.removeChild(holder);
            printing = null;
        };
        printing = { at: Date.now(), done: done };
        window.addEventListener('afterprint', done);
        if (mq && mq.addEventListener) mq.addEventListener('change', onMq);
        window.print();
    }
    /** True while a print is under way (a second tap within two seconds is ignored; later ones clear a sheet that never got its afterprint). */
    function busy() {
        if (!printing) return false;
        if (Date.now() - printing.at < 2000) return true;
        printing.done();
        return false;
    }

    /** Print the map with its legend and scale bar, fit to one page (print CSS in battlegame-map.css hides the page). */
    function print(input) {
        if (busy()) return;
        var holder = document.createElement('div');
        holder.className = 'bgm-print-sheet';
        var svg = R.mount(stripClasses(exportVnode(input)), document);
        svg.removeAttribute('width'); svg.removeAttribute('height');
        holder.appendChild(svg);
        startPrint(holder);
    }

    // ------------------------------------------------------------------ true-scale tiled print (phase 6)

    var PAGE = { w: 7.5, h: 10 };   // printable inches of a Letter or A4 sheet with margins

    /**
     * Cut a grid of gridW x gridH cells into page-sized tiles at ftPerInch. Pure. A page shows pageIn * ftPerInch / cell_ft cells
     * each way; neighbouring tiles overlap by overlapIn inches so the sheets can be lined up and taped.
     * Returns [{col, row, x, y, w, h}] in cell units (w and h are cut short at the grid edge), row by row.
     */
    function tiles(gridW, gridH, ftPerInch, page, overlapIn) {
        page = page || PAGE;
        overlapIn = overlapIn === undefined ? 0.25 : overlapIn;
        var cell = Core.catalog().cell_ft;
        var pw = page.w * ftPerInch / cell, ph = page.h * ftPerInch / cell, ov = overlapIn * ftPerInch / cell;
        var sw = Math.max(pw - ov, 0.5), sh = Math.max(ph - ov, 0.5);
        var cols = gridW <= pw + 1e-9 ? 1 : 1 + Math.ceil((gridW - pw) / sw - 1e-9);
        var rows = gridH <= ph + 1e-9 ? 1 : 1 + Math.ceil((gridH - ph) / sh - 1e-9);
        var out = [];
        for (var r = 0; r < rows; r++) {
            for (var c = 0; c < cols; c++) {
                var x = c * sw, y = r * sh;
                out.push({ col: c, row: r, x: round4(x), y: round4(y), w: round4(Math.min(pw, gridW - x)), h: round4(Math.min(ph, gridH - y)) });
            }
        }
        return out;
    }
    function round4(v) { return Math.round(v * 10000) / 10000; }

    /** Sheets a true-scale print of this input uses at 1 in = ftPerInch ft: the map tiles plus the final legend sheet. */
    function tileCount(input, ftPerInch) {
        var doc = input.layout ? input.layout : input.field;
        return tiles(doc.grid.w, doc.grid.h, ftPerInch).length + legendPages(legendFor(input), PAGE).length;
    }

    var LEGEND_CELLS_PER_IN = 8;   // the legend sheet is drawn at 8 units to the inch: a 1-unit font is 9 pt

    var SHEET = { cols: 3, top: 3.5, foot: 3 };   // columns, and the units kept for the title and the scale line

    /** The legend set in columns on as many sheets as it needs: [[column of blocks]]. An entry is never cut. */
    function legendPages(legend, page) {
        var k = LEGEND_CELLS_PER_IN, colW = (page.w * k - 1) / SHEET.cols, room = page.h * k - SHEET.top - SHEET.foot;
        var cols = intoColumns(legendBlocks(legend, colW), room), pages = [];
        for (var i = 0; i < cols.length; i += SHEET.cols) {
            // The last sheet is levelled off, so a short legend is a block and not one long column.
            var part = cols.slice(i, i + SHEET.cols);
            pages.push(i + SHEET.cols >= cols.length ? balance([].concat.apply([], part), SHEET.cols) : part);
        }
        return pages.length ? pages : [[]];
    }

    /** The final sheets of a true-scale set: title, the legend with its no-go safety notes, and the scale to check against. A long legend runs onto more sheets, never cut off. */
    function legendSheets(input, ftPerInch, page) {
        page = page || PAGE;
        var k = LEGEND_CELLS_PER_IN, W = page.w * k, P = R.PRINT;
        var title = input.name ? String(input.name) : '';
        var pages = legendPages(legendFor(input), page);
        return pages.map(function (cols, ci) {
            var prefix = R.nextPrefix();
            var kids = [n('rect', { x: 0, y: 0, width: W, height: page.h * k, fill: P.bg })];
            var more = pages.length > 1 ? ' (' + (ci + 1) + ' of ' + pages.length + ')' : '';
            var head = (title ? title + ': ' : '') + 'legend' + more;
            kids.push(n('text', { x: 0.5, y: 2, 'font-size': titleSize(head, W - 1), 'font-weight': 700, fill: P.label }, [], head));
            var ln = legendNodes(cols, 0.5, SHEET.top, (W - 1) / SHEET.cols, prefix);
            // The swatches use the glyph and pattern defs of a map render, so carry its defs (nothing else) with this prefix.
            var defsHolder = R.render(input.layout ? { layout: input.layout, base: input.base || null, game: input.game || {} } : { field: input.field },
                { mode: 'export', palette: 'print', idPrefix: prefix, omitUi: true, scaleBar: false });
            kids.push(defsHolder.children[0]);
            ln.kids.forEach(function (c) { kids.push(c); });
            kids.push(n('text', { x: 0.5, y: ln.y + 1.5, 'font-size': 0.9, fill: P.label }, [], 'Printed true to scale: 1 in = ' + ftPerInch + ' ft. Print at 100% (Actual size), never Fit to page.'));
            // The sheet is as tall as its content (never taller than a page, except for one oversized entry).
            var H = Math.max(8, ln.y + 2.5);
            return n('svg', {
                viewBox: '0 0 ' + W + ' ' + H, preserveAspectRatio: 'xMinYMin meet', 'class': 'bgm-svg bgm-print', role: 'img', 'font-family': 'Helvetica, Arial, sans-serif',
                'aria-label': (title ? title + ', ' : '') + 'legend sheet' + more, 'data-inches-w': round4(page.w), 'data-inches-h': round4(H / k)
            }, kids);
        });
    }

    /**
     * One vnode per sheet: the map cut to its tile, sized in inches, with corner marks, a "page c, r of C x R" caption, a 1-inch check bar
     * (measure it: if it is not 1 in the printer scaled the page) and a north arrow; then one last sheet with the legend.
     */
    function tileVnodes(input, ftPerInch, page, overlapIn) {
        var isLayout = !!input.layout;
        var doc = isLayout ? input.layout : input.field;
        var list = tiles(doc.grid.w, doc.grid.h, ftPerInch, page, overlapIn);
        var cols = list.reduce(function (m, t) { return Math.max(m, t.col + 1); }, 0), rows = list.reduce(function (m, t) { return Math.max(m, t.row + 1); }, 0);
        var cell = Core.catalog().cell_ft;
        var inch = ftPerInch / cell;   // cells in one printed inch
        var north = isLayout ? (input.base && input.base.north) || 0 : doc.north || 0;
        var out = list.map(function (t) {
            var map = R.render(isLayout ? { layout: doc, base: input.base || null, game: input.game || {} } : { field: doc },
                { mode: 'export', palette: 'print', showGrid: true, crop: false, scaleBar: false, omitUi: true, idPrefix: R.nextPrefix() });
            var kids = map.children.slice();
            var m = 0.4;
            [[t.x, t.y, 1, 1], [t.x + t.w, t.y, -1, 1], [t.x, t.y + t.h, 1, -1], [t.x + t.w, t.y + t.h, -1, -1]].forEach(function (c) {
                kids.push(n('path', { d: 'M' + (c[0] + c[2] * m) + ' ' + c[1] + 'L' + c[0] + ' ' + c[1] + 'L' + c[0] + ' ' + (c[1] + c[3] * m), fill: 'none', stroke: '#000000', 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke' }));
            });
            // Everything below is drawn in inches (a group scaled to one printed inch) so it stays readable at any 1 in = N ft.
            var white = { fill: '#ffffff', stroke: '#ffffff', 'stroke-width': 0.05, 'stroke-linejoin': 'round', 'paint-order': 'stroke' };
            var ink = '#000000';
            var cap = { x: 0, y: 0, 'font-size': 0.12, fill: ink, stroke: white.stroke, 'stroke-width': white['stroke-width'], 'paint-order': 'stroke', 'stroke-linejoin': 'round' };
            kids.push(n('g', { transform: 'translate(' + r4(t.x + 0.12 * inch) + ' ' + r4(t.y + t.h - 0.1 * inch) + ') scale(' + r4(inch) + ')' }, [
                n('text', cap, [], 'Page ' + (t.col + 1) + ', ' + (t.row + 1) + ' of ' + cols + ' x ' + rows + '. 1 in = ' + ftPerInch + ' ft')]));
            var bar = { fill: 'none', stroke: ink, 'stroke-width': 1.5, 'vector-effect': 'non-scaling-stroke' };
            var barText = { x: 0, y: -0.1, 'font-size': 0.11, fill: ink, stroke: white.stroke, 'stroke-width': white['stroke-width'], 'paint-order': 'stroke', 'stroke-linejoin': 'round' };
            kids.push(n('g', { transform: 'translate(' + r4(t.x + 0.25 * inch) + ' ' + r4(t.y + t.h - 0.4 * inch) + ') scale(' + r4(inch) + ')' }, [
                n('path', { d: 'M0 0H1M0 -0.06V0.06M1 -0.06V0.06', fill: bar.fill, stroke: bar.stroke, 'stroke-width': bar['stroke-width'], 'vector-effect': bar['vector-effect'] }),
                n('text', barText, [], '1 in = ' + ftPerInch + ' ft: measure this, should be 1 in')]));
            // The needle turns with the map's north; the N stays upright beside its tip.
            var spot = 'translate(' + r4(t.x + t.w - 0.45 * inch) + ' ' + r4(t.y + 0.5 * inch) + ') scale(' + r4(inch) + ')', turn = (Number(north) || 0) * Math.PI / 180;
            kids.push(n('g', { transform: spot + ' rotate(' + (Number(north) || 0) + ')' }, [
                n('path', { d: 'M0 -0.25L0.1 0.12L0 0.06L-0.1 0.12Z', fill: ink, stroke: white.stroke, 'stroke-width': 3, 'paint-order': 'stroke', 'vector-effect': 'non-scaling-stroke' })]));
            kids.push(n('g', { transform: spot }, [
                n('text', { x: r4(0.34 * Math.sin(turn)), y: r4(-0.34 * Math.cos(turn)), 'font-size': 0.13, 'font-weight': 700, 'text-anchor': 'middle', 'dominant-baseline': 'central', fill: ink, stroke: white.stroke, 'stroke-width': white['stroke-width'], 'paint-order': 'stroke' }, [], 'N')]));
            return n('svg', {
                viewBox: t.x + ' ' + t.y + ' ' + t.w + ' ' + t.h, preserveAspectRatio: 'xMinYMin meet', 'class': 'bgm-svg bgm-print', role: 'img',
                'font-family': 'Helvetica, Arial, sans-serif', 'aria-label': 'Page ' + (t.col + 1) + ', ' + (t.row + 1) + ' of ' + cols + ' x ' + rows,
                'data-inches-w': round4(t.w * cell / ftPerInch), 'data-inches-h': round4(t.h * cell / ftPerInch)
            }, kids);
        });
        legendSheets(input, ftPerInch, page).forEach(function (v) { out.push(v); });
        return out;
    }
    function r4(v) { return Math.round(v * 10000) / 10000; }

    /** Print the map one sheet per tile at 1 in = ftPerInch ft, then a legend sheet (the page.css makes every sheet its own printed page). */
    function printTrueScale(input, ftPerInch) {
        if (busy()) return Promise.resolve(false);
        var count = tileCount(input, ftPerInch);
        var go = function () {
            var holder = document.createElement('div');
            holder.className = 'bgm-print-sheet bgm-print-tiles';
            tileVnodes(input, ftPerInch).forEach(function (v) {
                var sheet = document.createElement('div');
                sheet.className = 'bgm-print-page';
                var svg = R.mount(stripClasses(v), document);
                svg.setAttribute('width', v.attrs['data-inches-w'] + 'in');
                svg.setAttribute('height', v.attrs['data-inches-h'] + 'in');
                sheet.appendChild(svg);
                holder.appendChild(sheet);
            });
            startPrint(holder);
            return true;
        };
        if (count > 12 && G.BgmDialog && G.BgmDialog.confirm) {
            return G.BgmDialog.confirm({ title: 'Print ' + count + ' pages?', body: 'At 1 in = ' + ftPerInch + ' ft this map prints on ' + count + ' sheets. A larger step (1 in = 40 ft) uses fewer.', confirmLabel: 'Print ' + count + ' pages' })
                .then(function (ok) { return ok ? go() : false; });
        }
        return Promise.resolve(go());
    }

    /** The button text for a true-scale print, e.g. "Print true scale, 1 in = 20 ft (6 pages)". */
    function trueScaleLabel(input, ftPerInch) {
        var c = tileCount(input, ftPerInch);
        return 'Print true scale, 1 in = ' + ftPerInch + ' ft (' + c + (c === 1 ? ' page' : ' pages') + ')';
    }

    return { tiles: tiles, tileVnodes: tileVnodes, tileCount: tileCount, trueScaleLabel: trueScaleLabel, stripClasses: stripClasses, printTrueScale: printTrueScale, PAGE: PAGE, toSvgString: toSvgString, exportVnode: exportVnode, svgString: svgString, svgBlob: svgBlob, pngBlob: pngBlob, pngSize: pngSize, downloadSvg: downloadSvg, downloadPng: downloadPng, print: print, fileName: fileName, esc: esc, MAX_SIDE: MAX_SIDE, MAX_AREA: MAX_AREA };
});
