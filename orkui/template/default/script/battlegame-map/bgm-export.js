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

    var MAX_SIDE = 16384, MAX_AREA = 100000000;       // the evb-image.js limits
    var PX_PER_CELL = 12;                              // at scale 1
    var NS = 'http://www.w3.org/2000/svg';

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
            if (v.tag === 'svg') s += ' xmlns="' + NS + '"';
            Object.keys(attrs).forEach(function (k) {
                var val = attrs[k];
                if (!attrOk[k] || val === undefined || val === null) return;
                if (k === 'href' && !R.HREF_RE.test(String(val))) return;
                s += ' ' + k + '="' + esc(val) + '"';
            });
            var kids = (v.children || []).map(walk).join('');
            var text = v.text !== null && v.text !== undefined ? esc(v.text) : '';
            if (!kids && !text) return s + '/>';
            return s + '>' + text + kids + '</' + v.tag + '>';
        }
        return '<?xml version="1.0" encoding="UTF-8"?>\n' + walk(vnode) + '\n';
    }

    function n(tag, attrs, children, text) { return { tag: tag, attrs: attrs || {}, children: children || [], text: text === undefined ? null : text }; }

    /** The map plus a title row and a legend, as one vnode ready to serialise. */
    function exportVnode(input) {
        var doc = input.field;
        var isLayout = !!input.layout;
        var map = R.render(isLayout ? { layout: input.layout, base: input.base || null, game: input.game || {} } : { field: doc },
            { mode: 'export', palette: 'print', showGrid: true, crop: true, scaleBar: true, omitUi: true });
        var vb = map.attrs.viewBox.split(' ').map(Number);
        var legend = isLayout ? R.layoutLegend({ layout: input.layout, game: input.game || {} }) : R.legend({ field: doc });
        var P = R.PRINT;
        var title = input.name ? String(input.name) : '';
        var titleH = title ? 3 : 0;
        var rowH = 1.7, y = vb[1] + vb[3] + 1.2, kids = [];
        legend.forEach(function (e) {
            var sw = e.swatch, sx = vb[0] + 0.5;
            var swatch;
            if (sw.type === 'color') {
                if (sw.shape === 'line') {
                    var qa = { d: 'M' + sx + ' ' + (y + 0.1) + 'L' + (sx + 1.2) + ' ' + (y - 0.9), fill: 'none', stroke: sw.stroke, 'stroke-width': sw.width, 'vector-effect': 'non-scaling-stroke' };
                    if (sw.dash) qa['stroke-dasharray'] = sw.dash;
                    swatch = n('path', qa);
                } else if (sw.shape === 'marker') {
                    swatch = n('g', {}, [n('circle', { cx: sx + 0.6, cy: y - 0.3, r: 0.6, fill: sw.fill, stroke: sw.stroke, 'stroke-width': 1.5, 'vector-effect': 'non-scaling-stroke' }),
                        n('text', { x: sx + 0.6, y: y - 0.3, 'font-size': 0.8, 'text-anchor': 'middle', 'dominant-baseline': 'central', fill: '#111111', 'font-weight': 'bold' }, [], String(sw.text || ''))]);
                } else swatch = n('rect', { x: sx, y: y - 0.9, width: 1.2, height: 1.2, fill: sw.fill, stroke: sw.stroke, 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke' });
            } else if (sw.type === 'playable') swatch = n('rect', { x: sx, y: y - 0.9, width: 1.2, height: 1.2, fill: P.playable, stroke: P.playableStroke, 'stroke-width': 1.5, 'vector-effect': 'non-scaling-stroke' });
            else if (sw.type === 'nogo') swatch = n('rect', { x: sx, y: y - 0.9, width: 1.2, height: 1.2, fill: 'url(#bgm-pat-nogo)', stroke: P.nogoStroke, 'stroke-width': 1.5, 'vector-effect': 'non-scaling-stroke' });
            else if (sw.type === 'terrain') swatch = n('rect', { x: sx, y: y - 0.9, width: 1.2, height: 1.2, fill: 'url(#bgm-pat-' + sw.key + ')', stroke: (P.terrain[sw.key] || P.terrain.rough).ink, 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke' });
            else if (sw.shape === 'point') swatch = n('use', { href: '#bgm-g-' + (['tree', 'bench', 'gate', 'hazard', 'other'].indexOf(sw.key) >= 0 ? sw.key : 'other'), transform: 'translate(' + (sx + 0.6) + ' ' + (y - 0.3) + ') scale(1.4)' });
            else if (sw.shape === 'line') {
                var ls = P.line[sw.key] || P.line.other;
                var a = { d: 'M' + sx + ' ' + (y + 0.1) + 'L' + (sx + 1.2) + ' ' + (y - 0.9), fill: 'none', stroke: ls.stroke, 'stroke-width': Math.max(1, ls.w * 6), 'vector-effect': 'non-scaling-stroke' };
                if (ls.dash) a['stroke-dasharray'] = ls.dash;
                swatch = n('path', a);
            } else {
                var ar = P.area[sw.key] || P.area.other;
                swatch = n('rect', { x: sx, y: y - 0.9, width: 1.2, height: 1.2, fill: ar.fill, stroke: ar.stroke, 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke' });
            }
            kids.push(swatch);
            kids.push(n('text', { x: sx + 2, y: y, 'font-size': 1, fill: P.label, 'dominant-baseline': 'auto' }, [], String(e.label)));
            y += rowH;
            if (e.note) {
                kids.push(n('text', { x: sx + 2, y: y - 0.45, 'font-size': 0.8, fill: P.nogoInk }, [], String(e.note)));
                y += 1.0;
            }
        });
        var totalH = (y - 0.6) - vb[1] + titleH;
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
        if (title) root.children.push(n('text', { x: vb[0] + 0.5, y: vb[1] - titleH + 2, 'font-size': 1.6, 'font-weight': 700, fill: P.label }, [], title));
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

    /** Print the map with its legend and scale bar, fit to one page (print CSS in battlegame-map.css hides the page). */
    function print(input) {
        var holder = document.createElement('div');
        holder.className = 'bgm-print-sheet';
        var svg = R.mount(exportVnode(input), document);
        svg.removeAttribute('width'); svg.removeAttribute('height');
        holder.appendChild(svg);
        document.body.appendChild(holder);
        document.documentElement.classList.add('bgm-printing');
        var done = function () {
            window.removeEventListener('afterprint', done);
            document.documentElement.classList.remove('bgm-printing');
            if (holder.parentNode) holder.parentNode.removeChild(holder);
        };
        window.addEventListener('afterprint', done);
        window.print();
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

    /** One vnode per sheet: the map cut to its tile, sized in inches, with corner marks and a "page c, r of C x R" caption. */
    function tileVnodes(input, ftPerInch, page, overlapIn) {
        var isLayout = !!input.layout;
        var doc = isLayout ? input.layout : input.field;
        var list = tiles(doc.grid.w, doc.grid.h, ftPerInch, page, overlapIn);
        var cols = list.reduce(function (m, t) { return Math.max(m, t.col + 1); }, 0), rows = list.reduce(function (m, t) { return Math.max(m, t.row + 1); }, 0);
        var cell = Core.catalog().cell_ft;
        return list.map(function (t) {
            var map = R.render(isLayout ? { layout: doc, base: input.base || null, game: input.game || {} } : { field: doc },
                { mode: 'export', palette: 'print', showGrid: true, crop: false, scaleBar: false, omitUi: true });
            var kids = map.children.slice();
            var m = 0.4;
            [[t.x, t.y, 1, 1], [t.x + t.w, t.y, -1, 1], [t.x, t.y + t.h, 1, -1], [t.x + t.w, t.y + t.h, -1, -1]].forEach(function (c) {
                kids.push(n('path', { d: 'M' + (c[0] + c[2] * m) + ' ' + c[1] + 'L' + c[0] + ' ' + c[1] + 'L' + c[0] + ' ' + (c[1] + c[3] * m), fill: 'none', stroke: '#000000', 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke' }));
            });
            kids.push(n('text', { x: t.x + 0.4, y: t.y + t.h - 0.5, 'font-size': 0.7, fill: '#000000' }, [], 'Page ' + (t.col + 1) + ', ' + (t.row + 1) + ' of ' + cols + ' x ' + rows + '. 1 in = ' + ftPerInch + ' ft'));
            return n('svg', {
                viewBox: t.x + ' ' + t.y + ' ' + t.w + ' ' + t.h, preserveAspectRatio: 'xMinYMin meet', 'class': 'bgm-svg bgm-print', role: 'img',
                'font-family': 'Helvetica, Arial, sans-serif', 'aria-label': 'Page ' + (t.col + 1) + ', ' + (t.row + 1) + ' of ' + cols + ' x ' + rows,
                'data-inches-w': round4(t.w * cell / ftPerInch), 'data-inches-h': round4(t.h * cell / ftPerInch)
            }, kids);
        });
    }

    /** Print the map one sheet per tile at 1 in = ftPerInch ft (the page.css makes every sheet its own printed page). */
    function printTrueScale(input, ftPerInch) {
        var holder = document.createElement('div');
        holder.className = 'bgm-print-sheet bgm-print-tiles';
        tileVnodes(input, ftPerInch).forEach(function (v) {
            var sheet = document.createElement('div');
            sheet.className = 'bgm-print-page';
            var svg = R.mount(v, document);
            svg.setAttribute('width', v.attrs['data-inches-w'] + 'in');
            svg.setAttribute('height', v.attrs['data-inches-h'] + 'in');
            sheet.appendChild(svg);
            holder.appendChild(sheet);
        });
        document.body.appendChild(holder);
        document.documentElement.classList.add('bgm-printing');
        var done = function () {
            window.removeEventListener('afterprint', done);
            document.documentElement.classList.remove('bgm-printing');
            if (holder.parentNode) holder.parentNode.removeChild(holder);
        };
        window.addEventListener('afterprint', done);
        window.print();
    }

    return { tiles: tiles, tileVnodes: tileVnodes, printTrueScale: printTrueScale, PAGE: PAGE, toSvgString: toSvgString, exportVnode: exportVnode, svgString: svgString, svgBlob: svgBlob, pngBlob: pngBlob, pngSize: pngSize, downloadSvg: downloadSvg, downloadPng: downloadPng, print: print, fileName: fileName, esc: esc, MAX_SIDE: MAX_SIDE, MAX_AREA: MAX_AREA };
});
