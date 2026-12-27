/*
 * ImpPrintCore: the pure print engine behind Print Studio (print-design §8.3, §9).
 *
 * Part 1: products and page geometry, the words a flyer prints (dates whose
 * weekday cannot be wrong, times, schedules, fees, places, short addresses,
 * file names), and the design document (`doc`, version 1, print-design §4):
 * defaults per job, normalizing, filling from an event or a park, brand,
 * product and family switches, reconciling taken-down photos, and the
 * studio-to-studio handoff.
 *
 * Part 2: layouts as display lists (`layout()`; every text at or above its
 * floor and grown to fill its room, the drop order, the cut fallback). Words
 * go on a photo only in the poster layout, and only where the ground color is
 * faded in under them (item kind 'fade'; the poster also draws 'pill', its
 * date, and 'poly', its crossed swords). Artwork (artFor(): which a layout
 * takes): a photo item's `mask` (a shape of ImpCore.SHAPES), 'shape', 'edge',
 * 'pattern' (under the words, with the boxes to keep clear) and 'plaque';
 * shuffleLook() is "Surprise me". Then the enforced photo credit (`creditBlocked` instead of a
 * credit under 7 pt), photo crop and the resolution meter, QR sizing,
 * matrices and runs (the printed address whole or absent, never cut),
 * the "Ready to print?" preflight and the printing instructions.
 *
 * Second wave (Task 73): the pocket cards (`card_us`, `card_iso`: landscape,
 * ten to a sheet, cut on every grid edge), the QR block keeping its floor on
 * them (the landscape photo share narrows when the panel needs it; a
 * required credit that would squeeze the code blocks instead), and "See it
 * photocopied": copyTone / copyGray (the copier's stepped gray) and
 * photocopyFindings(L) -> [{code, message, target}].
 *
 * Units: pixels at 300 dpi with the origin at the trim box's top-left; the
 * bleed lies outside (negative coordinates). Sheet, crop-mark and cut-line
 * geometry is in points (1/72 in), origin at the sheet's top-left.
 *
 * No DOM, no canvas, no network, no local-time Date: every weekday comes
 * from integer day math on the ISO date. Composes ImpCore (node:
 * require('./imp-core.js'); browser: root.ImpCore); reads the ImpFonts
 * registry when it is loaded (node: require('./imp-fonts.js'); browser:
 * root.ImpFonts at call time) to refuse font keys the page can't draw.
 * UMD: module.exports in node, root.ImpPrintCore in the browser.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        var fonts = null;
        try { fonts = require('./imp-fonts.js'); } catch (e) { fonts = null; }
        module.exports = factory(require('./imp-core.js'), fonts, root);
    } else {
        root.ImpPrintCore = factory(root.ImpCore, null, root);
    }
})(this, function (ImpCore, nodeFonts, root) {
    'use strict';

    // ---- small helpers ----

    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function str(v) { return v === null || v === undefined ? '' : (typeof v === 'string' ? v : (typeof v === 'number' && isFinite(v) ? String(v) : '')); }
    function clampStr(v, n, def) {
        if (v === undefined || v === null) return def;
        if (typeof v !== 'string' && !(typeof v === 'number' && isFinite(v))) return def;
        return ImpCore.clampText(String(v), n);
    }
    function num(v, lo, hi, def) {
        var n = typeof v === 'number' ? v : (typeof v === 'string' && v.trim() !== '' ? Number(v) : NaN);
        if (!isFinite(n)) return def;
        return n < lo ? lo : (n > hi ? hi : n);
    }
    function int(v, lo, hi) {
        var n = Math.trunc(num(v, lo, hi, lo));
        return n === 0 ? 0 : n;   // never -0
    }
    function bool(v) { return v === true; }
    function oneOf(v, list, def) { return list.indexOf(v) >= 0 ? v : def; }
    function hex(v) {
        var s = str(v).trim().toLowerCase();
        return /^#[0-9a-f]{6}$/.test(s) ? s : '';
    }
    function clone(v) { return v === undefined ? undefined : JSON.parse(JSON.stringify(v)); }
    function pick(o, a, b) {
        if (!isObj(o)) return undefined;
        return o[a] !== undefined ? o[a] : o[b];
    }

    // a moved toward b by k (0..1), as '#rrggbb'.
    function mixHex(a, b, k) {
        var out = '#';
        for (var i = 1; i < 7; i += 2) {
            var v = Math.round(parseInt(a.substr(i, 2), 16) * (1 - k) + parseInt(b.substr(i, 2), 16) * k);
            out += (v < 16 ? '0' : '') + v.toString(16);
        }
        return out;
    }

    // ---- units ----

    var PX = 300;
    function pt(n) { return n * PX / 72; }
    function mm(n) { return n * PX / 25.4; }
    function inch(n) { return n * PX; }
    function toPt(px) { return px * 72 / PX; }

    // ---- products (print-design §9.1) ----
    // w, h: the portrait trim (short side first), in px. orients: the
    // orientations the product offers. floors: the FLOORS row. nup: the Home
    // n-up sheet ({paper, orient, cols, rows, outer}), or null.

    var PAPERS = {
        letter: { key: 'letter', label: 'Letter', w: 612, h: 792 },
        a4: { key: 'a4', label: 'A4', w: 210 * 72 / 25.4, h: 297 * 72 / 25.4 }
    };

    // safe: the safe margin in the family's unit when it is not the usual
    // 0.25 in / 6 mm (pocket cards: 0.125 in / 3 mm).
    function product(key, label, family, cls, floors, sw, sh, orients, nup, safe) {
        var iso = family === 'iso';
        var u = iso ? mm : inch;
        return {
            key: key, label: label, family: family, cls: cls, floors: floors,
            w: u(sw), h: u(sh), orients: orients,
            safe: safe > 0 ? u(safe) : (iso ? mm(6) : inch(0.25)),
            bleed: iso ? mm(3) : inch(0.125),
            // As the shop reads it: long side first for a landscape-only product.
            size: (orients.length === 1 && orients[0] === 'landscape' ? sh + ' x ' + sw : sw + ' x ' + sh) + (iso ? ' mm' : ' in'),
            nup: nup || null
        };
    }

    var BOTH = ['portrait', 'landscape'], PORTRAIT = ['portrait'], LANDSCAPE = ['landscape'];
    var PRODUCTS = {
        letter: product('letter', 'Letter flyer', 'us', 'sheet', 'sheet', 8.5, 11, BOTH),
        a4: product('a4', 'A4 flyer', 'iso', 'sheet', 'sheet', 210, 297, BOTH),
        tabloid: product('tabloid', 'Tabloid poster', 'us', 'poster', 'poster', 11, 17, BOTH),
        a3: product('a3', 'A3 poster', 'iso', 'poster', 'poster', 297, 420, BOTH),
        half_letter: product('half_letter', 'Half-sheet handbill', 'us', 'handbill', 'handbill', 5.5, 8.5, PORTRAIT, { paper: 'letter', orient: 'landscape', cols: 2, rows: 1 }),
        quarter_letter: product('quarter_letter', 'Quarter-sheet handbill', 'us', 'handbill', 'handbill_small', 4.25, 5.5, PORTRAIT, { paper: 'letter', orient: 'portrait', cols: 2, rows: 2 }),
        a5: product('a5', 'A5 handbill', 'iso', 'handbill', 'handbill', 148, 210, PORTRAIT, { paper: 'a4', orient: 'landscape', cols: 2, rows: 1 }),
        a6: product('a6', 'A6 handbill', 'iso', 'handbill', 'handbill_small', 105, 148, PORTRAIT, { paper: 'a4', orient: 'portrait', cols: 2, rows: 2 }),
        // Pocket cards: landscape only (the short side first, as every row), ten to a
        // sheet with cut lines on the grid's outer edges too (cards leave sheet margins).
        card_us: product('card_us', 'Pocket card', 'us', 'card', 'card', 2, 3.5, LANDSCAPE, { paper: 'letter', orient: 'portrait', cols: 2, rows: 5, outer: true }, 0.125),
        card_iso: product('card_iso', 'Pocket card', 'iso', 'card', 'card', 55, 85, LANDSCAPE, { paper: 'a4', orient: 'portrait', cols: 2, rows: 5, outer: true }, 3)
    };
    var PRODUCT_KEYS = ['letter', 'a4', 'tabloid', 'a3', 'half_letter', 'quarter_letter', 'a5', 'a6', 'card_us', 'card_iso'];
    var FAMILY_TWIN = {
        letter: 'a4', a4: 'letter', tabloid: 'a3', a3: 'tabloid',
        half_letter: 'a5', a5: 'half_letter', quarter_letter: 'a6', a6: 'quarter_letter',
        card_us: 'card_iso', card_iso: 'card_us'
    };

    // Type floors and start sizes in points at final size (print-design §9.2).
    var FLOORS = {
        card: { body: 9, bodyStart: 9, title: 11, titleStart: 15, caps: 7, credit: 7 },
        handbill_small: { body: 9, bodyStart: 10, title: 16, titleStart: 26, caps: 8, credit: 7 },
        handbill: { body: 9, bodyStart: 11, title: 20, titleStart: 34, caps: 8, credit: 7 },
        sheet: { body: 11, bodyStart: 13, title: 28, titleStart: 56, caps: 10, credit: 7 },
        poster: { body: 18, bodyStart: 22, title: 81, titleStart: 110, caps: 14, credit: 7 },
        sign: { body: 18, bodyStart: 22, title: 54, titleStart: 96, caps: 14, credit: 7 }
    };

    // ---- words tables (print-design §9.9) ----

    var TAGLINES = [
        'Live-action combat and roleplaying with foam weapons.',
        'Sword fighting, storytelling and crafts in the park.',
        'A medieval fantasy combat sport and arts community.',
        'Foam swords, real friends. Come play.',
        'Fight, craft and tell stories with us.'
    ];
    // In display order. No age line exists anywhere (PS-04).
    var CLAIMS = {
        new_players: 'New players welcome',
        no_experience: 'No experience needed',
        loaner_gear: 'Loaner gear available',
        free_to_try: 'Free to try'
    };
    var CLAIM_KEYS = Object.keys(CLAIMS);
    var CTA = { event: 'Scan for dates and directions', recruit: 'Scan to find us', sign: 'Scan to learn more' };
    var SIGN_WORDS = ['Registration', 'Troll', 'Parking', 'Feast'];
    var ARROWS = ['', 'left', 'right', 'up', 'down', 'up_left', 'up_right'];

    // ---- jobs and layouts ----

    var SIGN_PRODUCTS = ['letter', 'a4', 'tabloid', 'a3'];
    // layouts: [with a photo, without one]. qr: the default target kind
    // (recruit and table_sign follow Ruling P18 in applyBrand). levels: the
    // scopes whose chooser offers the job.
    var JOBS = {
        recruit: { key: 'recruit', label: 'Recruit for my park', product: 'letter', orient: 'portrait', layouts: ['poster', 'poster'], title: 'Come fight with us', tagline: true, cta: CTA.recruit, qr: 'scope', levels: ['park', 'kingdom'], products: null, orients: null },
        event_poster: { key: 'event_poster', label: 'Event poster', product: 'letter', orient: 'portrait', layouts: ['poster', 'poster'], title: '', tagline: false, cta: CTA.event, qr: 'event', levels: ['park', 'kingdom'], products: null, orients: null },
        event_handbill: { key: 'event_handbill', label: 'Event handbill', product: 'quarter_letter', orient: 'portrait', layouts: ['poster', 'poster'], title: '', tagline: false, cta: CTA.event, qr: 'event', levels: ['park', 'kingdom'], products: null, orients: null },
        table_sign: { key: 'table_sign', label: 'Demo table sign', product: 'letter', orient: 'landscape', layouts: ['table_sign', 'table_sign'], title: 'Ask us about Amtgard', tagline: true, cta: CTA.sign, qr: 'scope', levels: ['park', 'kingdom', 'amtgard'], products: SIGN_PRODUCTS, orients: ['landscape'] },
        site_sign: { key: 'site_sign', label: 'Site sign', product: 'letter', orient: 'landscape', layouts: ['site_sign', 'site_sign'], title: '', tagline: false, cta: '', qr: 'none', levels: ['park', 'kingdom', 'amtgard'], products: SIGN_PRODUCTS, orients: ['landscape'] },
        custom: { key: 'custom', label: 'Flyer or poster', product: 'letter', orient: 'portrait', layouts: ['poster', 'poster'], title: '', tagline: false, cta: CTA.sign, qr: 'url', levels: ['amtgard'], products: null, orients: null }
    };
    var JOB_KEYS = ['recruit', 'event_poster', 'event_handbill', 'table_sign', 'site_sign', 'custom'];
    var EVENT_JOBS = ['event_poster', 'event_handbill'];
    var P18_JOBS = ['recruit', 'table_sign'];

    var FLYER_JOBS = ['recruit', 'event_poster', 'event_handbill', 'custom'];
    // max: how many photos a layout holds. One that holds several needs at least
    // PHOTOS_MIN, and arranges as many as it is given. share: Photo share sizes it.
    // scatter: loose prints on that SCATTER surface, which may overlap. shape, ground,
    // pattern: the layout takes that style. edge: it takes one, and this is its own.
    var PHOTOS_MIN = 2;
    var LAYOUTS = {
        poster: { key: 'poster', label: 'Poster', orients: BOTH, photo: true, max: 1, edge: 'battlements', pattern: true, jobs: FLYER_JOBS, notCards: true },
        photo_hero: { key: 'photo_hero', label: 'Photo on top', orients: BOTH, photo: true, max: 1, share: true, edge: 'straight', ground: true, pattern: true, jobs: FLYER_JOBS },
        event_card: { key: 'event_card', label: 'Event card', orients: BOTH, photo: true, max: 1, edge: 'straight', ground: true, pattern: true, jobs: FLYER_JOBS },
        photo_shape: { key: 'photo_shape', label: 'Photo in a shape', orients: BOTH, photo: true, max: 1, share: true, shape: true, ground: true, pattern: true, jobs: FLYER_JOBS, notCards: true },
        photo_plaque: { key: 'photo_plaque', label: 'Words on a plaque', orients: BOTH, photo: true, max: 1, share: true, pattern: true, jobs: FLYER_JOBS, notCards: true },
        poster_row: { key: 'poster_row', label: 'Poster, side by side', orients: BOTH, photo: true, max: 3, edge: 'battlements', jobs: FLYER_JOBS, notCards: true },
        photo_grid: { key: 'photo_grid', label: 'Photo grid', orients: BOTH, photo: true, max: 4, share: true, edge: 'straight', ground: true, pattern: true, jobs: FLYER_JOBS, notCards: true },
        photo_strip: { key: 'photo_strip', label: 'One big, more small', orients: BOTH, photo: true, max: 4, share: true, edge: 'straight', ground: true, pattern: true, jobs: FLYER_JOBS, notCards: true },
        photo_ends: { key: 'photo_ends', label: 'Photos around the words', orients: BOTH, photo: true, max: 4, share: true, ground: true, pattern: true, jobs: FLYER_JOBS, notCards: true },
        photo_banners: { key: 'photo_banners', label: 'Hanging banners', orients: BOTH, photo: true, max: 3, share: true, ground: true, pattern: true, jobs: FLYER_JOBS, notCards: true },
        photo_board: { key: 'photo_board', label: 'Pinned to a board', orients: BOTH, photo: true, max: 6, share: true, scatter: 'board', jobs: FLYER_JOBS, notCards: true },
        photo_wall: { key: 'photo_wall', label: 'Taped to a wall', orients: BOTH, photo: true, max: 6, share: true, scatter: 'wall', jobs: FLYER_JOBS, notCards: true },
        photo_table: { key: 'photo_table', label: 'Laid on a table', orients: BOTH, photo: true, max: 6, share: true, scatter: 'table', jobs: FLYER_JOBS, notCards: true },
        type_only: { key: 'type_only', label: 'Words only', orients: BOTH, photo: false, pattern: true, jobs: FLYER_JOBS },
        table_sign: { key: 'table_sign', label: 'Table sign', orients: ['landscape'], photo: false, jobs: ['table_sign'] },
        site_sign: { key: 'site_sign', label: 'Site sign', orients: ['landscape'], photo: false, jobs: ['site_sign'] }
    };
    var LAYOUT_KEYS = ['poster', 'photo_hero', 'photo_shape', 'photo_plaque', 'event_card', 'poster_row', 'photo_grid', 'photo_strip', 'photo_ends', 'photo_banners', 'photo_board', 'photo_wall', 'photo_table', 'type_only', 'table_sign', 'site_sign'];
    /** True for a layout that holds several photos. */
    function isMulti(layoutKey) { return !!LAYOUTS[layoutKey] && LAYOUTS[layoutKey].max > 1; }

    var SHAPE_KEYS = ImpCore.SHAPES.map(keyOf), PATTERN_KEYS = ImpCore.PATTERNS.map(keyOf);
    var EDGES = [{ key: 'straight', label: 'Straight' }].concat(ImpCore.EDGES), EDGE_KEYS = EDGES.map(keyOf);
    function keyOf(o) { return o.key; }
    function shapeOf(key) { return ImpCore.SHAPES[SHAPE_KEYS.indexOf(key)]; }
    /**
     * Which art choices change this design: {shape, edge (the one in use, or ''),
     * ground, pattern}. A photocopy-friendly flyer is always bare white paper, and
     * a pocket card is too small for a pattern.
     */
    function artFor(d) {
        var F = LAYOUTS[d.layout], n = d.photos.length, color = !d.style.mono;
        var ground = !!F.ground && color && (n > 0 || F.shape || F.max > 1);
        return {
            shape: !!F.shape,
            edge: F.edge ? d.style.edge || F.edge : '',
            ground: ground,
            pattern: !!F.pattern && color && PRODUCTS[d.product].cls !== 'card' && !(F.key === 'poster' && n) && !(ground && d.style.ground === 'paper')
        };
    }

    function jobProducts(job) {
        var J = JOBS[job];
        return (J && J.products) ? J.products.filter(function (k) { return !!PRODUCTS[k]; }) : PRODUCT_KEYS.slice();
    }
    function jobOrients(job, productKey) {
        var p = PRODUCTS[productKey], J = JOBS[job];
        if (!p) return [];
        if (!J || !J.orients) return p.orients.slice();
        var o = p.orients.filter(function (x) { return J.orients.indexOf(x) >= 0; });
        return o.length ? o : p.orients.slice();
    }

    /** The layouts a product and orientation offer, for a job when one is given (LAYOUT_KEYS order). */
    function layoutsFor(productKey, orient, job) {
        var p = PRODUCTS[productKey];
        if (!p || p.orients.indexOf(orient) < 0) return [];
        if (job && (!JOBS[job] || jobProducts(job).indexOf(productKey) < 0)) return [];
        return LAYOUT_KEYS.filter(function (k) {
            var L = LAYOUTS[k];
            return L.orients.indexOf(orient) >= 0 && !(L.notCards && p.cls === 'card') && (!job || L.jobs.indexOf(job) >= 0);
        });
    }

    /** The jobs a scope level ('park' | 'kingdom' | 'amtgard') offers on the chooser. */
    function jobsFor(level) {
        return JOB_KEYS.filter(function (k) { return JOBS[k].levels.indexOf(level) >= 0; });
    }

    /** The FLOORS row for a product and job: sign jobs on a sheet use 'sign'. */
    function floorKey(productKey, job) {
        var p = PRODUCTS[productKey];
        if (!p) return 'sheet';
        if ((job === 'table_sign' || job === 'site_sign') && p.cls === 'sheet') return 'sign';
        return p.floors;
    }

    // ---- geometry ----

    /** -> {product, orient, family, cls, floors, trim:{w,h}, bleed, safe:{x,y,w,h}, trimPt:{w,h}, bleedPt}, or null for an unknown product. An orientation the product lacks falls back to its first. */
    function pageGeom(productKey, orient) {
        var p = PRODUCTS[productKey];
        if (!p) return null;
        var o = p.orients.indexOf(orient) >= 0 ? orient : p.orients[0];
        var land = o === 'landscape';
        var w = land ? p.h : p.w, h = land ? p.w : p.h, s = p.safe;
        return {
            product: p.key, orient: o, family: p.family, cls: p.cls, floors: p.floors,
            trim: { w: w, h: h },
            bleed: p.bleed,
            safe: { x: s, y: s, w: w - 2 * s, h: h - 2 * s },
            trimPt: { w: toPt(w), h: toPt(h) },
            bleedPt: toPt(p.bleed)
        };
    }

    /**
     * mode 'home': the trim box; 'shop': the trim box grown by the bleed.
     * -> {mode, x, y, w, h, pxW, pxH}; pxW/pxH are the size rounded to whole
     * pixels (the marketing table's numbers: Letter 2625 x 3375, A4 2551 x 3579).
     */
    function viewport(geom, mode) {
        if (!geom) return null;
        var m = mode === 'shop' ? 'shop' : 'home';
        var b = m === 'shop' ? geom.bleed : 0;
        var w = geom.trim.w + 2 * b, h = geom.trim.h + 2 * b;
        return { mode: m, x: b ? -b : 0, y: b ? -b : 0, w: w, h: h, pxW: Math.round(w), pxH: Math.round(h) };
    }

    /**
     * The Home n-up sheet: null for products printed one per page. Cells tile
     * the sheet from its centre, row by row; cut lines run along every shared
     * cell edge across the whole grid (and the grid's outer edges when the
     * sheet asks for it), extended 18 pt past the grid and clipped to the
     * sheet. Everything in points, origin at the sheet's top-left.
     */
    function sheetGeom(productKey) {
        var p = PRODUCTS[productKey];
        if (!p || !p.nup) return null;
        var n = p.nup, paper = PAPERS[n.paper];
        var land = n.orient === 'landscape';
        var sw = land ? paper.h : paper.w, sh = land ? paper.w : paper.h;
        var g = pageGeom(productKey, p.orients[0]);
        var cw = g.trimPt.w, ch = g.trimPt.h;
        var gw = n.cols * cw, gh = n.rows * ch;
        var ox = (sw - gw) / 2, oy = (sh - gh) / 2;
        var cells = [], cutLines = [], EXT = 18;
        for (var r = 0; r < n.rows; r++) {
            for (var c = 0; c < n.cols; c++) cells.push({ x: ox + c * cw, y: oy + r * ch, w: cw, h: ch });
        }
        var y1 = Math.max(0, oy - EXT), y2 = Math.min(sh, oy + gh + EXT);
        var x1 = Math.max(0, ox - EXT), x2 = Math.min(sw, ox + gw + EXT);
        var c0 = n.outer ? 0 : 1, r0 = n.outer ? 0 : 1;
        for (var i = c0; i <= (n.outer ? n.cols : n.cols - 1); i++) cutLines.push({ x1: ox + i * cw, y1: y1, x2: ox + i * cw, y2: y2 });
        for (var j = r0; j <= (n.outer ? n.rows : n.rows - 1); j++) cutLines.push({ x1: x1, y1: oy + j * ch, x2: x2, y2: oy + j * ch });
        return {
            product: productKey, paper: paper.key, paperLabel: paper.label, orient: n.orient,
            sheetPt: { w: sw, h: sh }, cols: n.cols, rows: n.rows, count: n.cols * n.rows,
            cells: cells, cutLines: cutLines, cut: { w: 0.5, gray: 0.6, extend: EXT }
        };
    }

    /**
     * Crop marks for a Print-shop page: the page grows by 18 pt on every side
     * beyond the bleed; two 12 pt marks per corner, 0.25 pt, each on a trim
     * edge's line and starting at the bleed edge. Boxes are [x0, y0, x1, y1]
     * in points, origin at the page's top-left.
     */
    function cropMarks(geom) {
        if (!geom) return null;
        var M = 18, LEN = 12, b = geom.bleedPt, tw = geom.trimPt.w, th = geom.trimPt.h;
        var pw = tw + 2 * b + 2 * M, ph = th + 2 * b + 2 * M;
        var bx0 = M, by0 = M, bx1 = M + tw + 2 * b, by1 = M + th + 2 * b;
        var tx0 = M + b, ty0 = M + b, tx1 = tx0 + tw, ty1 = ty0 + th;
        var marks = [];
        [tx0, tx1].forEach(function (cx) {
            [ty0, ty1].forEach(function (cy) {
                var ex = cx === tx0 ? bx0 : bx1, dx = cx === tx0 ? -LEN : LEN;
                var ey = cy === ty0 ? by0 : by1, dy = cy === ty0 ? -LEN : LEN;
                marks.push({ x1: ex, y1: cy, x2: ex + dx, y2: cy });
                marks.push({ x1: cx, y1: ey, x2: cx, y2: ey + dy });
            });
        });
        return { pagePt: { w: pw, h: ph }, trimBox: [tx0, ty0, tx1, ty1], bleedBox: [bx0, by0, bx1, by1], marks: marks, lw: 0.25, margin: M };
    }

    /**
     * The output regions of a viewport, in whole output pixels with the origin
     * at the viewport's top-left: each photo rectangle (L.photoRects, else the
     * first photo item; never overlapping) clipped to the viewport is a 'jpeg'
     * region, and the rest is 'flat' rectangles, row by row (one photo: above,
     * left, right, below). An exact, disjoint cover of pxW x pxH.
     */
    function regions(L, vp) {
        var W = vp.pxW, H = vp.pxH;
        var whole = [{ kind: 'flat', x: 0, y: 0, w: W, h: H }];
        var rs = L && Array.isArray(L.photoRects) ? L.photoRects : [];
        if (!rs.length && L && Array.isArray(L.items)) rs = L.items.filter(function (i) { return i && i.kind === 'photo'; }).slice(0, 1);
        var sx = W / vp.w, sy = H / vp.h;
        function cl(v, max) { return v <= 0 ? 0 : (v >= max ? max : v); }
        rs = rs.map(function (r) {
            return {
                x0: cl(Math.round((r.x - vp.x) * sx), W), x1: cl(Math.round((r.x + r.w - vp.x) * sx), W),
                y0: cl(Math.round((r.y - vp.y) * sy), H), y1: cl(Math.round((r.y + r.h - vp.y) * sy), H)
            };
        }).filter(function (r) { return r.x1 > r.x0 && r.y1 > r.y0; });
        if (!rs.length) return whole;
        var ys = [0, H], out = [];
        rs.forEach(function (r) { ys.push(r.y0, r.y1); });
        ys.sort(function (a, b) { return a - b; });
        for (var i = 1; i < ys.length; i++) {
            var y0 = ys[i - 1], h = ys[i] - y0, x = 0;
            if (h <= 0) continue;
            rs.filter(function (r) { return r.y0 <= y0 && r.y1 > y0; }).sort(function (a, b) { return a.x0 - b.x0; }).forEach(function (r) {
                if (r.x0 > x) out.push({ kind: 'flat', x: x, y: y0, w: r.x0 - x, h: h });
                out.push({ kind: 'jpeg', x: r.x0, y: y0, w: r.x1 - r.x0, h: h });
                x = r.x1;
            });
            if (x < W) out.push({ kind: 'flat', x: x, y: y0, w: W - x, h: h });
        }
        return out;
    }

    /**
     * Rows to render a region in, each w * h <= maxPx (default 4 megapixels).
     * -> [{y, h, overlap}] (y absolute, like region.y): strip i draws rows
     * y .. y + h and the next strip overdraws its last `overlap` rows, so
     * the sum of (h - overlap) is the region's height. A region that fits is
     * one strip; split strips are multiples of 16 rows high (whole JPEG MCUs)
     * and overlap by at least 2 rows, so no viewer shows a seam.
     */
    function stripPlan(region, maxPx) {
        var W = Math.max(1, Math.round(region.w)), H = Math.max(0, Math.round(region.h));
        var y0 = Math.round(region.y) || 0;
        var cap = maxPx > 0 ? maxPx : 4e6;
        if (H <= 0) return [];
        var hMax = Math.floor(cap / W);
        if (hMax >= 16) hMax -= hMax % 16;
        if (hMax < 1) hMax = 1;
        if (H <= hMax) return [{ y: y0, h: H, overlap: 0 }];
        var OV = hMax > 2 ? 2 : 0;
        var rows = [], pos = 0;
        while (pos + hMax < H) {
            rows.push({ y: y0 + pos, h: hMax, overlap: OV });
            pos += hMax - OV;
        }
        var prev = rows[rows.length - 1];
        var hLast = H - pos;
        if (hMax >= 16) {
            var up = Math.ceil(hLast / 16) * 16;
            if (H - up > prev.y - y0) hLast = up;   // the previous strip must still contribute rows
        }
        var start = H - hLast;
        prev.overlap = (prev.y - y0 + prev.h) - start;
        rows.push({ y: y0 + start, h: hLast, overlap: 0 });
        return rows;
    }

    // ---- dates, by integer day math ----

    var WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var WD3 = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    // AP style, no periods: the short form in ranges across months ("Fri, July 30 – Sun, Aug 1").
    var MONTHS_SHORT = ['Jan', 'Feb', 'March', 'April', 'May', 'June', 'July', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];
    var MON3 = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

    function leap(y) { return (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0; }
    function monthDays(y, m) { return m === 2 ? (leap(y) ? 29 : 28) : ([4, 6, 9, 11].indexOf(m) >= 0 ? 30 : 31); }
    // Days since 1970-01-01 of a proleptic Gregorian date (H. Hinnant's days_from_civil).
    function dayNumber(y, m, d) {
        y -= m <= 2 ? 1 : 0;
        var era = Math.floor(y / 400);
        var yoe = y - era * 400;
        var doy = Math.floor((153 * ((m + 9) % 12) + 2) / 5) + d - 1;
        var doe = yoe * 365 + Math.floor(yoe / 4) - Math.floor(yoe / 100) + doy;
        return era * 146097 + doe - 719468;
    }
    /** 'YYYY-MM-DD' -> {y, m, d, n, wd} or null for anything that is not a real date. */
    function parseIso(iso) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(typeof iso === 'string' ? iso : '');
        if (!m) return null;
        var y = +m[1], mo = +m[2], d = +m[3];
        if (mo < 1 || mo > 12 || d < 1 || d > monthDays(y, mo)) return null;
        var n = dayNumber(y, mo, d);
        return { y: y, m: mo, d: d, n: n, wd: (((n + 4) % 7) + 7) % 7 };
    }
    function isoOk(v) { return parseIso(v) ? v : ''; }

    /** The weekday of an ISO date ('Tuesday'), '' when the date does not exist. */
    function weekdayOf(iso) {
        var p = parseIso(iso);
        return p ? WEEKDAYS[p.wd] : '';
    }

    // 'HH:MM' (or 'HH:MM:SS') -> minutes after midnight, or null.
    function parseTime(t) {
        var m = /^(\d{1,2}):(\d{2})(?::\d{2})?$/.exec(typeof t === 'string' ? t.trim() : '');
        if (!m) return null;
        var h = +m[1], mi = +m[2];
        if (h > 23 || mi > 59) return null;
        return h * 60 + mi;
    }
    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function timeOk(t) {
        var v = parseTime(t);
        return v === null ? '' : pad2(Math.floor(v / 60)) + ':' + pad2(v % 60);
    }
    function fmt12(min) {
        if (min === 720) return 'Noon';
        if (min === 0) return 'Midnight';
        var h = Math.floor(min / 60), mi = min % 60;
        var suf = h < 12 ? 'AM' : 'PM', h12 = h % 12 || 12;
        return h12 + (mi ? ':' + pad2(mi) : '') + ' ' + suf;
    }
    function fmt24(min) { return pad2(Math.floor(min / 60)) + ':' + pad2(min % 60); }
    function clock(min, h24) { return h24 ? fmt24(min) : fmt12(min); }

    function span(when) {
        var s = parseIso(when.start), e = parseIso(when.end);
        if (!s) return null;
        if (e && e.n <= s.n) e = null;
        return { s: s, e: e };
    }

    /**
     * The printed date. English only; the weekday is computed, never typed.
     * "Saturday, March 13, 2027" · "Fri–Sun · June 11–13, 2027" ·
     * "Fri, July 30 – Sun, Aug 1, 2027" · "Thu, Dec 30, 2027 – Sat, Jan 1, 2028".
     * showYear false drops the year(s); mode 'manual' returns when.manual.
     */
    function dateText(when) {
        if (!isObj(when)) return '';
        if (when.mode === 'manual') return str(when.manual);
        var sp = span(when);
        if (!sp) return '';
        var s = sp.s, e = sp.e, yr = when.showYear !== false;
        if (!e) return WEEKDAYS[s.wd] + ', ' + MONTHS[s.m - 1] + ' ' + s.d + (yr ? ', ' + s.y : '');
        if (s.y === e.y && s.m === e.m) {
            return WD3[s.wd] + '–' + WD3[e.wd] + ' · ' + MONTHS[s.m - 1] + ' ' + s.d + '–' + e.d + (yr ? ', ' + s.y : '');
        }
        var a = WD3[s.wd] + ', ' + MONTHS_SHORT[s.m - 1] + ' ' + s.d;
        var b = WD3[e.wd] + ', ' + MONTHS_SHORT[e.m - 1] + ' ' + e.d;
        if (s.y === e.y) return a + ' – ' + b + (yr ? ', ' + e.y : '');
        return a + (yr ? ', ' + s.y : '') + ' – ' + b + (yr ? ', ' + e.y : '');
    }

    /**
     * The printed time: '' with no start time. One day "10 AM – 5 PM" or
     * "10 AM"; several days "Starts Fri 10 AM · Ends Sun 5 PM". Minutes only
     * when not zero; 12:00 is "Noon"; h24 prints "10:00 – 17:00".
     */
    function timeText(when) {
        if (!isObj(when)) return '';
        var st = parseTime(when.startTime);
        if (st === null) return '';
        var et = parseTime(when.endTime), h24 = when.h24 === true;
        var sp = span(when);
        if (sp && sp.e) {
            return 'Starts ' + WD3[sp.s.wd] + ' ' + clock(st, h24) + (et !== null ? ' · Ends ' + WD3[sp.e.wd] + ' ' + clock(et, h24) : '');
        }
        return clock(st, h24) + (et !== null ? ' – ' + clock(et, h24) : '');
    }

    /** {day:'13', mon:'MAR'}; one month's range {day:'11–13', mon:'JUN'}; across months the start. Empty for a written date. */
    function dateTile(when) {
        var none = { day: '', mon: '' };
        if (!isObj(when) || when.mode === 'manual') return none;
        var sp = span(when);
        if (!sp) return none;
        var s = sp.s, e = sp.e;
        if (e && e.y === s.y && e.m === s.m) return { day: s.d + '–' + e.d, mon: MON3[s.m - 1] };
        return { day: String(s.d), mon: MON3[s.m - 1] };
    }

    /** The date line next to a date tile: the weekdays (the tile has the rest); the whole date when the tile can't hold it. */
    function dateBesideTile(when) {
        var sp = dateTile(when).day ? span(when) : null;
        if (!sp || (sp.e && (sp.e.m !== sp.s.m || sp.e.y !== sp.s.y))) return dateText(when);
        return sp.e ? WEEKDAYS[sp.s.wd] + '–' + WEEKDAYS[sp.e.wd] : WEEKDAYS[sp.s.wd];
    }

    // ---- schedules (park days) ----

    var RECURRENCES = ['weekly', 'monthly', 'week-of-month', 'every-x-weeks'];
    var PURPOSES = ['park-day', 'fighter-practice', 'arts-day', 'other'];
    var PURPOSE_LEAD = { 'fighter-practice': 'Fighter practice', 'arts-day': 'Arts day' };
    var SCHEDULE_MAX = 12, SCHEDULE_ON_MAX = 3;

    function weekdayName(v) {
        var s = str(v).trim().toLowerCase();
        for (var i = 0; i < 7; i++) if (WEEKDAYS[i].toLowerCase() === s) return WEEKDAYS[i];
        return '';
    }
    function ordinal(n) {
        var t = n % 100, u = n % 10;
        var suf = (t >= 11 && t <= 13) ? 'th' : (u === 1 ? 'st' : (u === 2 ? 'nd' : (u === 3 ? 'rd' : 'th')));
        return n + suf;
    }

    /** One schedule entry in the doc's shape, from the doc's own rows or a park's days. */
    function schedEntry(x) {
        if (!isObj(x)) return null;
        return {
            id: int(x.id, 0, 2147483647),
            on: bool(x.on),
            recurrence: oneOf(x.recurrence, RECURRENCES, 'weekly'),
            weekDay: weekdayName(x.weekDay),
            weekOfMonth: int(x.weekOfMonth, 0, 5),
            monthDay: int(x.monthDay, 0, 31),
            weekInterval: int(x.weekInterval, 0, 52),
            time: timeOk(x.time),
            purpose: oneOf(x.purpose, PURPOSES, 'park-day'),
            description: clampStr(x.description, 120, ''),
            online: bool(x.online),
            alternate: bool(x.alternate),
            place: clampStr(x.place, 120, '')
        };
    }

    /**
     * One park day in plain words: "Every Saturday · 1 PM", "Fighter practice ·
     * Wednesdays 6 PM", "2nd Sunday of the month · Noon", "The 15th of every
     * month · 7 PM", "Every other Thursday · 7 PM". An alternate place and
     * "Online" are appended. '' for a day that can't be written.
     */
    function scheduleLine(day, h24) {
        var d = schedEntry(day);
        if (!d) return '';
        var t = parseTime(d.time), tt = t === null ? '' : clock(t, h24 === true);
        var lead = d.purpose === 'other' ? d.description.trim() : (PURPOSE_LEAD[d.purpose] || '');
        var wd = d.weekDay, phrase;
        function withTime(p) { return p + (tt ? ' · ' + tt : ''); }
        if (d.recurrence === 'monthly') {
            if (d.monthDay < 1) return '';
            phrase = withTime('The ' + ordinal(d.monthDay) + ' of every month');
        } else if (d.recurrence === 'week-of-month') {
            if (!wd || d.weekOfMonth < 1) return '';
            phrase = withTime((d.weekOfMonth >= 5 ? 'Last' : ordinal(d.weekOfMonth)) + ' ' + wd + ' of the month');
        } else if (d.recurrence === 'every-x-weeks' && d.weekInterval >= 2) {
            if (!wd) return '';
            phrase = withTime(d.weekInterval === 2 ? 'Every other ' + wd : 'Every ' + d.weekInterval + ' weeks on ' + wd);
        } else {
            if (!wd) return '';
            phrase = lead ? wd + 's' + (tt ? ' ' + tt : '') : withTime('Every ' + wd);
        }
        var line = (lead ? lead + ' · ' : '') + phrase;
        if (d.alternate && d.place.trim()) line += ' · ' + d.place.trim();
        if (d.online) line += ' · Online';
        return line;
    }

    // ---- fee, place, addresses, file names ----

    function money(a) {
        var cents = Math.round(a * 100);
        return cents % 100 === 0 ? String(cents / 100) : (cents / 100).toFixed(2);
    }

    /** '' for no fee; else "{label}: {symbol}{amount}" ("Site fee: $15", cents only when there are cents). Never "$0". */
    function feeText(fee) {
        if (!isObj(fee)) return '';
        var a = num(fee.amount, -Infinity, Infinity, NaN);
        if (!(a > 0)) return '';
        var label = str(fee.label).trim() || 'Site fee';
        var symbol = typeof fee.symbol === 'string' ? fee.symbol : '$';
        return label + ': ' + symbol + money(a);
    }

    var STATE_ABBR = {
        alabama: 'AL', alaska: 'AK', arizona: 'AZ', arkansas: 'AR', california: 'CA', colorado: 'CO', connecticut: 'CT', delaware: 'DE',
        florida: 'FL', georgia: 'GA', hawaii: 'HI', idaho: 'ID', illinois: 'IL', indiana: 'IN', iowa: 'IA', kansas: 'KS', kentucky: 'KY',
        louisiana: 'LA', maine: 'ME', maryland: 'MD', massachusetts: 'MA', michigan: 'MI', minnesota: 'MN', mississippi: 'MS',
        missouri: 'MO', montana: 'MT', nebraska: 'NE', nevada: 'NV', 'new hampshire': 'NH', 'new jersey': 'NJ', 'new mexico': 'NM',
        'new york': 'NY', 'north carolina': 'NC', 'north dakota': 'ND', ohio: 'OH', oklahoma: 'OK', oregon: 'OR', pennsylvania: 'PA',
        'rhode island': 'RI', 'south carolina': 'SC', 'south dakota': 'SD', tennessee: 'TN', texas: 'TX', utah: 'UT', vermont: 'VT',
        virginia: 'VA', washington: 'WA', 'west virginia': 'WV', wisconsin: 'WI', wyoming: 'WY', 'district of columbia': 'DC',
        alberta: 'AB', 'british columbia': 'BC', manitoba: 'MB', 'new brunswick': 'NB', 'newfoundland and labrador': 'NL',
        'nova scotia': 'NS', ontario: 'ON', 'prince edward island': 'PE', quebec: 'QC', saskatchewan: 'SK'
    };
    // Does the address hold these words as a comma part of their own ("…, Austin, TX 78701")? Its first part must match whole ("Austin St" is a street).
    function hasWords(address, w) {
        if (!w) return false;
        var want = w.toLowerCase();
        return address.split(',').some(function (part, i) {
            var p = part.trim().toLowerCase();
            return p === want || (i > 0 && p.indexOf(want + ' ') === 0);
        });
    }

    /** Up to two lines: the place's name, then "address, city, province" (without a name: the address, then "city, province"). */
    function placeLines(place) {
        if (!isObj(place)) return [];
        var name = str(place.name).trim(), address = str(place.address).trim();
        // Most ORK addresses are pasted whole: a city or state already in the
        // address isn't printed twice, and a trailing country is left off.
        address = address.replace(/,?\s*\b(USA|U\.S\.A\.|United States(?: of America)?)\s*$/i, '');
        var city = str(place.city).trim(), prov = str(place.province).trim();
        if (hasWords(address, city)) {
            city = '';
            if (hasWords(address, prov) || hasWords(address, STATE_ABBR[prov.toLowerCase()] || '')) prov = '';
        }
        var cityLine = [city, prov].filter(Boolean).join(', ');
        var lines = name ? [name, [address, cityLine].filter(Boolean).join(', ')] : [address, cityLine];
        return lines.filter(Boolean).slice(0, 2);
    }

    /** The address printed under a QR code: scheme and "www." dropped (and a bare host's trailing slash). */
    function shortUrl(url) {
        var s = str(url).trim();
        s = s.replace(/^[a-z][a-z0-9+.\-]*:\/\//i, '').replace(/^www\./i, '');
        if (/^[^\/?#]+\/$/.test(s)) s = s.slice(0, -1);
        // The ORK's own addresses open without the file name.
        s = s.replace(/\/orkui\/index\.php\?Route=/, '/orkui/?Route=');
        return s;
    }

    var FOLD = [[/[ßẞ]/g, 'ss'], [/[æÆ]/g, 'ae'], [/[œŒ]/g, 'oe'], [/[øØ]/g, 'o'], [/[łŁ]/g, 'l'], [/[đĐðÐ]/g, 'd'], [/[þÞ]/g, 'th'], [/ı/g, 'i']];
    /** Lowercase ASCII words joined by '-', accents folded, everything else dropped, at most 40 characters. */
    function slug(text) {
        var s = str(text);
        FOLD.forEach(function (f) { s = s.replace(f[0], f[1]); });
        if (s.normalize) s = s.normalize('NFKD');
        s = s.replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
        if (s.length > 40) s = s.slice(0, 40).replace(/-+$/, '');
        return s;
    }

    /**
     * "rivermoor-spring-war-quarter-letter-4up-home.pdf": group, title,
     * product, "{n}up" when nup > 1 (true = the product's sheet count), mode.
     * An empty title falls back to the job key (optional seventh argument),
     * else "flyer"; an empty group is left out.
     */
    function fileName(group, title, productKey, mode, ext, nup, job) {
        var parts = [];
        var g = slug(group);
        if (g) parts.push(g);
        parts.push(slug(title) || slug(job) || 'flyer');
        var pk = slug(productKey);
        if (pk) parts.push(pk);
        var n = nup === true ? ((sheetGeom(productKey) || {}).count || 0) : num(nup, 0, 100, 0);
        if (n > 1) parts.push(Math.floor(n) + 'up');
        var m = slug(mode);
        if (m) parts.push(m);
        var e = str(ext).toLowerCase().replace(/[^a-z0-9]/g, '');
        return parts.join('-') + (e ? '.' + e : '');
    }

    // ---- the design document (print-design §4, version 1) ----

    var FLOOR_HEX = '#14285a', FLOOR_C2 = '#3a6db5', FLOOR_FONT = 'open-sans', DISPLAY_FONT = 'grenze';
    var FILL_MODES = ['solid', 'tone', 'custom'];
    var LOOK_KINDS = ['none', 'sepia', 'bw', 'tint', 'duotone'];
    var QR_KINDS = ['none', 'event', 'scope', 'website', 'url', 'vcard'];
    var SIZES3 = ['S', 'M', 'L'];

    function fontsLib() {
        if (nodeFonts) return nodeFonts;
        return root && root.ImpFonts ? root.ImpFonts : null;
    }
    // A font key the page can draw: when the registry is loaded it must list
    // the key; without it any well-formed key passes (the painter falls back).
    function fontOk(key) {
        var k = str(key);
        if (!/^[a-z0-9-]{1,40}$/.test(k)) return false;
        var F = fontsLib();
        if (!F || !Array.isArray(F.FONTS)) return true;
        for (var i = 0; i < F.FONTS.length; i++) if (F.FONTS[i] && F.FONTS[i].key === k) return true;
        return false;
    }

    function floorFill() { return { mode: 'solid', stops: [FLOOR_HEX], angle: 0 }; }
    function defaultLook() { return { kind: 'none', tint: '', strength: 1, brightness: 0, contrast: 0, saturation: 0, warmth: 0, dark: '' }; }

    function normFill(f) {
        if (!isObj(f)) return floorFill();
        var mode = oneOf(f.mode, FILL_MODES, 'solid');
        var stops = (Array.isArray(f.stops) ? f.stops : []).map(hex).filter(Boolean);
        if (!stops.length) return floorFill();
        if (mode === 'custom' && stops.length < 2) mode = 'solid';
        stops = stops.slice(0, mode === 'custom' ? 2 : 1);
        var a = num(f.angle, -Infinity, Infinity, 0);
        a = ((Math.round(a) % 360) + 360) % 360;
        return { mode: mode, stops: stops, angle: a };
    }
    // A fill in either shape: the doc's {mode, stops, angle} or the post
    // studio's and the brand's {mode, c1, c2, dir}. A tone fill runs bottom
    // to top (angle 0, as the studio's Fill control sets it) unless diagonal.
    function fillFromAny(f) {
        if (!isObj(f)) return floorFill();
        if (Array.isArray(f.stops) && f.stops.length) return normFill(f);
        var c1 = hex(f.c1), c2 = hex(f.c2);
        if (!c1) return floorFill();
        var mode = oneOf(f.mode, FILL_MODES, 'solid');
        return normFill({ mode: mode, stops: mode === 'custom' && c2 ? [c1, c2] : [c1], angle: f.dir === 'diagonal' ? 135 : (mode === 'tone' ? 0 : 90) });
    }
    function normLook(l) {
        if (!isObj(l)) return defaultLook();
        return {
            kind: oneOf(l.kind, LOOK_KINDS, 'none'),
            tint: hex(l.tint),
            strength: num(l.strength, 0, 1, 1),
            brightness: num(l.brightness, -1, 1, 0),
            contrast: num(l.contrast, -1, 1, 0),
            saturation: num(l.saturation, -1, 1, 0),
            warmth: num(l.warmth, -1, 1, 0),
            dark: hex(l.dark)
        };
    }
    function photoRef(p) {
        if (!isObj(p)) return null;
        var id = int(p.id !== undefined ? p.id : (p.PhotoId !== undefined ? p.PhotoId : p.photoId), 0, 2147483647);
        if (!(id > 0)) return null;
        var fx = p.fx !== undefined ? p.fx : p.FocalX, fy = p.fy !== undefined ? p.fy : p.FocalY;
        return { slot: 'hero', id: id, fx: num(fx, 0, 1, 0.5), fy: num(fy, 0, 1, 0.5), zoom: num(p.zoom, 1, 4, 1) };
    }
    // Each photo once, in order. The first is the lead: the largest, and the one another tool carries on with.
    function normPhotos(list) {
        var out = [], seen = {};
        (Array.isArray(list) ? list : []).forEach(function (p) {
            var r = photoRef(p);
            if (!r || seen[r.id]) return;
            seen[r.id] = true;
            if (out.length) r.slot = 'photo' + (out.length + 1);
            out.push(r);
        });
        return out;
    }
    function normPlace(p) {
        var o = isObj(p) ? p : {};
        return {
            name: clampStr(o.name, 120, ''),
            address: clampStr(o.address, 120, ''),
            city: clampStr(o.city, 120, ''),
            province: clampStr(o.province, 120, '')
        };
    }
    function normFee(f) {
        if (!isObj(f)) return null;
        var a = num(f.amount, -Infinity, Infinity, NaN);
        if (!(a > 0)) return null;
        return {
            amount: Math.round(Math.min(a, 1e7) * 100) / 100,
            label: clampStr(f.label, 40, '') || 'Site fee',
            symbol: typeof f.symbol === 'string' ? ImpCore.clampText(f.symbol, 4) : '$'
        };
    }
    var SNAP_KEYS = ['name', 'start', 'end', 'startTime', 'endTime', 'place', 'fee'];
    function normSnapshot(s) {
        if (!isObj(s)) return null;
        var o = {};
        SNAP_KEYS.forEach(function (k) { o[k] = clampStr(s[k], 200, ''); });
        return o;
    }
    function markKey(v) {
        var s = str(v);
        return /^[A-Za-z0-9_-]{1,40}$/.test(s) ? s : '';
    }

    /** True when some layout of this job prints a photo (a sign's don't). */
    function jobTakesPhoto(job) {
        return LAYOUT_KEYS.some(function (k) { return LAYOUTS[k].photo && LAYOUTS[k].jobs.indexOf(job) >= 0; });
    }
    function defaultLayout(job, hasPhoto, offered) {
        var want = JOBS[job].layouts[hasPhoto ? 0 : 1];
        if (offered.indexOf(want) >= 0) return want;
        want = hasPhoto ? 'photo_hero' : 'type_only';   // a pocket card has no poster
        return offered.indexOf(want) >= 0 ? want : (offered[0] || want);
    }

    function baseDoc(job) {
        var J = JOBS[job];
        return {
            v: 1,
            job: job,
            layout: J.layouts[1],
            product: J.product,
            orient: J.orient,
            photos: [],
            credit: { show: false },
            text: {
                title: J.title, tagline: J.tagline ? TAGLINES[0] : '', claims: [],
                host: '', extra: '', cta: J.cta, footer: '',
                fee: null,
                sign: { word: job === 'site_sign' ? SIGN_WORDS[0] : '', arrow: '' }
            },
            when: { mode: 'auto', start: '', end: '', startTime: '', endTime: '', showYear: true, h24: false, manual: '' },
            schedule: [],
            place: { name: '', address: '', city: '', province: '' },
            qr: { kind: J.qr, eventId: 0, url: '', size: 'M', touched: false, vcard: { org: '', email: '', phone: '', url: '' } },
            style: {
                font: FLOOR_FONT, bodyFont: FLOOR_FONT, fontTouched: false, titleScale: 1,
                fill: floorFill(), fillTouched: false,
                accent: '', look: defaultLook(),
                border: 'none', hero: 'M',
                badge: { show: true, side: 'left', size: 'M', mark: '', markTouched: false },
                wordmark: true, mono: false, layoutTouched: false, mix: 0,
                shape: 'shield', edge: '', pattern: 'none', ground: 'color'
            },
            fill: { kind: 'none', eventId: 0, detailId: 0, parkId: 0, snapshot: null }
        };
    }

    /** Upgrades an older doc to the current version (identity in v1). */
    function migrateDoc(doc) {
        if (!isObj(doc)) return {};
        var out = {};
        Object.keys(doc).forEach(function (k) { out[k] = doc[k]; });
        return out;
    }

    /**
     * A valid version-1 doc from anything (an object or its JSON): unknown
     * keys dropped, bad values replaced by the job's defaults, strings clamped
     * by graphemes. The only way a doc enters the studio. Idempotent.
     */
    function normalizeDoc(raw) {
        if (typeof raw === 'string') {
            try { raw = JSON.parse(raw); } catch (e) { raw = null; }
        }
        var r = migrateDoc(raw);
        var job = JOBS[r.job] ? r.job : 'custom';
        var J = JOBS[job];
        var d = baseDoc(job);

        var prods = jobProducts(job);
        d.product = prods.indexOf(r.product) >= 0 ? r.product : (prods.indexOf(J.product) >= 0 ? J.product : prods[0]);
        var os = jobOrients(job, d.product);
        d.orient = os.indexOf(r.orient) >= 0 ? r.orient : (os.indexOf(J.orient) >= 0 ? J.orient : os[0]);
        d.photos = jobTakesPhoto(job) ? normPhotos(r.photos) : [];
        var offered = layoutsFor(d.product, d.orient, job);
        d.layout = offered.indexOf(r.layout) >= 0 ? r.layout : defaultLayout(job, d.photos.length > 0, offered);
        d.photos = d.photos.slice(0, LAYOUTS[d.layout].max || 1);   // no more than it places, so a photo's takedown reaches only what shows it
        d.credit = { show: bool(isObj(r.credit) && r.credit.show) };

        var t = isObj(r.text) ? r.text : {};
        var claims = Array.isArray(t.claims) ? t.claims : [];
        var sign = isObj(t.sign) ? t.sign : {};
        d.text = {
            title: clampStr(t.title, 120, d.text.title),
            tagline: clampStr(t.tagline, 160, d.text.tagline),
            claims: CLAIM_KEYS.filter(function (k) { return claims.indexOf(k) >= 0; }),
            host: clampStr(t.host, 160, ''),
            extra: clampStr(t.extra, 160, ''),
            cta: clampStr(t.cta, 80, d.text.cta),
            footer: clampStr(t.footer, 200, ''),
            fee: normFee(t.fee),
            sign: { word: clampStr(sign.word, 40, d.text.sign.word), arrow: oneOf(sign.arrow, ARROWS, '') }
        };

        var w = isObj(r.when) ? r.when : {};
        var start = isoOk(w.start), end = isoOk(w.end);
        if (!start || (end && parseIso(end).n <= parseIso(start).n)) end = '';
        d.when = {
            mode: oneOf(w.mode, ['auto', 'manual'], 'auto'),
            start: start, end: end,
            startTime: timeOk(w.startTime), endTime: timeOk(w.endTime),
            showYear: w.showYear !== false,
            h24: bool(w.h24),
            manual: clampStr(w.manual, 80, '')
        };

        var on = 0;
        d.schedule = (Array.isArray(r.schedule) ? r.schedule : []).map(schedEntry).filter(Boolean).slice(0, SCHEDULE_MAX);
        d.schedule.forEach(function (s) {
            if (s.on && on >= SCHEDULE_ON_MAX) s.on = false;
            if (s.on) on++;
        });

        d.place = normPlace(r.place);

        var q = isObj(r.qr) ? r.qr : {};
        var vc = isObj(q.vcard) ? q.vcard : {};
        d.qr = {
            kind: oneOf(q.kind, QR_KINDS, J.qr),
            eventId: int(q.eventId, 0, 2147483647),
            url: clampStr(q.url, 2000, ''),
            size: oneOf(q.size, SIZES3, 'M'),
            touched: bool(q.touched),
            vcard: { org: clampStr(vc.org, 120, ''), email: clampStr(vc.email, 120, ''), phone: clampStr(vc.phone, 40, ''), url: clampStr(vc.url, 500, '') }
        };

        var s = isObj(r.style) ? r.style : {};
        var b = isObj(s.badge) ? s.badge : {};
        d.style = {
            font: fontOk(s.font) ? s.font : FLOOR_FONT,
            bodyFont: fontOk(s.bodyFont) ? s.bodyFont : FLOOR_FONT,
            fontTouched: bool(s.fontTouched),
            titleScale: num(s.titleScale, 0.8, 1.4, 1),
            fill: normFill(s.fill),
            fillTouched: bool(s.fillTouched),
            accent: hex(s.accent),
            look: normLook(s.look),
            border: oneOf(s.border, ['none', 'keyline', 'mat'], 'none'),
            hero: oneOf(s.hero, SIZES3, 'M'),
            badge: {
                show: b.show !== false,
                side: oneOf(b.side, ['left', 'right'], 'left'),
                size: oneOf(b.size, SIZES3, 'M'),
                mark: markKey(b.mark),
                markTouched: bool(b.markTouched)
            },
            wordmark: s.wordmark !== false,
            mono: bool(s.mono),
            layoutTouched: bool(s.layoutTouched),
            mix: int(s.mix, 0, MIXES - 1),
            shape: oneOf(s.shape, SHAPE_KEYS, 'shield'),
            edge: oneOf(s.edge, EDGE_KEYS, ''),   // '': the layout's own
            pattern: oneOf(s.pattern, PATTERN_KEYS, 'none'),
            ground: oneOf(s.ground, ['color', 'paper'], 'color')
        };

        var f = isObj(r.fill) ? r.fill : {};
        d.fill = {
            kind: oneOf(f.kind, ['none', 'event', 'park'], 'none'),
            eventId: int(f.eventId, 0, 2147483647),
            detailId: int(f.detailId, 0, 2147483647),
            parkId: int(f.parkId, 0, 2147483647),
            snapshot: normSnapshot(f.snapshot)
        };
        return d;
    }

    function levelOf(ctx) {
        var l = str(ctx.level).toLowerCase();
        if (l === 'park' || l === 'kingdom' || l === 'amtgard') return l;
        var tok = str(ctx.scope);
        return tok.charAt(0) === 'p' ? 'park' : (tok.charAt(0) === 'k' ? 'kingdom' : (tok === 'a' ? 'amtgard' : ''));
    }

    /**
     * A new doc for a job (print-design §9.9). ctx: {level, photo, family
     * ('us' | 'iso'), product, brand, event, park, title, date}. The A-size
     * family swaps in the twin; a product the job allows wins. A brand (or the
     * navy floor) is applied; an event job fills from ctx.event; a recruiting
     * flyer on a park fills from ctx.park at once; a plan's title and date
     * fill what no event filled.
     */
    function newDoc(job, ctx) {
        ctx = isObj(ctx) ? ctx : {};
        job = JOBS[job] ? job : 'custom';
        var J = JOBS[job];
        var d = baseDoc(job);
        var prods = jobProducts(job);
        var prod = J.product;
        if (ctx.family === 'iso' && FAMILY_TWIN[prod] && prods.indexOf(FAMILY_TWIN[prod]) >= 0) prod = FAMILY_TWIN[prod];
        if (prods.indexOf(ctx.product) >= 0) prod = ctx.product;
        d.product = prod;
        var os = jobOrients(job, prod);
        d.orient = os.indexOf(J.orient) >= 0 ? J.orient : os[0];
        var ref = photoRef(ctx.photo);
        if (ref) d.photos = [ref];
        d.layout = defaultLayout(job, !!ref, layoutsFor(d.product, d.orient, job));
        d = applyBrand(d, ctx.brand || null, false);
        var evented = !!ctx.event && EVENT_JOBS.indexOf(job) >= 0;
        if (evented) d = applyEvent(d, ctx.event);
        else if (job === 'recruit' && levelOf(ctx) === 'park' && isObj(ctx.park)) d = applyPark(d, ctx.park);
        if (!evented) {
            if (str(ctx.title).trim()) d.text.title = ImpCore.clampText(str(ctx.title), 120);
            if (isoOk(ctx.date)) d.when.start = ctx.date;
        }
        return normalizeDoc(d);
    }

    // The event as ImpPrintStudioCore.eventOf gives it, checked; null when there is none.
    function eventFacts(ev) {
        if (!isObj(ev)) return null;
        var fee = ev.fee;
        var feeN = fee === null || fee === undefined || fee === '' ? NaN : num(fee, -Infinity, Infinity, NaN);
        return {
            eventId: int(ev.eventId, 0, 2147483647),
            detailId: int(ev.detailId, 0, 2147483647),
            name: str(ev.name),
            start: isoOk(ev.start),
            end: isoOk(ev.end),
            startTime: timeOk(ev.startTime),
            endTime: timeOk(ev.endTime),
            place: normPlace(ev.place),
            fee: feeN > 0 ? feeN : null,
            host: isObj(ev.host) ? str(ev.host.line) : '',
            heraldry: str(ev.heraldry),
            snapshot: normSnapshot(ev.snapshot)
        };
    }

    /**
     * Fills a doc from an ORK event: title, dates, times, place, fee (null
     * fee: no fee line; the user's label and symbol stay), host line, the QR
     * target (unless the user chose one), the event's heraldry as the badge
     * (unless the user chose a mark) and the fill snapshot. Returns a new doc.
     */
    function applyEvent(doc, event) {
        var d = normalizeDoc(doc);
        var e = eventFacts(event);
        if (!e) return d;
        d.text.title = ImpCore.clampText(e.name, 120);
        d.when.mode = 'auto';
        d.when.start = e.start;
        d.when.end = e.end;
        d.when.startTime = e.startTime;
        d.when.endTime = e.endTime;
        d.place = e.place;
        var old = d.text.fee;
        d.text.fee = e.fee === null ? null : { amount: e.fee, label: old ? old.label : 'Site fee', symbol: old ? old.symbol : '$' };
        d.text.host = e.host;
        if (!d.qr.touched) d.qr.kind = 'event';
        if (d.qr.kind === 'event') d.qr.eventId = e.eventId;
        if (e.heraldry && !d.style.badge.markTouched) d.style.badge.mark = 'event';
        d.fill = { kind: 'event', eventId: e.eventId, detailId: e.detailId, parkId: 0, snapshot: e.snapshot };
        return normalizeDoc(d);
    }

    /**
     * Fills a recruiting doc from the park: place, schedule (the first three
     * in-person days that can be written in words on, online days and days
     * scheduleLine cannot word off) and the fill source.
     */
    function applyPark(doc, park) {
        var d = normalizeDoc(doc);
        if (!isObj(park)) return d;
        d.place = normPlace(park);
        var on = 0;
        d.schedule = (Array.isArray(park.days) ? park.days : []).map(schedEntry).filter(Boolean).slice(0, SCHEDULE_MAX);
        d.schedule.forEach(function (s) {
            s.on = !s.online && on < SCHEDULE_ON_MAX && scheduleLine(s) !== '';
            if (s.on) on++;
        });
        d.fill = { kind: 'park', eventId: 0, detailId: 0, parkId: int(park.parkId, 0, 2147483647), snapshot: null };
        return normalizeDoc(d);
    }

    function list(v) { return Array.isArray(v) ? v : []; }
    function brandIsFloor(brand) {
        var p = isObj(brand) ? list(brand.palette)[0] : null;
        return !p || p.from === 'default';
    }
    function brandFillOf(brand) {
        var f = isObj(brand.fill) ? brand.fill : null;
        if (f) {
            var stops = list(f.stops).map(hex).filter(Boolean);
            var mode = oneOf(f.mode, FILL_MODES, 'solid');
            var angle = isFinite(f.angle) && f.angle !== null && f.angle !== '' ? Number(f.angle) : (f.dir === 'diagonal' ? 135 : (mode === 'tone' ? 0 : 90));
            if (stops.length) return normFill({ mode: mode, stops: stops, angle: angle });
            if (hex(f.c1)) return fillFromAny(f);
        }
        var p = hex(list(brand.palette)[0] && list(brand.palette)[0].hex);
        return p ? { mode: 'solid', stops: [p], angle: 0 } : floorFill();
    }

    /**
     * Applies a brand (null: navy and Open Sans). Fill and accent, fonts and
     * the badge mark change unless the user touched them (force overrides and
     * clears the touch); an auto-chosen event mark stays unless forced. A
     * brand at its floor (no colors of its own) gives the navy fill, no accent
     * and no mark, but its fonts (Open Sans when unset), required footer lines
     * and own website still apply. With any brand: an empty footer takes the
     * required lines, and an untouched recruiting or table-sign QR code takes
     * the brand's website when the scope saved it itself (Ruling P18; a
     * website read from the ORK park or kingdom record, websiteFrom 'ork', is
     * offered, never preselected). Returns a new doc.
     */
    function applyBrand(doc, brand, force) {
        var d = normalizeDoc(doc);
        var hasBrand = isObj(brand);
        var floor = !hasBrand || brandIsFloor(brand);
        var st = d.style;
        force = force === true;
        if (!st.fillTouched || force) {
            st.fill = floor ? floorFill() : brandFillOf(brand);
            var acc = '';
            if (!floor) list(brand.palette).some(function (c) { if (c && c.role === 'accent' && hex(c.hex)) { acc = hex(c.hex); return true; } return false; });
            st.accent = acc;
            st.fillTouched = false;
        }
        if (!st.fontTouched || force) {
            var fonts = hasBrand && isObj(brand.fonts) ? brand.fonts : {};
            var tk = isObj(fonts.title) ? fonts.title.key : '', bk = isObj(fonts.body) ? fonts.body.key : '';
            // No title face of the group's own: the house display face.
            if (!tk || fonts.title.from === 'default') tk = DISPLAY_FONT;
            st.font = fontOk(tk) ? tk : FLOOR_FONT;
            st.bodyFont = fontOk(bk) ? bk : FLOOR_FONT;
            st.fontTouched = false;
        }
        if (force || (!st.badge.markTouched && st.badge.mark !== 'event')) {
            var mark = '';
            if (!floor) {
                var marks = list(brand.marks).filter(isObj);
                var prim = marks.filter(function (m) { return m.primary; })[0] || marks[0];
                mark = prim ? markKey(prim.id) : '';
            }
            st.badge.mark = mark;
            st.badge.markTouched = false;
        }
        if (hasBrand) {
            var words = isObj(brand.words) ? brand.words : {};
            if (!d.text.footer) {
                var lines = list(words.requiredLines).map(function (l) { return str(isObj(l) ? l.text : l).trim(); }).filter(Boolean);
                d.text.footer = ImpCore.clampText(lines.join(' · '), 200);
            }
            var site = str(words.website).trim();
            if (/^https?:\/\/\S+$/i.test(site) && str(words.websiteFrom) !== 'ork' && !d.qr.touched && P18_JOBS.indexOf(d.job) >= 0 &&
                (d.qr.kind === 'scope' || (d.qr.kind === 'url' && !d.qr.url))) {
                d.qr.kind = 'url';
                d.qr.url = ImpCore.clampText(site, 2000);
            }
        }
        return normalizeDoc(d);
    }

    /** Moves the doc to another product the job allows, keeping the content; orientation and layout follow when the product lacks them. */
    function switchProduct(doc, productKey) {
        var d = normalizeDoc(doc);
        if (jobProducts(d.job).indexOf(productKey) < 0) return d;
        d.product = productKey;
        var J = JOBS[d.job];
        var os = jobOrients(d.job, productKey);
        if (os.indexOf(d.orient) < 0) d.orient = os.indexOf(J.orient) >= 0 ? J.orient : os[0];
        var offered = layoutsFor(d.product, d.orient, d.job);
        if (offered.indexOf(d.layout) < 0) d.layout = defaultLayout(d.job, d.photos.length > 0, offered);
        return normalizeDoc(d);
    }

    /** The paper family switch ('us' | 'iso'): the current product's twin. */
    function switchFamily(doc, family) {
        var d = normalizeDoc(doc);
        var p = PRODUCTS[d.product];
        if (!p || p.family === family || (family !== 'us' && family !== 'iso')) return d;
        var twin = FAMILY_TWIN[d.product];
        return PRODUCTS[twin] ? switchProduct(d, twin) : d;
    }

    /**
     * Removes photo references the photo map (an object keyed by id) does
     * not hold. -> {doc, dropped:[ids]}. When the photo goes and
     * the user never chose a layout, the job's no-photo layout takes over.
     */
    function reconcile(doc, photoMap) {
        var d = normalizeDoc(doc);
        var dropped = [];
        d.photos = d.photos.filter(function (p) {
            if (photoIn(photoMap, p.id)) return true;
            dropped.push(p.id);
            return false;
        });
        if (dropped.length && !d.photos.length && (!d.style.layoutTouched || isMulti(d.layout))) {
            d.layout = defaultLayout(d.job, false, layoutsFor(d.product, d.orient, d.job));
        }
        return { doc: normalizeDoc(d), dropped: dropped };
    }

    function changeDate(iso, other) {
        var p = parseIso(iso), q = parseIso(other);
        if (!p) return str(iso);
        return MONTHS_SHORT[p.m - 1] + ' ' + p.d + (q && q.y !== p.y ? ', ' + p.y : '');
    }
    function changeTime(t) {
        var v = parseTime(t);
        return v === null ? str(t) : fmt12(v);
    }
    function changeFee(v, symbol) {
        var a = num(v, -Infinity, Infinity, NaN);
        return a > 0 ? symbol + money(a) : '';
    }

    /**
     * One line per event change on reopen ({field, from, to} or the server's
     * {Field, From, To}): "Date moved from June 11 to June 18", "Time changed
     * from 10 AM to 11 AM", "Site fee added: $12.50", "End date removed".
     */
    function eventChangeText(change, symbol) {
        if (!isObj(change)) return '';
        var field = str(pick(change, 'field', 'Field'));
        var from = str(pick(change, 'from', 'From')).trim(), to = str(pick(change, 'to', 'To')).trim();
        var sym = typeof symbol === 'string' ? symbol : '$';
        var label, verb = 'changed', a = from, b = to;
        switch (field) {
            case 'start': label = 'Date'; verb = 'moved'; a = changeDate(from, to); b = changeDate(to, from); break;
            case 'end': label = 'End date'; verb = 'moved'; a = changeDate(from, to); b = changeDate(to, from); break;
            case 'startTime': label = 'Time'; a = changeTime(from); b = changeTime(to); break;
            case 'endTime': label = 'End time'; a = changeTime(from); b = changeTime(to); break;
            case 'place': label = 'Place'; break;
            case 'name': label = 'Name'; break;
            case 'fee': label = 'Site fee'; a = changeFee(from, sym); b = changeFee(to, sym); break;
            default:
                return field ? field.charAt(0).toUpperCase() + field.slice(1) + ' changed' : '';
        }
        if (a && b) return label + ' ' + verb + ' from ' + a + ' to ' + b;
        if (b) return label + ' added: ' + b;
        if (a) return label + ' removed';
        return label + ' changed';
    }

    /**
     * The studio-to-studio handoff object (print-design §11.2) for "Make the
     * matching post": {v, from:'print', photoId, focus, title, eventId, date,
     * place, placeParts, font, fill, look}. The fill carries both shapes (the
     * doc's stops/angle and the post studio's c1/c2/dir). The caller adds
     * scope and the time (ImpHandoff.pack).
     */
    function toHandoff(doc, photo) {
        var d = normalizeDoc(doc);
        var ref = d.photos[0] || photoRef(photo);
        var f = d.style.fill;
        var eventId = d.fill.kind === 'event' ? d.fill.eventId : (d.qr.kind === 'event' ? d.qr.eventId : 0);
        return {
            v: 1,
            from: 'print',
            photoId: ref ? ref.id : 0,
            focus: { fx: ref ? ref.fx : 0.5, fy: ref ? ref.fy : 0.5 },
            title: d.text.title,
            eventId: eventId,
            date: d.when.start,
            place: placeLines(d.place).join(', '),
            placeParts: clone(d.place),
            font: d.style.font,
            fill: {
                mode: f.mode, stops: f.stops.slice(), angle: f.angle,
                c1: f.stops[0], c2: f.stops[1] || FLOOR_C2, dir: f.angle % 90 === 0 ? 'across' : 'diagonal'
            },
            look: clone(d.style.look)
        };
    }

    /**
     * A doc from a handoff ("Make a flyer from this"): job event_poster with
     * an event, else custom; layout photo_hero when there is a photo. ctx as
     * newDoc's (ctx.event fills when it is the handoff's event). The handoff's
     * title, focus, font, fill and look win; its date and place fill only
     * when no event did. Carried fill and font count as the user's choices.
     * ctx.photoGone (true when the handoff's photo was looked up and is gone)
     * starts the doc without a photo instead of a reference to the missing one.
     */
    function fromHandoff(handoff, ctx) {
        var h = isObj(handoff) ? handoff : {};
        ctx = isObj(ctx) ? ctx : {};
        var eventId = int(h.eventId, 0, 2147483647);
        var facts = eventFacts(ctx.event);
        var ev = facts && (eventId === 0 || facts.eventId === eventId) ? ctx.event : null;
        var job = (eventId > 0 || ev) ? 'event_poster' : 'custom';
        // ctx.photoGone: the page looked the handoff's photo up and it is no
        // longer placeable, so the doc starts without it (no bare {id} ref).
        var photo = ctx.photo || (!ctx.photoGone && int(h.photoId, 0, 2147483647) > 0 ? { id: int(h.photoId, 0, 2147483647) } : null);
        var c = {};
        Object.keys(ctx).forEach(function (k) { c[k] = ctx[k]; });
        c.photo = photo;
        c.event = ev;
        c.title = '';
        c.date = '';
        var d = newDoc(job, c);
        if (d.photos.length) {
            if (isObj(h.focus)) {
                d.photos[0].fx = num(h.focus.fx, 0, 1, d.photos[0].fx);
                d.photos[0].fy = num(h.focus.fy, 0, 1, d.photos[0].fy);
            }
        }
        if (str(h.title).trim()) d.text.title = ImpCore.clampText(str(h.title), 120);
        if (!ev) {
            if (isoOk(h.date)) d.when.start = h.date;
            if (isObj(h.placeParts)) d.place = normPlace(h.placeParts);
            else if (str(h.place).trim()) d.place = normPlace({ name: h.place });
            if (eventId > 0 && !d.qr.touched) { d.qr.kind = 'event'; d.qr.eventId = eventId; }
        }
        if (fontOk(h.font)) { d.style.font = h.font; d.style.fontTouched = true; }
        if (isObj(h.fill)) { d.style.fill = fillFromAny(h.fill); d.style.fillTouched = true; }
        if (isObj(h.look)) d.style.look = normLook(h.look);
        return normalizeDoc(d);
    }

    // =====================================================================
    // Part 2: photos, credit, QR geometry, layouts as display lists,
    // preflight and printing instructions (print-design §9.2–§9.8).
    // =====================================================================

    var INK = '#111111', PAPER = '#ffffff';
    var EPS = 1e-6;
    var LK = 1.14, LK_TITLE = 1.08;   // line height per px: body, title

    function blockH(n, px, lineK) { return n ? (n - 1) * px * lineK + px * 1.2 : 0; }
    function fitsWhole(fit, text) { return fit.lines.join('').replace(/\s/g, '') === String(text).replace(/\s/g, ''); }
    function rect(x, y, w, h) { return { x: x, y: y, w: Math.max(0, w), h: Math.max(0, h) }; }
    function insetR(r, a) { return rect(r.x + a, r.y + a, r.w - 2 * a, r.h - 2 * a); }
    function interR(a, b) {
        var x0 = Math.max(a.x, b.x), y0 = Math.max(a.y, b.y);
        return rect(x0, y0, Math.min(a.x + a.w, b.x + b.w) - x0, Math.min(a.y + a.h, b.y + b.h) - y0);
    }
    function clamp01(v) { return v < 0 ? 0 : (v > 1 ? 1 : v); }

    // A face's size factors from the ImpFonts registry (1 when it isn't loaded).
    function faceOf(key) {
        var F = fontsLib();
        if (F && Array.isArray(F.FONTS)) {
            for (var i = 0; i < F.FONTS.length; i++) {
                var f = F.FONTS[i];
                if (f && f.key === key) return { scale: f.scale || 1, creditScale: f.creditScale || f.scale || 1 };
            }
        }
        return { scale: 1, creditScale: 1 };
    }

    // A record out of the photo map (an object keyed by id); null when it isn't there.
    function photoIn(map, id) {
        return isObj(map) && Object.prototype.hasOwnProperty.call(map, String(id)) && isObj(map[id]) ? map[id] : null;
    }
    function photoDims(photo) {
        if (!isObj(photo)) return null;
        var w = num(pick(photo, 'Width', 'width'), 0, 1e6, 0), h = num(pick(photo, 'Height', 'height'), 0, 1e6, 0);
        return w > 0 && h > 0 ? { w: w, h: h } : null;
    }

    // ---- photo crop and resolution (print-design §9.6) ----

    /** The source rectangle a slot shows: the largest slot-ratio rect in the photo, divided by zoom (1..4), centred on (fx, fy), clamped inside. */
    function photoCrop(photo, ref, slot) {
        var d = photoDims(photo);
        if (!d || !isObj(slot) || !(slot.w > 0) || !(slot.h > 0)) return null;
        var r = slot.w / slot.h;
        var bw = d.w / d.h > r ? d.h * r : d.w, bh = d.w / d.h > r ? d.h : d.w / r;
        var z = num(isObj(ref) ? ref.zoom : 1, 1, 4, 1);
        var w = bw / z, h = bh / z;
        var fx = num(isObj(ref) ? ref.fx : 0.5, 0, 1, 0.5), fy = num(isObj(ref) ? ref.fy : 0.5, 0, 1, 0.5);
        // The subject goes to the middle of the slot, or to (ax, ay) of it: a fireball's middle is not its box's.
        var x = Math.min(Math.max(fx * d.w - w * num(slot.ax, 0, 1, 0.5), 0), d.w - w);
        var y = Math.min(Math.max(fy * d.h - h * num(slot.ay, 0, 1, 0.5), 0), d.h - h);
        return { x: x, y: y, w: w, h: h };
    }
    function refCopy(ref) {
        var o = {};
        if (isObj(ref)) Object.keys(ref).forEach(function (k) { o[k] = ref[k]; });
        return o;
    }
    /** Multiplies the zoom; -> a new ref, zoom clamped to 1..4. */
    function zoomPhoto(ref, factor) {
        var o = refCopy(ref);
        var z = num(o.zoom, 1, 4, 1) * num(factor, 0, 100, 1);
        o.zoom = z < 1 ? 1 : (z > 4 ? 4 : z);
        return o;
    }
    /** Pixels per inch the photo prints at in a slot (slot in layout px at 300 dpi). */
    function effectivePpi(photo, ref, slot) {
        var c = photoCrop(photo, ref, slot);
        return c ? PX * c.w / slot.w : 0;
    }
    var PPI_LABELS = { sharp: 'Sharp', fine: 'Fine from a step back', soft: 'Blurry up close', small: 'Too small' };
    /** 'sharp' | 'fine' | 'soft' | 'small'; posters are seen from further away. */
    function ppiBand(ppi, cls) {
        var t = cls === 'poster' ? [150, 100, 75] : [200, 150, 100];
        var v = num(ppi, -Infinity, Infinity, 0);
        return v >= t[0] ? 'sharp' : (v >= t[1] ? 'fine' : (v >= t[2] ? 'soft' : 'small'));
    }
    /** The picker's badge: the band at zoom 1, focus centred. */
    function photoFitness(photo, slot, cls) {
        return ppiBand(effectivePpi(photo, { fx: 0.5, fy: 0.5, zoom: 1 }, slot), cls);
    }
    /** {ppi, band, maxIn}: maxIn is the largest size (in) the mark prints at 150 ppi, one decimal. */
    function badgeAdvice(badgePx, boxPx, cls) {
        var bp = num(badgePx, 0, 1e6, 0), box = num(boxPx, 0, 1e6, 0);
        var ppi = box > 0 ? PX * bp / box : 0;
        return { ppi: Math.round(ppi), band: ppiBand(ppi, cls), maxIn: Math.floor(bp / 150 * 10) / 10 };
    }

    // ---- credit (print-design §9.5) ----

    function creditReq(photo) {
        if (!isObj(photo)) return false;
        var v = photo.CreditRequired !== undefined ? photo.CreditRequired : (photo.credit_required !== undefined ? photo.credit_required : photo.creditRequired);
        return v === true || v === 1 || v === '1';
    }
    /** '' or 'Photo: {credit}': always for a credit-required photo, else only when doc.credit.show. */
    function creditFor(photo, doc) {
        if (!isObj(photo)) return '';
        var c = str(pick(photo, 'Credit', 'credit')).trim();
        if (!c) return '';
        var show = isObj(doc) && isObj(doc.credit) && doc.credit.show === true;
        return creditReq(photo) || show ? ImpCore.creditLine(c) : '';
    }

    /** One line for several photos: 'Photos: A, B', each name once. Same rule as creditFor for which are named. */
    function creditsFor(photos, doc) {
        var names = [], seen = {};
        list(photos).forEach(function (p) {
            var c = creditFor(p, doc) ? str(pick(p, 'Credit', 'credit')).trim() : '';
            if (!c || seen[c.toLowerCase()]) return;
            seen[c.toLowerCase()] = true;
            names.push(c);
        });
        return !names.length ? '' : names.length === 1 ? ImpCore.creditLine(names[0]) : 'Photos: ' + names.join(', ');
    }

    // ---- QR geometry (print-design §9.7) ----

    var QR_FLOOR_IN = { card_us: 1, card_iso: 1, quarter_letter: 1, a6: 1, half_letter: 1.5, a5: 1.5, letter: 2, a4: 2, tabloid: 3, a3: 3 };
    var QR_SIZE_K = { S: 0.8, M: 1, L: 1.3 };
    var QR_URL_LINES = 3;

    /**
     * True when the doc's QR choice has everything its target needs: an
     * event needs an event id, a web address a non-empty address, a contact
     * card its group name and one way to reach it (email, phone or web).
     * The scope and website kinds are always complete; 'none' never is.
     */
    function qrTargetComplete(qr) {
        var q = isObj(qr) ? qr : {};
        switch (q.kind) {
            case 'event': return int(q.eventId, 0, 2147483647) > 0;
            case 'scope':
            case 'website': return true;
            case 'url': return str(q.url).trim() !== '';
            case 'vcard': {
                var v = isObj(q.vcard) ? q.vcard : {};
                return str(v.org).trim() !== '' && (str(v.email).trim() !== '' || str(v.phone).trim() !== '' || str(v.url).trim() !== '');
            }
            default: return false;
        }
    }

    /** The QR box floor in inches: by product, and 3 in for every table sign. */
    function qrFloorIn(productKey, job) {
        if (job === 'table_sign') return 3;
        return QR_FLOOR_IN[productKey] || 2;
    }
    /** The QR box side in px (quiet zone included): M is the floor, L 1.3 x, S 0.8 x. */
    function qrBoxPx(productKey, job, size) {
        return Math.round(inch(qrFloorIn(productKey, job) * (QR_SIZE_K[size] || 1)));
    }
    function qrMatrix(m) {
        if (!isObj(m)) return null;
        var rows = Array.isArray(m.rows) ? m.rows : (Array.isArray(m.Rows) ? m.Rows : null);
        if (!rows || !rows.length) return null;
        var n = num(m.n !== undefined ? m.n : m.Size, 1, 177, rows.length);
        if (n !== rows.length) return null;
        return { n: n, rows: rows };
    }
    function qrMatrices(src) {
        if (!isObj(src)) return null;
        var mx = isObj(src.matrix) ? src.matrix : (isObj(src.Matrix) ? src.Matrix : src);
        var q = qrMatrix(pick(mx, 'q', 'Q')), m = qrMatrix(pick(mx, 'm', 'M'));
        return q || m ? { q: q, m: m } : null;
    }
    /**
     * The matrix and module size for a box: module = floor(box / (n + 8)) px
     * (4 quiet modules a side; the remainder goes to the quiet zone). Q first;
     * M when a Q module is under 0.5 mm and M's is larger. null without one.
     */
    function qrPick(matrices, boxPx) {
        var mats = qrMatrices(matrices);
        var box = Math.floor(num(boxPx, 0, 1e6, 0));
        if (!mats || !(box > 0)) return null;
        function geomOf(level, m) {
            var module = Math.floor(box / (m.n + 8));
            return { level: level, n: m.n, rows: m.rows, module: module, quiet: Math.floor((box - module * m.n) / 2), size: box };
        }
        if (!mats.q) return geomOf('M', mats.m);
        var a = geomOf('Q', mats.q);
        if (a.module < mm(0.5) && mats.m) {
            var b = geomOf('M', mats.m);
            if (b.module > a.module) return b;
        }
        return a;
    }
    function dark(v) { return v === '1' || v === 1 || v === true; }
    /** Horizontal runs of dark modules, [{x, y, w}] in module units, from rows of '0'/'1' strings (or arrays). */
    function qrRuns(rows) {
        var out = [];
        (Array.isArray(rows) ? rows : []).forEach(function (row, y) {
            var cells = typeof row === 'string' ? row.split('') : (Array.isArray(row) ? row : []);
            var x = 0;
            while (x < cells.length) {
                if (!dark(cells[x])) { x++; continue; }
                var s = x;
                while (x < cells.length && dark(cells[x])) x++;
                out.push({ x: s, y: y, w: x - s });
            }
        });
        return out;
    }
    // The QR reply as the studio holds it: ImpPrintAjax/qr's {kind, payload,
    // opens, matrix:{q,m}, warnings} or a bare {q, m, payload}.
    function qrReply(src) {
        if (!isObj(src)) return null;
        var kind = str(pick(src, 'kind', 'Kind'));
        var opens = pick(src, 'opens', 'Opens');
        var payload = str(pick(src, 'payload', 'Payload'));
        var url = opens !== undefined ? str(opens) : (kind !== 'vcard' && /^https?:\/\//i.test(payload) ? payload : '');
        if (kind === 'vcard') url = '';
        var warnings = list(pick(src, 'warnings', 'Warnings')).filter(isObj).map(function (w) {
            return { code: str(pick(w, 'code', 'Code')), message: str(pick(w, 'message', 'Message')) };
        }).filter(function (w) { return w.code; });
        return { mats: qrMatrices(src), url: url, warnings: warnings };
    }

    // An address broken only after / ? = & . (never mid-token). null when a
    // token is wider than the line or the lines run past maxLines.
    function urlLines(m, s, W, px, maxLines) {
        var toks = s.match(/[^\/?=&.]+[\/?=&.]*|[\/?=&.]+/g) || [];
        var lines = [], line = '';
        for (var i = 0; i < toks.length; i++) {
            var cand = line + toks[i];
            if (m(cand, px) <= W + EPS) { line = cand; continue; }
            if (!line || m(toks[i], px) > W + EPS) return null;
            lines.push(line);
            line = toks[i];
        }
        if (line) lines.push(line);
        return lines.length <= maxLines ? lines : null;
    }
    function fitUrl(m, s, W, maxH, maxLines, start, floor) {
        for (var px = start; ; px = Math.max(floor, px - 2)) {
            var lines = urlLines(m, s, W, px, maxLines);
            if (lines && blockH(lines.length, px, LK) <= maxH + EPS) return { px: px, lines: lines, cut: false };
            if (px <= floor) return null;
        }
    }

    // ---- layout (print-design §9.2–§9.4) ----

    var DROP_ORDER = ['wordmark', 'claims', 'tagline', 'host'];
    var HERO_SHARE = { S: 0.55, M: 0.6, L: 0.65 };
    // Loose prints: each centre as a part of a wide area (turned for a tall one)
    // and its tilt in degrees; `size` is each print's part of the area, `cols`
    // and `rows` how many share its width and height.
    var SCATTER_AT = {
        2: { size: 0.4, cols: 1.75, rows: 1, at: [[0.28, 0.34, -5], [0.72, 0.66, 4]] },
        3: { size: 0.3, cols: 2, rows: 2, at: [[0.25, 0.34, -6], [0.74, 0.33, 5], [0.5, 0.7, -2]] },
        4: { size: 0.26, cols: 2, rows: 2, at: [[0.26, 0.28, -5], [0.73, 0.27, 4], [0.29, 0.73, 3], [0.74, 0.72, -6]] },
        5: { size: 0.2, cols: 2.3, rows: 2.3, at: [[0.5, 0.5, 2], [0.21, 0.27, -6], [0.78, 0.26, 5], [0.22, 0.75, 4], [0.79, 0.74, -4]] },
        6: { size: 0.19, cols: 3.3, rows: 2.2, at: [[0.2, 0.28, -5], [0.51, 0.24, 3], [0.81, 0.3, 6], [0.21, 0.74, 4], [0.5, 0.73, -3], [0.8, 0.75, -6]] }
    };
    // tilt and size against SCATTER_AT; the print's white edge and its foot, as parts of its short side.
    var SCATTER = {
        board: { tilt: 1, size: 1, edge: 0.035, foot: 0.035, hold: 'pin' },
        wall: { tilt: 0.7, size: 0.92, edge: 0.045, foot: 0.15, hold: 'tape' },
        table: { tilt: 1.8, size: 1, edge: 0.035, foot: 0.035, hold: '' }
    };
    var MIXES = 8;   // ways 'Mix them up' arranges the prints: swapped across, down, and the other tilt

    /**
     * Ways to share a rectangle between n photos: (r, n, gutter) -> [rects],
     * the first the lead photo. 'even' splits the longer side, 'row' the width.
     */
    var TILES = {
        row: function (r, n, g) { return cuts(r, n, g, true); },
        even: function (r, n, g) { return cuts(r, n, g, r.w >= r.h); },
        grid: function (r, n, g) {
            if (n < 3) return TILES.even(r, n, g);
            if (n === 3) {
                var p = pair(r, 0.58, g, r.w >= r.h);
                return [p[0]].concat(cuts(p[1], 2, g, r.w < r.h));
            }
            return cuts(r, 2, g, false).reduce(function (a, row) { return a.concat(cuts(row, 2, g, true)); }, []);
        },
        strip: function (r, n, g) {
            if (n < 3) return pair(r, 0.64, g, r.w >= r.h);
            var p = pair(r, 0.66, g, false);
            return [p[0]].concat(cuts(p[1], n - 1, g, true));
        }
    };
    // r cut in two with a gutter between, the first taking share k, side by side or stacked.
    function pair(r, k, g, across) {
        var a = Math.round(((across ? r.w : r.h) - g) * k);
        return across ? [rect(r.x, r.y, a, r.h), rect(r.x + a + g, r.y, r.w - a - g, r.h)]
            : [rect(r.x, r.y, r.w, a), rect(r.x, r.y + a + g, r.w, r.h - a - g)];
    }
    function cuts(r, n, g, across) {
        if (n < 2) return [r];
        var step = ((across ? r.w : r.h) - g * (n - 1)) / n, out = [];
        for (var i = 0; i < n; i++) out.push(across ? rect(r.x + i * (step + g), r.y, step, r.h) : rect(r.x, r.y + i * (step + g), r.w, step));
        return out;
    }
    var BADGE_U = { S: 9, M: 12, L: 15 };
    // How far each edge reaches over the photo (u), and how far its line dips the other way, as a part of that.
    var EDGE_AMP = { flames: 6.5, battlements: 4, waves: 4, torn: 3, points: 3.5 }, EDGE_DIP = { waves: 0.36 };
    var GROW = 2.4;                    // how far past its start size text may grow into free space (k)
    var ACCENT = '#f2b233';            // the date pill when the group has no accent of its own

    /**
     * The display list of a design (print-design §9.3). ctx: {level,
     * wordmark:{rank,name}, badge:{w,h}|null, photos:{id:{Width, Height,
     * Credit, CreditRequired}}, qr: the QR reply or {q, m, payload}|null}.
     * measure(text, px, face) -> width in layout px. opts: {creditFloorPx,
     * geom} (geom: a pageGeom-shaped page, for tests and odd sizes).
     */
    function layout(doc, ctx, measure, opts) {
        var d = normalizeDoc(doc);
        ctx = isObj(ctx) ? ctx : {};
        opts = isObj(opts) ? opts : {};
        var g = isObj(opts.geom) && isObj(opts.geom.trim) && isObj(opts.geom.safe) ? opts.geom : pageGeom(d.product, d.orient);
        var F = FLOORS[isObj(opts.geom) && FLOORS[opts.geom.floors] ? opts.geom.floors : floorKey(d.product, d.job)];
        var cls = g.cls || 'sheet';
        var meas = typeof measure === 'function' ? measure : function (t, px) { return String(t).length * px * 0.55; };
        function M(face) { return function (t, px) { return meas(t, px, face); }; }
        var mTitle = M('title'), mBody = M('body'), mCredit = M('credit'), mCaps = M('caps');
        function mFor(face) { return face === 'title' ? mTitle : (face === 'caps' ? mCaps : mBody); }

        var tf = faceOf(d.style.font), bf = faceOf(d.style.bodyFont);
        var fl = {
            titlePx: pt(F.title), bodyPx: pt(F.body), capsPx: pt(F.caps),
            creditPx: Math.max(pt(F.credit) * bf.creditScale, num(opts.creditFloorPx, 0, 1e6, 0))
        };
        var sz = {
            title: Math.max(fl.titlePx, pt(F.titleStart) * d.style.titleScale * tf.scale),
            body: Math.max(fl.bodyPx, pt(F.bodyStart) * bf.scale),
            caps: Math.max(fl.capsPx, pt(F.caps) * 1.2)
        };
        sz.credit = Math.max(fl.creditPx, sz.body);

        var T = g.trim, B = g.bleed, SF = g.safe;
        var u = Math.min(T.w, T.h) / 100;
        var pad = Math.round(3 * u);
        var gap = Math.round(fl.bodyPx * 0.6);
        var mono = d.style.mono === true, isMat = d.style.border === 'mat';
        var frame = isMat ? rect(SF.x, SF.y, SF.w, SF.h) : rect(0, 0, T.w, T.h);
        var TS = d.style.border === 'keyline' ? insetR(SF, Math.round(pt(4))) : SF;

        // colours (§9.3)
        var fillStops = d.style.fill.mode === 'tone' ? ImpCore.toneStops(d.style.fill.stops[0]) : d.style.fill.stops.slice();
        var stop0 = fillStops[0];
        function areaOf(stops) {
            var ink = mono ? INK : ImpCore.readableText(stops).color;
            var on = stops[0], worst = Infinity;
            stops.forEach(function (s) { var c = ImpCore.contrastRatio(ink, s); if (c < worst) { worst = c; on = s; } });
            return { stops: stops, ink: ink, on: on };
        }
        var BAND = areaOf(mono ? [PAPER] : fillStops);
        var PAPER_AREA = { stops: [PAPER], ink: INK, on: PAPER };
        var onPaper = !mono && ImpCore.contrastRatio(stop0, PAPER) >= 4.5 ? stop0 : INK;   // fill-coloured ink on paper
        var ruleColor = !mono && ImpCore.contrastRatio(stop0, PAPER) >= 3 ? stop0 : INK;
        function accentOn(area) {
            var a = d.style.accent;
            return !mono && a && ImpCore.contrastRatio(a, area.on) >= 4.5 ? a : area.ink;
        }

        var L = {
            product: d.product, orient: g.orient || d.orient, layout: d.layout, job: d.job, cls: cls,
            geom: g, trim: { w: T.w, h: T.h }, bleed: B, safe: { x: SF.x, y: SF.y, w: SF.w, h: SF.h },
            items: [], photoRects: [], credit: null, creditBlocked: false, dropped: [], cut: [],
            qr: null, badge: null, mono: mono,
            floors: { bodyPx: fl.bodyPx, titlePx: fl.titlePx, capsPx: fl.capsPx, creditPx: fl.creditPx }
        };
        function push(it) { L.items.push(it); return it; }
        function drop(key) { if (L.dropped.indexOf(key) < 0) L.dropped.push(key); }
        function cutRole(role) { if (L.cut.indexOf(role) < 0) L.cut.push(role); }

        function fillItem(r, role, stops) {
            var it = { kind: 'fill', x: r.x, y: r.y, w: r.w, h: r.h, stops: mono ? [PAPER] : stops.slice(), angle: d.style.fill.angle, role: role };
            if (mono && role !== 'paper' && role !== 'plate') it.stroke = INK;
            return push(it);
        }
        // A background reaches past every trim edge it touches by the bleed (not inside a mat).
        function bg(r) {
            if (isMat) return r;
            var x0 = r.x, y0 = r.y, x1 = r.x + r.w, y1 = r.y + r.h;
            if (x0 <= EPS) x0 = -B;
            if (y0 <= EPS) y0 = -B;
            if (x1 >= T.w - EPS) x1 = T.w + B;
            if (y1 >= T.h - EPS) y1 = T.h + B;
            return rect(x0, y0, x1 - x0, y1 - y0);
        }
        function inner(r) { return interR(insetR(r, pad), TS); }

        function textItem(role, fit, face, box, align, ink, on, edit, lineK, track) {
            var x = align === 'center' ? box.x + box.w / 2 : (align === 'right' ? box.x + box.w : box.x);
            var it = {
                kind: 'text', role: role, lines: fit.lines.slice(), px: fit.px, lineH: fit.px * lineK, align: align,
                x: x, top: box.y, box: { x: box.x, y: box.y, w: box.w, h: box.h }, ink: ink, on: on,
                face: face, track: track || 0, cut: !!fit.cut, edit: edit
            };
            if (it.cut) cutRole(role);
            return push(it);
        }
        function widest(m, lines, px) {
            var w = 0;
            lines.forEach(function (l) { w = Math.max(w, m(l, px)); });
            return w;
        }

        // ---- blocks: {role(s), drop, fit(k, W, maxH) -> {h, cut, roles, place(x, y)}} ----
        // k runs 0 (every size at its floor) .. 1 (every size at its start).
        var NONE = { h: 0, cut: false, roles: [], place: function () {} };

        // The same size and line count with the lines evened out, so no last
        // word sits alone; a separator dot at a break is dropped.
        function evenLines(m, text, f, W) {
            var ws = str(text).trim().split(/\s+/), a = W * 0.4, b = W, lines = null;
            function wrap(w) {
                var out = [], line = '';
                for (var i = 0; i < ws.length; i++) {
                    if (m(ws[i], f.px) > w) return null;
                    var c = line ? line + ' ' + ws[i] : ws[i];
                    if (line && m(c, f.px) > w) { out.push(line); line = ws[i]; } else line = c;
                }
                out.push(line);
                return out.length <= f.lines.length ? out : null;
            }
            for (var i = 0; i < 8; i++) { var mid = (a + b) / 2, l = wrap(mid); if (l) { b = mid; lines = l; } else a = mid; }
            if (!lines) return f;
            return { px: f.px, cut: false, lines: lines.map(function (s) { return s.replace(/^·\s*|\s*·$/g, ''); }) };
        }
        function textBlock(role, text, face, start, floor, maxLines, o) {
            text = str(text).trim();
            if (!text) return null;
            o = o || {};
            var lk = face === 'title' ? LK_TITLE : LK, m = mFor(face);
            start = Math.max(start, floor);
            return {
                roles: [role], drop: o.drop || null,
                fit: function (k, W, maxH) {
                    // No larger than its longest word fits whole: a word is broken only at the floor.
                    var px = floor + (start - floor) * k;
                    var long = widest(m, text.split(/\s+/), px);
                    if (long > W) px = Math.max(floor, Math.floor(px * W / long));
                    var f = ImpCore.fitBox(m, text, W, maxH === undefined ? 1e9 : maxH, maxLines, px, floor, lk);
                    if (!f.lines.length) return { h: 0, cut: true, roles: [role], place: function () {} };
                    if (!f.cut && f.lines.length > 1) f = evenLines(m, text, f, W);
                    var h = blockH(f.lines.length, f.px, lk);
                    return {
                        h: h, cut: !!f.cut, roles: f.cut ? [role] : [],
                        place: function (x, y) {
                            textItem(role, f, face, rect(x, y, W, h), o.align || 'left', o.ink || o.area.ink, o.area.on, o.edit, lk, o.track);
                        }
                    };
                }
            };
        }

        // The group name (rank in tracked caps over the name) as a block of its own.
        function wordmarkBlock(area, align) {
            var wm = wordmark();
            if (!wm) return null;
            var lk = LK;
            return {
                roles: ['rank', 'name'], drop: 'wordmark',
                fit: function (k, W, maxH) {
                    var lim = maxH === undefined ? 1e9 : maxH;
                    var r = wm.rank ? ImpCore.fitBox(mCaps, wm.rank, W, lim, 1, fl.capsPx + (sz.caps - fl.capsPx) * k, fl.capsPx, lk) : null;
                    var rh = r && r.lines.length ? blockH(1, r.px, lk) : 0;
                    var ns = Math.max(fl.bodyPx, sz.body * 1.3);
                    var n = ImpCore.fitBox(mTitle, wm.name, W, Math.max(0, lim - rh), 2, fl.bodyPx + (ns - fl.bodyPx) * k, fl.bodyPx, LK_TITLE);
                    if (!n.lines.length) return { h: 0, cut: true, roles: ['rank', 'name'], place: function () {} };
                    var nh = blockH(n.lines.length, n.px, LK_TITLE);
                    var cut = !!n.cut || !!(r && r.cut);
                    return {
                        h: rh + nh, cut: cut, roles: cut ? ['name'] : [],
                        place: function (x, y) {
                            if (rh) textItem('rank', r, 'caps', rect(x, y, W, rh), align || 'left', area.ink, area.on, 'wordmark', lk, 0.12);
                            textItem('name', n, 'title', rect(x, y + rh, W, nh), align || 'left', area.ink, area.on, 'wordmark', LK_TITLE);
                        }
                    };
                }
            };
        }
        function wordmark() {
            if (!d.style.wordmark || !isObj(ctx.wordmark)) return null;
            var name = str(ctx.wordmark.name).trim(), rank = str(ctx.wordmark.rank).trim();
            return name ? { name: name, rank: rank } : null;
        }
        function badgeDims() {
            var b = ctx.badge;
            if (!d.style.badge.show || !isObj(b) || !(b.w > 0) || !(b.h > 0)) return null;
            return { w: b.w, h: b.h, ar: b.w / b.h };
        }
        function badgeItem(x, y, w, h) {
            var it = push({ kind: 'badge', x: x, y: y, w: w, h: h, backing: 'none' });
            if (!L.badge) L.badge = it;
            return it;
        }
        // Rank and name fitted into a fixed box, or null when they don't fit whole.
        function fitMarkText(W, H, align, k) {
            var wm = wordmark();
            if (!wm || W <= 0 || H <= 0) return null;
            k = k === undefined ? 1 : k;
            var ns = Math.max(fl.bodyPx, sz.body * 1.4);
            var r = wm.rank ? ImpCore.fitBox(mCaps, wm.rank, W, H, 1, fl.capsPx + (sz.caps - fl.capsPx) * k, fl.capsPx, LK) : null;
            if (r && (r.cut || !r.lines.length)) r = null;
            var rh = r ? blockH(1, r.px, LK) + Math.round(gap / 3) : 0;
            var n = ImpCore.fitBox(mTitle, wm.name, W, H - rh, 2, fl.bodyPx + (ns - fl.bodyPx) * k, fl.bodyPx, LK_TITLE);
            if (n.cut || !n.lines.length) return null;
            var nh = blockH(n.lines.length, n.px, LK_TITLE);
            return {
                h: rh + nh,
                place: function (x, y, area) {
                    if (r) textItem('rank', r, 'caps', rect(x, y, W, blockH(1, r.px, LK)), align, area.ink, area.on, 'wordmark', LK, 0.12);
                    textItem('name', n, 'title', rect(x, y + rh, W, nh), align, area.ink, area.on, 'wordmark', LK_TITLE);
                }
            };
        }

        // The badge with the group name beside it, at the top of a text column.
        // The row is as tall as the taller of the two, so the name is the
        // first thing the drop order takes (the badge stays): the block's
        // `without` is the badge alone.
        function badgeRowBlock(area) {
            var bd = badgeDims();
            if (!bd) return wordmarkBlock(area);
            var right = d.style.badge.side === 'right';
            function row(withName) {
                return {
                    roles: withName ? ['rank', 'name'] : [], drop: withName ? 'wordmark' : null,
                    without: withName ? row(false) : null,
                    fit: function (k, W, maxH) {
                        var bh = BADGE_U[d.style.badge.size] * u * (0.6 + 0.4 * k);
                        var bw = bh * Math.min(2, Math.max(0.5, bd.ar));
                        if (bw > W * 0.45) { bh *= W * 0.45 / bw; bw = W * 0.45; }
                        var lim = maxH === undefined ? 1e9 : maxH;
                        if (bh > lim + EPS) return { h: 0, cut: withName, roles: withName ? ['name'] : [], place: function () {} };
                        var mt = withName ? fitMarkText(W - bw - gap, lim, right ? 'right' : 'left', k) : null;
                        var h = Math.max(bh, mt ? mt.h : 0);
                        var lost = withName && !mt;
                        return {
                            h: h, cut: lost, roles: lost ? ['name'] : [],
                            place: function (x, y) {
                                var aw = bh * Math.min(bd.ar, bw / bh);   // the art fits the box
                                badgeItem(right ? x + W - aw : x, y + (h - bh) / 2, aw, bh);
                                if (mt) mt.place(right ? x : x + bw + gap, y + (h - mt.h) / 2, area);
                            }
                        };
                    }
                };
            }
            return row(!!wordmark());
        }

        // The badge large and centred with the group name under it, filling a panel.
        function markPanel(R, area, frac) {
            var bd = badgeDims();
            var bw = 0, bh = 0;
            if (bd) {
                bw = R.w * (frac || 0.5);
                bh = bw / bd.ar;
                if (bh > R.h * 0.55) { bh = R.h * 0.55; bw = bh * bd.ar; }
            }
            var mt = fitMarkText(R.w, R.h - (bd ? bh + gap : 0), 'center');
            if (!mt && wordmark()) drop('wordmark');
            var total = bh + (bd && mt ? gap : 0) + (mt ? mt.h : 0);
            var y = R.y + (R.h - total) / 2;
            if (bd) { badgeItem(R.x + (R.w - bw) / 2, y, bw, bh); y += bh + gap; }
            if (mt) mt.place(R.x, y, area);
        }
        // The badge at the left of a header band with the group name beside it.
        function markRow(R, area) {
            var bd = badgeDims();
            var bw = 0, bh = R.h;
            if (bd) {
                bw = bh * bd.ar;
                if (bw > R.w * 0.3) { bw = R.w * 0.3; bh = bw / bd.ar; }
                badgeItem(R.x, R.y + (R.h - bh) / 2, bw, bh);
            }
            var tx = R.x + (bd ? bw + gap : 0), tw = R.w - (bd ? bw + gap : 0);
            var mt = fitMarkText(tw, R.h, 'left');
            if (mt) mt.place(tx, R.y + (R.h - mt.h) / 2, area);
            else if (wordmark()) drop('wordmark');
        }

        // Claim chips: outlined pills that flow onto rows.
        function chipsBlock(area) {
            var labels = d.text.claims.map(function (k) { return CLAIMS[k]; }).filter(Boolean);
            if (!labels.length) return null;
            var start = Math.max(fl.bodyPx, sz.body);
            var stroke = mono ? INK : accentOn(area);
            return {
                roles: ['claim'], drop: 'claims',
                fit: function (k, W, maxH) {
                    var px = fl.bodyPx + (start - fl.bodyPx) * k;
                    var pX = Math.round(px * 0.6), pY = Math.round(px * 0.3), gc = Math.round(px * 0.4);
                    var ch = px * 1.2 + 2 * pY;
                    var rows = [], row = [], rw = 0, lost = false;
                    labels.forEach(function (lab) {
                        var lw = mBody(lab, px), cw = lw + 2 * pX;
                        if (cw > W + EPS) { lost = true; return; }
                        if (row.length && rw + gc + cw > W + EPS) { rows.push(row); row = []; rw = 0; }
                        row.push({ lab: lab, lw: lw, cw: cw });
                        rw += (row.length > 1 ? gc : 0) + cw;
                    });
                    if (row.length) rows.push(row);
                    var lim = maxH === undefined ? 1e9 : maxH;
                    while (rows.length && rows.length * ch + (rows.length - 1) * gc > lim + EPS) { rows.pop(); lost = true; }
                    if (!rows.length) return { h: 0, cut: true, roles: ['claim'], place: function () {} };
                    var h = rows.length * ch + (rows.length - 1) * gc;
                    return {
                        h: h, cut: lost, roles: lost ? ['claim'] : [],
                        place: function (x, y) {
                            rows.forEach(function (r, ri) {
                                var cx = x, cy = y + ri * (ch + gc);
                                r.forEach(function (c) {
                                    push({ kind: 'chip', x: cx, y: cy, w: c.cw, h: ch, r: ch / 2, stroke: stroke });
                                    textItem('claim', { px: px, lines: [c.lab], cut: false }, 'body', rect(cx + pX, cy + pY, c.lw, px * 1.2), 'left', area.ink, area.on, 'text.claims', LK);
                                    cx += c.cw + gc;
                                });
                            });
                            if (lost) cutRole('claim');
                        }
                    };
                }
            };
        }

        // A rule in the fill colour (type_only, under the tagline).
        function ruleBlock() {
            var lw = pt(1.5);
            return {
                roles: [], drop: null,
                fit: function (k, W, maxH) {
                    if (maxH !== undefined && lw > maxH) return NONE;
                    return { h: lw, cut: false, roles: [], place: function (x, y) { push({ kind: 'rule', x1: x, y1: y + lw / 2, x2: x + Math.min(W, 30 * u), y2: y + lw / 2, w: lw, color: ruleColor }); } };
                }
            };
        }

        // event_card: a paper date tile with the title and place to its right.
        function headerBlock(area) {
            var tile = dateTile(d.when);
            var title = textBlock('title', d.text.title, 'title', sz.title, fl.titlePx, 3, { area: area, edit: 'text.title' });
            var pl = placeLines(d.place).join(', ');
            var place = textBlock('place', pl, 'body', sz.body * 1.1, fl.bodyPx, 2, { area: area, edit: 'place' });
            if (!tile.day) return [title, place];
            var tileInk = mono ? INK : onPaper;
            return [{
                roles: ['title', 'place', 'day', 'mon'], drop: null,
                fit: function (k, W, maxH) {
                    var ts = Math.min(22 * u, W * 0.4);
                    var lim = maxH === undefined ? 1e9 : maxH;
                    if (ts > lim + EPS) return { h: 0, cut: true, roles: ['title', 'place', 'day', 'mon'], place: function () {} };
                    var tw = W - ts - gap;
                    var tr = title ? title.fit(k, tw, maxH) : NONE;
                    var pr = place ? place.fit(k, tw, maxH === undefined ? undefined : Math.max(0, lim - tr.h - gap)) : NONE;
                    if (maxH !== undefined && tr.h + (pr.h ? gap + pr.h : 0) > lim + EPS) pr = { h: 0, cut: true, roles: ['place'], place: function () {} };
                    var dayF = ImpCore.fitBox(mTitle, tile.day, ts * 0.84, ts * 0.56, 1, Math.max(fl.bodyPx, ts * 0.5), fl.bodyPx, LK);
                    var monF = ImpCore.fitBox(mCaps, tile.mon, ts * 0.84, ts * 0.26, 1, Math.max(fl.capsPx, ts * 0.2), fl.capsPx, LK);
                    var h = Math.max(ts, tr.h + (pr.h ? gap + pr.h : 0));
                    var roles = [].concat(tr.roles, pr.roles);
                    return {
                        h: h, cut: tr.cut || pr.cut, roles: roles,
                        place: function (x, y) {
                            var t = fillItem(rect(x, y, ts, ts), 'tile', [PAPER]);
                            if (!mono && area === PAPER_AREA) t.stroke = ruleColor;
                            var dh = blockH(dayF.lines.length, dayF.px, LK), ty = y + (ts - dh - blockH(monF.lines.length, monF.px, LK)) / 2;
                            if (dayF.lines.length) textItem('day', dayF, 'title', rect(x + ts * 0.08, ty, ts * 0.84, blockH(1, dayF.px, LK)), 'center', tileInk, PAPER, 'when', LK);
                            if (monF.lines.length) textItem('mon', monF, 'caps', rect(x + ts * 0.08, ty + dh, ts * 0.84, blockH(1, monF.px, LK)), 'center', tileInk, PAPER, 'when', LK, 0.12);
                            tr.place(x + ts + gap, y);
                            if (pr.h) pr.place(x + ts + gap, y + tr.h + gap);
                            pr.roles.forEach(cutRole);
                        }
                    };
                }
            }];
        }

        function detailBlocks(area, withPlace, skip) {
            var out = [];
            skip = skip || {};
            function add(role, text, edit, k) {
                var b = textBlock(role, text, 'body', sz.body * (k || 1), fl.bodyPx, 2, { area: area, edit: edit });
                if (b) b.group = 'details';
                out.push(b);
            }
            if (!skip.date) add('date', withPlace ? dateText(d.when) : dateBesideTile(d.when), 'when', 1.15);
            add('time', timeText(d.when), 'when');
            if (withPlace && !skip.place) placeLines(d.place).forEach(function (l) { add('place', l, 'place'); });
            if (!skip.fee) add('fee', feeText(d.text.fee), 'fee');
            d.schedule.filter(function (s) { return s.on; }).slice(0, SCHEDULE_ON_MAX).forEach(function (s, i) { if (!(skip.schedule && i === 0)) add('schedule', scheduleLine(s, d.when.h24), 'schedule'); });
            return out;
        }

        // ---- stacking a column, with the drop order and the cut fallback ----

        // The space above a block: the details block's lines sit closer together.
        // Grown text (k over 1) takes more air with it.
        function gapAfter(prev, b, k) { return !prev ? 0 : Math.round((prev.group && prev.group === b.group ? 0.3 : 1) * gap * Math.min(Math.max(1, k || 1), 2.5)); }
        function measureStack(bl, W, k) {
            var res = bl.map(function (b) { return b.fit(k, W); });
            var tot = 0, prev = null;
            res.forEach(function (r, i) { if (r.h > 0) { tot += r.h + gapAfter(prev, bl[i], k); prev = bl[i]; } });
            return { res: res, total: tot, k: k };
        }
        // Room to spare: every size grows together, up to `grow`, until the column is nearly full.
        function growStack(bl, W, H, best, grow) {
            if (best.total > H * 0.9) return best;
            var lo = 1, hi = grow;
            for (var i = 0; i < 6; i++) {
                var mid = i ? (lo + hi) / 2 : hi, pm = measureStack(bl, W, mid);
                if (pm.total <= H * 0.94 && !pm.res.some(function (r) { return r.cut; })) { best = pm; lo = mid; if (!i) break; } else hi = mid;
            }
            return best;
        }
        function fitStack(bl, W, H, grow) {
            var p = measureStack(bl, W, 1);
            if (p.total <= H + EPS) return growStack(bl, W, H, p, grow || GROW);
            var best = measureStack(bl, W, 0);
            if (best.total > H + EPS) return null;
            var lo = 0, hi = 1;
            for (var i = 0; i < 7; i++) {
                var mid = (lo + hi) / 2, pm = measureStack(bl, W, mid);
                if (pm.total <= H + EPS) { best = pm; lo = mid; } else hi = mid;
            }
            return best;
        }
        function placeStack(R, bl, res, k) {
            var y = R.y, prev = null;
            res.forEach(function (r, i) {
                r.roles.forEach(cutRole);
                if (!(r.h > 0)) return;
                var g0 = gapAfter(prev, bl[i], k);
                var last = i === res.length - 1 && bl[i].roles[0] === 'footer';
                r.place(R.x, last ? R.y + R.h - r.h : y + g0);
                y += r.h + g0;
                prev = bl[i];
            });
        }
        // Lays blocks top-down in R. Overflow drops, in order, the group name,
        // the claim chips, the tagline and the host line (those present); what
        // still doesn't fit is cut at its floor, the later blocks first.
        // o: {grow (the most k may reach), centre (a short stack sits mid-height)}.
        function stack(R, blocks, o) {
            o = o || {};
            var bl = blocks.filter(Boolean);
            if (!bl.length || R.w <= 0) { bl.forEach(function (b) { b.roles.forEach(cutRole); }); return; }
            var drops = DROP_ORDER.filter(function (k) { return bl.some(function (b) { return b.drop === k; }); });
            var use = bl;
            for (var nd = 0; nd <= drops.length; nd++) {
                var set = drops.slice(0, nd);
                use = bl.map(function (b) { return b.drop && set.indexOf(b.drop) >= 0 ? (b.without || null) : b; }).filter(Boolean);
                var p = fitStack(use, R.w, R.h, o.grow);
                if (p) {
                    set.forEach(drop);
                    placeStack(o.centre ? rect(R.x, R.y + (R.h - p.total) / 2, R.w, p.total) : R, use, p.res, p.k);
                    return;
                }
            }
            drops.forEach(drop);
            var y = R.y, rem = R.h, prev = null, full = false;
            use.forEach(function (b) {
                var g0 = gapAfter(prev, b);
                if (full || rem - g0 <= EPS) { full = true; b.roles.forEach(cutRole); return; }
                var r = b.fit(0, R.w);
                if (r.h > 0 && r.h + g0 <= rem + EPS) {
                    r.roles.forEach(cutRole);
                    r.place(R.x, y + g0);
                } else {
                    r = b.fit(0, R.w, rem - g0);
                    b.roles.forEach(cutRole);
                    full = true;
                    if (!(r.h > 0) || r.h > rem - g0 + EPS) return;
                    r.place(R.x, y + g0);
                }
                y += r.h + g0;
                rem -= r.h + g0;
                prev = b;
            });
        }

        // ---- the QR block (§9.7) ----

        var QRR = d.qr.kind !== 'none' ? qrReply(ctx.qr) : null;
        function qrDark() {
            return !mono && ImpCore.contrastRatio(stop0, PAPER) >= 7 ? stop0 : INK;
        }
        function qrItem(x, y, size) {
            var pk = QRR ? qrPick(QRR.mats, size) : null;
            var it = {
                kind: 'qr', x: Math.floor(x), y: Math.floor(y), size: size,
                n: pk ? pk.n : 0, module: pk ? pk.module : 0, quiet: pk ? pk.quiet : 0, level: pk ? pk.level : '',
                dark: qrDark(), plate: PAPER, runs: pk ? qrRuns(pk.rows) : [], pending: !pk
            };
            L.qr = push(it);
            return it;
        }
        function qrSide(C, maxFracW) {
            var qs = qrBoxPx(d.product, d.job, d.qr.size);
            if (qs > C.h) qs = Math.floor(C.h);
            if (qs > C.w * maxFracW) qs = Math.floor(C.w * maxFracW);
            return Math.max(0, qs);
        }
        function urlText() { return QRR && QRR.url ? shortUrl(QRR.url) : ''; }
        function fitQrUrl(W, maxH) {
            var s = urlText();
            if (!s) return null;
            var f = maxH > 0 ? fitUrl(mBody, s, W, maxH, QR_URL_LINES, Math.max(fl.bodyPx, sz.body * 0.9), fl.bodyPx) : null;
            if (!f) drop('qrurl');
            return f;
        }
        // Column mode: the call to action above the plate, the address under
        // it, bottom-right of C; the text column is what's left of it.
        function qrColumn(C, area) { return qrColumnIn(C, area, 0.6); }
        function qrColumnIn(C, area, frac) {
            var qs = qrSide(C, frac);
            if (!(qs > 0)) return C;
            var avail = C.h - qs;
            var cta = str(d.text.cta).trim();
            var ctaMin = cta ? blockH(1, fl.bodyPx, LK) + gap : 0;
            var uf = fitQrUrl(qs, avail - ctaMin - gap);
            var uh = uf ? blockH(uf.lines.length, uf.px, LK) : 0;
            var plateY = C.y + C.h - qs - (uf ? uh + gap : 0);
            var qx = C.x + C.w - qs;
            var q = qrItem(qx, plateY, qs);
            if (uf) textItem('qrurl', uf, 'body', rect(qx, plateY + qs + gap, qs, uh), 'center', area.ink, area.on, 'qr', LK);
            if (cta) {
                var ch = q.y - gap - C.y;
                var cf = ch > 0 ? ImpCore.fitBox(mBody, cta, qs, ch, 2, sz.body * 1.2, fl.bodyPx, LK) : { lines: [], cut: true };
                if (cf.lines.length > 1 && !cf.cut) cf = evenLines(mBody, cta, cf, qs);
                if (cf.lines.length) {
                    var h = blockH(cf.lines.length, cf.px, LK);
                    textItem('cta', cf, 'body', rect(qx, q.y - gap - h, qs, h), 'center', accentOn(area), area.on, 'text.cta', LK);
                } else cutRole('cta');
            }
            return rect(C.x, C.y, C.w - qs - gap, C.h);
        }
        // A narrow panel (the wide poster): the code at the foot, its words above
        // it and the address under it; the text stack is above them.
        function qrBelow(C, area) {
            var foot = rect(C.x, C.y + C.h * 0.4, C.w, C.h * 0.6);
            qrColumnIn(foot, area, 1);
            var top = L.qr ? L.qr.y : C.y + C.h;
            L.items.forEach(function (i) { if (i.role === 'cta') top = Math.min(top, i.box.y); });
            return rect(C.x, C.y, C.w, top - gap - C.y);
        }
        // Row mode (table sign): the plate bottom-right with the address under
        // it and the call to action to its left; the text stack is above.
        function qrRow(C, area) {
            var qs = qrSide(C, 0.5);
            if (!(qs > 0)) return C;
            var uf = fitQrUrl(qs, C.h * 0.25);
            var uh = uf ? blockH(uf.lines.length, uf.px, LK) : 0;
            var top = C.y + C.h - qs - (uf ? uh + gap : 0);
            var qx = C.x + C.w - qs;
            var q = qrItem(qx, top, qs);
            if (uf) textItem('qrurl', uf, 'body', rect(qx, q.y + qs + gap, qs, uh), 'center', area.ink, area.on, 'qr', LK);
            var cta = str(d.text.cta).trim();
            var cw = qx - gap - C.x;
            if (cta) {
                var cf = cw > 0 ? ImpCore.fitBox(mBody, cta, cw, qs, 3, Math.max(fl.bodyPx, sz.body * 1.6), fl.bodyPx, LK) : { lines: [], cut: true };
                if (cf.lines.length) {
                    var h = blockH(cf.lines.length, cf.px, LK);
                    textItem('cta', cf, 'body', rect(C.x, q.y + (qs - h) / 2, cw, h), 'right', accentOn(area), area.on, 'text.cta', LK);
                } else cutRole('cta');
            }
            return rect(C.x, C.y, C.w, Math.min(top, q.y) - gap - C.y);
        }

        // ---- the credit slot, reserved first (§9.5) ----

        var multi = isMulti(d.layout);
        var placed = LAYOUTS[d.layout].photo ? d.photos.map(function (p) { return photoIn(ctx.photos, p.id); }) : [];
        var hasPhoto = multi || !!photoDims(placed[0]);   // several: the empty places show until they are filled
        var creditText = hasPhoto ? creditsFor(placed, d) : '';
        var mustCredit = hasPhoto ? creditsFor(placed, null) : '';   // the credits that can't be left out

        // Reserves the credit strip along the top or bottom of C; returns what's left.
        function creditSlot(C, at, align, area, titleMin) {
            if (!creditText) return C;
            var cf, ch;
            function fits(text) {
                cf = ImpCore.fitCredit(mCredit, text, C.w, sz.credit, fl.creditPx);
                var whole = cf.lines.length > 0 && fitsWhole(cf, text) && cf.px >= fl.creditPx - EPS;
                ch = whole ? blockH(cf.lines.length, cf.px, LK) : Infinity;
                return ch + titleMin <= C.h + EPS;
            }
            if (!fits(creditText)) {
                if (creditText !== mustCredit) drop('credit');
                if (!mustCredit) return C;
                if (creditText === mustCredit || !fits(mustCredit)) { L.creditBlocked = true; return C; }
            }
            var box = rect(C.x, at === 'top' ? C.y : C.y + C.h - ch, C.w, ch);
            var ink = area.ink, on = area.on;
            if (ImpCore.contrastRatio(ink, on) < 4.5) {
                var m = Math.round(cf.px * 0.25);
                fillItem(rect(box.x - m, box.y - m, box.w + 2 * m, box.h + 2 * m), 'plate', [PAPER]);
                ink = INK; on = PAPER;
            }
            L.credit = textItem('credit', cf, 'body', box, align, ink, on, 'credit', LK);
            return at === 'top' ? rect(C.x, C.y + ch + gap, C.w, C.h - ch - gap) : rect(C.x, C.y, C.w, C.h - ch - gap);
        }
        function titleMinH() { return str(d.text.title).trim() ? blockH(1, fl.titlePx, LK_TITLE) + gap : 0; }

        // The content of a band or panel: credit, QR block, then the stack.
        function content(C, o) {
            var area = o.area;
            if (o.credit) {
                // The credit must leave the QR block room at its floor too: beside the
                // text in a column (the taller of the two), above it in a row. A
                // required credit that can't is blocked rather than the code shrunk.
                var qrH = d.qr.kind !== 'none' ? Math.min(qrBoxPx(d.product, d.job, d.qr.size), qrBoxPx(d.product, d.job, 'M')) + gap : 0;
                var need = o.qr === 'row' ? titleMinH() + qrH : Math.max(titleMinH(), qrH);
                C = creditSlot(C, o.creditAt, o.creditAlign, area, need);
            }
            if (d.qr.kind !== 'none' && o.qr === 'column') { columnOrHead(C, area, o.blocks(area), o); return; }
            if (d.qr.kind !== 'none') C = o.qr === 'below' ? qrBelow(C, area) : qrRow(C, area);
            stack(C, o.blocks(area), o);
        }
        // The code only fills the foot of a column, so the heading may run the
        // full width above it. Both ways are laid out; the larger whole title wins.
        function columnOrHead(C, area, blocks, o) {
            var bl = blocks.filter(Boolean);
            var split = -1;
            bl.forEach(function (b, i) { if (b.group === 'title') split = i; });
            function trial(run) {
                var keep = { items: L.items, dropped: L.dropped, cut: L.cut, qr: L.qr, badge: L.badge };
                L.items = []; L.dropped = keep.dropped.slice(); L.cut = keep.cut.slice();
                run();
                var t = L.items.filter(function (i) { return i.role === 'title'; })[0];
                var out = { items: L.items, dropped: L.dropped, cut: L.cut, qr: L.qr, badge: L.badge,
                    score: (t ? t.px : 0) - 1e4 * L.cut.length - 1e3 * L.dropped.length };
                Object.keys(keep).forEach(function (k) { L[k] = keep[k]; });
                return out;
            }
            var a = trial(function () { stack(qrColumn(C, area), bl, o); });
            if (split >= 0) {
                var b = trial(function () {
                    var foot = qrColumn(C, area), top = L.qr ? L.qr.y : C.y;
                    L.items.forEach(function (i) { if (i.role === 'cta') top = Math.min(top, i.box.y); });
                    stack(rect(C.x, C.y, C.w, top - gap - C.y), bl.slice(0, split + 1));
                    stack(rect(C.x, top, foot.w, C.y + C.h - top), bl.slice(split + 1), { grow: 4 });
                });
                if (b.score > a.score) a = b;
            }
            L.items = L.items.concat(a.items);
            L.dropped = a.dropped; L.cut = a.cut; L.qr = a.qr; L.badge = a.badge;
        }
        // A pocket card has room for the title, the days and the code (which
        // carries the rest); without a code, the place too. The required
        // footer still prints.
        function cardBlocks(area) {
            return [textBlock('title', d.text.title, 'title', sz.title, fl.titlePx, 2, { area: area, edit: 'text.title' })]
                .concat(detailBlocks(area, true, { fee: true, place: d.qr.kind !== 'none' }))
                .concat([textBlock('footer', d.text.footer, 'body', sz.body * 0.9, fl.bodyPx, 2, { area: area, edit: 'text.footer' })]);
        }
        function flyerBlocks(o) {
            return function (area) {
                if (cls === 'card') return cardBlocks(area);
                var bl = [];
                if (o.badgeRow) bl.push(badgeRowBlock(area));
                else if (o.nameRow) bl.push(wordmarkBlock(area));
                var at = bl.length;
                if (o.header) bl = bl.concat(headerBlock(area));
                else bl.push(textBlock('title', d.text.title, 'title', sz.title, fl.titlePx, 3, { area: area, ink: o.titleInk, edit: 'text.title' }));
                if (bl[at]) bl[at].group = 'title';
                bl.push(textBlock('tagline', d.text.tagline, 'body', sz.body * 1.15, fl.bodyPx, o.taglineLines || 2, { area: area, edit: 'text.tagline', drop: 'tagline' }));
                if (o.rule) bl.push(ruleBlock());
                bl = bl.concat(detailBlocks(area, !o.header));
                bl.push(chipsBlock(area));
                bl.push(textBlock('host', d.text.host, 'body', sz.body, fl.bodyPx, 2, { area: area, edit: 'text.host', drop: 'host' }));
                bl.push(textBlock('extra', d.text.extra, 'body', sz.body, fl.bodyPx, 2, { area: area, edit: 'text.extra' }));
                bl.push(textBlock('footer', d.text.footer, 'body', sz.body * 0.9, fl.bodyPx, 2, { area: area, edit: 'text.footer' }));
                return bl;
            };
        }

        // ---- the layouts (§9.4) ----

        var portraitArr = T.h >= T.w;

        // The photo(s) over r: one, or `split` (a TILES way) when the layout holds several.
        function photoArea(r, split, from, n) {
            var pr = bg(r), over = multi ? bg : function (q) { return q; };
            L.photoRects.push(pr);
            if (multi) ground(pr, mono ? PAPER : BAND.on, 'gutter');
            (multi ? TILES[split](r, n, Math.max(pt(3), 0.8 * u)) : [pr]).forEach(function (q, i) {
                q = over(q);
                var it = { kind: 'photo', x: q.x, y: q.y, w: q.w, h: q.h, ref: (from || 0) + i };
                if (multi && !d.photos[it.ref]) it.empty = true;
                push(it);
            });
        }
        var tileN = Math.max(PHOTOS_MIN, d.photos.length);
        var art = artFor(d), PATTERN = null;
        // The ground behind the words, and the color that outlines artwork lying on it.
        var GROUND = art.ground && d.style.ground === 'paper' ? PAPER_AREA : BAND;
        function rimOn(area) { return mono ? INK : (area === PAPER_AREA ? ruleColor : brightOn(area.on, area.ink)); }
        // The group's accent where it shows on this color, else the house gold, else the ink.
        function brightOn(base, ink) {
            var a = d.style.accent && ImpCore.contrastRatio(d.style.accent, base) >= 1.8 ? d.style.accent : ACCENT;
            return ImpCore.contrastRatio(a, base) >= 1.8 ? a : ink;
        }
        // A shade off the color r is filled with. (x, y): where rings and rays start.
        // Light enough that words on it stay as easy to read; its specks keep clear of them.
        function pattern(r, x, y, cut) {
            if (!art.pattern || d.style.pattern === 'none') return;
            PATTERN = push({ kind: 'pattern', look: d.style.pattern, x: r.x, y: r.y, w: r.w, h: r.h, u: u, px: x - r.x, py: y - r.y,
                accent: brightOn(BAND.on, BAND.ink), light: mixHex(BAND.on, BAND.ink, 0.6), edge: cut || null, busy: [] });
        }
        function keepClear() {
            if (!PATTERN) return;
            L.items.forEach(function (i) {
                var b = i.kind === 'text' ? i.box : (i.kind === 'qr' ? rect(i.x, i.y, i.size, i.size) : (['badge', 'pill', 'plaque', 'shape'].indexOf(i.kind) >= 0 || i.mask ? i : null));
                if (b) PATTERN.busy.push(rect(b.x - PATTERN.x, b.y - PATTERN.y, b.w, b.h));
            });
        }
        // The colored side r of a cut edge, reaching over what is above it (or left of it).
        function cutEdge(r, side, stops, rimColor) {
            var amp = EDGE_AMP[art.edge] * u, rim = mono ? pt(2.5) : 0.8 * u, up = amp * 1.3 + rim, y = side === 'top';
            return push({
                kind: 'edge', look: art.edge, side: side, at: (y ? r.y : r.x) - (EDGE_DIP[art.edge] || 0) * amp, amp: amp, box: r,
                x: r.x - (y ? 0 : up), y: r.y - (y ? up : 0), w: r.w + (y ? 0 : up), h: r.h + (y ? up : 0),
                stops: mono ? [PAPER] : stops.slice(), angle: d.style.fill.angle, rim: rim, rimColor: rimColor, role: 'edge'
            });
        }
        function cutBand(r, role, area, side) {
            var it = fillItem(bg(r), role, area.stops);
            if (area === PAPER_AREA || art.edge !== 'straight') delete it.stroke;
            return art.edge && art.edge !== 'straight' ? cutEdge(bg(r), side, area.stops, rimOn(area)) : null;
        }
        var PINS = [d.style.accent || '#d62828', '#1f6fb2', '#f0b429', '#2f8f4e'];
        // The landscape photo share, narrowed only when the panel would be too
        // narrow for the QR block at its size (qrColumn keeps the plate to 60%
        // of the column): a pocket card keeps its 1 in code. Never under 30%.
        function landShare(share) {
            if (d.qr.kind === 'none') return share;
            var right = Math.min(frame.x + frame.w - pad, TS.x + TS.w);
            var need = qrBoxPx(d.product, d.job, d.qr.size) / 0.6 + 1;
            var most = (right - pad - need - frame.x) / frame.w;
            return Math.max(0.3, Math.min(share, most));
        }
        function hero(isEvent, split) {
            var top, rest;
            if (portraitArr) {
                var share = isEvent ? 0.45 : HERO_SHARE[d.style.hero];
                top = rect(frame.x, frame.y, frame.w, frame.h * share);
                rest = rect(frame.x, frame.y + top.h, frame.w, frame.h - top.h);
            } else {
                top = rect(frame.x, frame.y, frame.w * landShare(isEvent ? 0.4 : 0.45), frame.h);
                rest = rect(frame.x + top.w, frame.y, frame.w - top.w, frame.h);
            }
            var area;
            if (hasPhoto) {
                photoArea(top, split, 0, tileN);
                area = GROUND;
            } else {
                fillItem(bg(top), 'panel', BAND.stops);
                pattern(bg(top), top.x + top.w / 2, top.y + top.h / 2);
                area = PAPER_AREA;
            }
            var cut = cutBand(rest, 'band', area, portraitArr ? 'top' : 'left');
            if (hasPhoto) pattern(bg(rest), portraitArr ? rest.x + rest.w / 2 : rest.x, rest.y, cut);
            else markPanel(inner(top), BAND, 0.4);
            content(inner(rest), {
                area: area, credit: hasPhoto,
                creditAt: portraitArr ? 'top' : 'bottom', creditAlign: portraitArr ? 'right' : 'left',
                qr: 'column', blocks: flyerBlocks({ badgeRow: hasPhoto, header: isEvent, titleInk: area === PAPER_AREA && hasPhoto ? onPaper : undefined })
            });
        }
        // The words on a band across the middle, photos above and below (beside, when it's wide).
        function photoEnds() {
            var share = HERO_SHARE[d.style.hero] - 0.1, tall = portraitArr;
            var side = (tall ? frame.h : frame.w) * share / 2;
            var first = Math.floor(tileN / 2);
            var a = tall ? rect(frame.x, frame.y, frame.w, side) : rect(frame.x, frame.y, side, frame.h);
            var b = tall ? rect(frame.x, frame.y + frame.h - side, frame.w, side) : rect(frame.x + frame.w - side, frame.y, side, frame.h);
            var mid = tall ? rect(frame.x, frame.y + side, frame.w, frame.h - 2 * side) : rect(frame.x + side, frame.y, frame.w - 2 * side, frame.h);
            photoArea(a, 'even', 0, first);
            photoArea(b, 'even', first, tileN - first);
            var it = fillItem(bg(mid), 'band', GROUND.stops);
            if (GROUND === PAPER_AREA) delete it.stroke;
            pattern(bg(mid), mid.x + mid.w / 2, mid.y + mid.h / 2);
            content(inner(mid), {
                area: GROUND, credit: true, creditAt: 'bottom', creditAlign: 'left',
                qr: 'column', blocks: flyerBlocks({ badgeRow: true })
            });
        }
        // The page is one color; the artwork takes the top of it (the left, when it's wide). -> the two parts.
        function artPage(share, across) {
            fillItem(bg(frame), GROUND === PAPER_AREA || mono ? 'paper' : 'band', mono ? [PAPER] : GROUND.stops);
            var a = portraitArr ? frame.h * share : frame.w * landShare(across || 0.46);
            return portraitArr ? { art: rect(frame.x, frame.y, frame.w, a), words: rect(frame.x, frame.y + a, frame.w, frame.h - a) }
                : { art: rect(frame.x, frame.y, a, frame.h), words: rect(frame.x + a, frame.y, frame.w - a, frame.h) };
        }
        // One photo cut to a shape. Without a photo the shape carries the group's mark.
        function photoShape() {
            var parts = artPage(HERO_SHARE[d.style.hero] - 0.07), Z = interR(insetR(parts.art, 1.5 * u), TS), S = shapeOf(d.style.shape);
            var k = Math.min(Z.w / S.w, Z.h / S.h), w = S.w * k, h = S.h * k, rim = (S.key === 'phoenix' ? 0.5 : 1.1) * u;   // its feathers are finer than a full outline
            var x = Z.x + (Z.w - w) / 2, y = Z.y + (Z.h - h) / 2, color = rimOn(GROUND);
            pattern(bg(frame), x + w * S.fx, y + h * S.fy);
            var o = { ref: 0, x: x, y: y, w: w, h: h, mask: S.key, rim: rim, rimColor: color };
            if (hasPhoto) {
                L.photoRects.push(insetR(o, -rim));
                o.kind = 'photo'; o.ax = S.fx; o.ay = S.fy;
                push(o);
            } else {
                var on = mono ? PAPER : (GROUND === PAPER_AREA ? BAND.on : color), bd = badgeDims(), side = Math.min(w, h) * 0.46;
                o.kind = 'shape'; o.color = on; o.rim = mono ? rim : 0;
                push(o);
                if (bd && S.key !== 'phoenix') {
                    var bw = Math.min(side, side * bd.ar), bh = bw / bd.ar;
                    badgeItem(x + w * S.fx - bw / 2, y + h * S.fy - bh / 2, bw, bh);
                }
            }
            content(inner(parts.words), {
                area: GROUND, credit: hasPhoto, creditAt: 'bottom', creditAlign: 'left', qr: 'column',
                blocks: flyerBlocks({ badgeRow: !L.badge, nameRow: !!L.badge, titleInk: GROUND === PAPER_AREA ? onPaper : undefined })
            });
        }
        // Two or three photos as banners hung from the top edge, the first of three in the middle.
        function photoBanners() {
            var parts = artPage(HERO_SHARE[d.style.hero] - 0.08, 0.5), Z = interR(insetR(parts.art, pad), TS), rim = 0.9 * u, g0 = 3.5 * u;
            var top = bg(frame).y, w = (Z.w - g0 * (tileN - 1)) / tileN, long = Z.y + Z.h * (portraitArr ? 1 : 0.94) - top;
            pattern(bg(frame), parts.art.x + parts.art.w / 2, frame.y);
            (tileN === 3 ? [1, 0, 2] : [0, 1]).forEach(function (ref, i) {
                var it = { kind: 'photo', x: Z.x + i * (w + g0), y: top, w: w, h: ref ? long * 0.88 : long, ref: ref, mask: 'banner', tail: 0.16 * w, rim: rim, rimColor: rimOn(GROUND) };
                L.photoRects.push(insetR(it, -rim));
                if (!d.photos[ref]) it.empty = true;
                push(it);
            });
            content(inner(parts.words), {
                area: GROUND, credit: true, creditAt: 'bottom', creditAlign: 'left', qr: 'column',
                blocks: flyerBlocks({ badgeRow: true, titleInk: GROUND === PAPER_AREA ? onPaper : undefined })
            });
        }
        // The words on a white plaque over the photo's edge and the color; without a photo it fills the page.
        function photoPlaque() {
            var m = Math.max(SF.x, 3 * u), tall = portraitArr, lap = 7 * u, F = frame, P = null, full = bg(F);
            var note = insetR(F, isMat ? 2 * u : m);
            var it = fillItem(full, 'band', BAND.stops);
            if (mono) delete it.stroke;
            if (hasPhoto) {
                var share = tall ? HERO_SHARE[d.style.hero] - 0.04 : landShare(0.5);
                P = bg(tall ? rect(F.x, F.y, F.w, F.h * share) : rect(F.x, F.y, F.w * share, F.h));
                var cut = (tall ? P.y + P.h : P.x + P.w) - lap;
                note = tall ? rect(note.x, cut, note.w, note.y + note.h - cut) : rect(cut, note.y, note.x + note.w - cut, note.h);
                // The PDF keeps the plaque and its words sharp; the photo round it is a photo.
                if (tall) L.photoRects.push(rect(P.x, P.y, P.w, note.y - P.y), rect(P.x, note.y, note.x - P.x, lap), rect(note.x + note.w, note.y, P.x + P.w - note.x - note.w, lap));
                else L.photoRects.push(rect(P.x, P.y, note.x - P.x, P.h), rect(note.x, P.y, lap, note.y - P.y), rect(note.x, note.y + note.h, lap, P.y + P.h - note.y - note.h));
            }
            pattern(full, F.x + F.w / 2, tall && P ? P.y + P.h : F.y + F.h / 2);
            if (P) push({ kind: 'photo', x: P.x, y: P.y, w: P.w, h: P.h, ref: 0, ax: tall ? 0.5 : 0.5 - lap / P.w / 2, ay: tall ? 0.5 - lap / P.h / 2 : 0.5 });   // the subject in the part that shows
            push({ kind: 'plaque', x: note.x, y: note.y, w: note.w, h: note.h, r: 4.5 * u, u: u, color: PAPER, line: mono ? INK : ruleColor, flat: mono });
            content(interR(insetR(note, pad + 2 * u), TS), {
                area: PAPER_AREA, credit: hasPhoto, creditAt: 'bottom', creditAlign: 'left', qr: 'column', centre: !hasPhoto,
                blocks: flyerBlocks({ badgeRow: true, titleInk: onPaper, taglineLines: 3 })
            });
        }
        // Loose prints on a board, wall or table, with the words on a sheet of paper over them.
        function photoScatter(kind) {
            var K = SCATTER[kind], tall = portraitArr, m = isMat ? 1.5 * u : SF.x + u;
            var share = HERO_SHARE[d.style.hero] - (tall ? 0.03 : 0.08);
            var least = d.qr.kind === 'none' ? 0 : qrBoxPx(d.product, d.job, d.qr.size) / 0.6 + 2 * pad + 2;
            var note, zone;
            if (tall) {
                var nh = frame.h * (1 - share) - m;
                note = rect(frame.x + m, frame.y + frame.h - m - nh, frame.w - 2 * m, nh);
                zone = rect(frame.x, frame.y, frame.w, note.y - frame.y + 3 * u);
            } else {
                var nw = Math.max(frame.w * (1 - share) - m, least);
                note = rect(frame.x + frame.w - m - nw, frame.y + m, nw, frame.h - 2 * m);
                zone = rect(frame.x, frame.y, note.x - frame.x + 3 * u, frame.h);
            }
            var full = bg(frame), x2 = note.x + note.w, y2 = note.y + note.h;
            // The PDF keeps the sheet and its words sharp; the rest is a photo to it.
            L.photoRects.push(rect(full.x, full.y, full.w, note.y - full.y), rect(full.x, note.y, note.x - full.x, note.h),
                rect(x2, note.y, full.x + full.w - x2, note.h), rect(full.x, y2, full.w, full.y + full.h - y2));
            if (mono) ground(full, PAPER, 'surface');
            else push({ kind: 'surface', x: full.x, y: full.y, w: full.w, h: full.h, u: u, look: kind });

            var way = SCATTER_AT[tileN], mix = d.style.mix, area = zone.w * zone.h * way.size * K.size;
            var wide = zone.w >= zone.h, room = insetR(zone, 1.5 * u), prints = [], most = 1.16 * K.size;
            way.at.forEach(function (a, i) {
                var at = [a[0], a[1]], tilt = a[2] * K.tilt * (mix & 4 ? -1 : 1);
                if (mix & 1) at[0] = 1 - at[0];
                if (mix & 2) at[1] = 1 - at[1];
                if (!wide) at.reverse();
                var dim = photoDims(placed[i]);
                var ar = dim ? Math.max(0.75, Math.min(4 / 3, dim.w / dim.h)) : 4 / 3;
                var w = Math.sqrt(area * ar), h = w / ar, edge = Math.min(w, h) * K.edge, foot = Math.min(w, h) * K.foot;
                // The whole tilted print, edges and all, stays on the page.
                var r = Math.abs(tilt) * Math.PI / 180, c = Math.cos(r), s = Math.sin(r), dy = (foot - edge) / 2;
                var bw = w * c + h * s, bh = w * s + h * c;
                var k = Math.min(1, zone.w * most / (wide ? way.cols : way.rows) / w, zone.h * most / (wide ? way.rows : way.cols) / h, room.w / bw, room.h / bh);
                w *= k; h *= k; bw *= k; bh *= k; edge *= k; foot *= k; dy *= k;
                var cx = Math.max(room.x + bw / 2, Math.min(room.x + room.w - bw / 2, zone.x + zone.w * at[0]));
                var cy = Math.max(room.y + bh / 2, Math.min(room.y + room.h - bh / 2, zone.y + zone.h * at[1]));
                var it = {
                    kind: 'photo', x: cx - w / 2 + edge, y: cy - h / 2 + edge, w: w - 2 * edge, h: h - edge - foot, ref: i,
                    print: { angle: tilt, cx: cx, cy: cy, w: w, h: h, hold: K.hold, u: u, line: mono ? INK : '', pin: mono ? INK : PINS[i % PINS.length] }
                };
                if (!d.photos[i]) it.empty = true;
                prints.push(it);
            });
            // From the top down, so a print covers the feet of those above it and not
            // the faces of those below; of five, the one in the middle lies on top.
            var lead = tileN === 5 ? prints.shift() : null;
            prints.sort(function (a, b) { return a.print.cy - b.print.cy; });
            prints.concat(lead || []).forEach(push);
            if (!mono) sheet(note, BAND.on, -1.3, '');
            sheet(note, PAPER, 0, K.hold);
            content(interR(insetR(note, pad), TS), {
                area: PAPER_AREA, credit: true, creditAt: 'bottom', creditAlign: 'left',
                qr: 'column', blocks: flyerBlocks({ badgeRow: true, titleInk: onPaper, taglineLines: 3 })
            });
        }
        function sheet(r, color, angle, hold) {
            push({ kind: 'sheet', x: r.x, y: r.y, w: r.w, h: r.h, color: color, angle: angle, hold: hold, u: u, line: mono ? INK : '', pin: mono ? INK : PINS[0] });
        }
        // The largest size a title can take in W x H, in the fewest lines that
        // cost it nothing; words are never broken. null when it won't fit whole.
        function bigTitle(text, W, H, maxLines, cap, lk) {
            var ws = str(text).trim().split(/\s+/).filter(Boolean);
            if (!ws.length || W <= 0 || H <= 0) return null;
            function wrap(px, w) {
                var lines = [], line = '';
                for (var i = 0; i < ws.length; i++) {
                    if (mTitle(ws[i], px) > w) return null;
                    var c = line ? line + ' ' + ws[i] : ws[i];
                    if (line && mTitle(c, px) > w) { lines.push(line); line = ws[i]; } else line = c;
                }
                lines.push(line);
                return lines;
            }
            var best = null;
            for (var n = 1; n <= Math.min(maxLines, ws.length); n++) {
                var top = Math.min(cap, (H - 0) / ((n - 1) * lk + 1.2)), lo = fl.titlePx, hi = top;
                if (hi < lo) break;
                var ok = function (px) { var l = wrap(px, W); return l && l.length <= n ? l : null; };
                if (!ok(lo)) continue;
                if (ok(hi)) lo = hi;
                else for (var i = 0; i < 14; i++) { var mid = (lo + hi) / 2; if (ok(mid)) lo = mid; else hi = mid; }
                if (!best || lo > best.px * 1.1) best = { px: Math.floor(lo), n: n };
            }
            if (!best) return null;
            // Even lines: the narrowest measure that keeps the line count.
            var a = 0, b = W, lines = wrap(best.px, W);
            for (var j = 0; j < 10; j++) { var m = (a + b) / 2, l = wrap(best.px, m); if (l && l.length <= lines.length) { b = m; lines = l; } else a = m; }
            return { px: best.px, lines: lines, cut: false };
        }
        // What the date pill says, and which detail line it stands in for.
        function pillText() {
            var date = dateText(d.when);
            if (date) return { text: date, edit: 'when', skip: { date: true } };
            var s = d.schedule.filter(function (x) { return x.on; })[0];
            var line = s ? scheduleLine(s, d.when.h24) : '';
            return line ? { text: line, edit: 'schedule', skip: { schedule: true } } : { text: '', edit: '', skip: {} };
        }
        // Two crossed swords behind the title, a shade off the ground they lie on.
        function swords(R, color) {
            var S = Math.min(R.w, R.h) * 1.12, cx = R.x + R.w * 0.6, cy = R.y + R.h * 0.42;
            var shape = [[-0.028, -0.32], [-0.028, 0.44], [0, 0.5], [0.028, 0.44], [0.028, -0.32], [0.13, -0.32], [0.13, -0.365],
                [0.02, -0.365], [0.02, -0.46], [0.045, -0.48], [0.045, -0.515], [0.02, -0.535], [-0.02, -0.535], [-0.045, -0.515],
                [-0.045, -0.48], [-0.02, -0.46], [-0.02, -0.365], [-0.13, -0.365], [-0.13, -0.32]];
            [135, 225].forEach(function (deg) {
                var a = deg * Math.PI / 180, c = Math.cos(a), s = Math.sin(a);
                poly(shape.map(function (q) { return [cx + S * (q[0] * c - q[1] * s), cy + S * (q[0] * s + q[1] * c)]; }), color, 'art');
            });
        }
        function poly(points, color, role) {
            var xs = points.map(function (q) { return q[0]; }), ys = points.map(function (q) { return q[1]; });
            var x = Math.min.apply(null, xs), y = Math.min.apply(null, ys);
            push({ kind: 'poly', points: points, color: color, role: role, x: x, y: y, w: Math.max.apply(null, xs) - x, h: Math.max.apply(null, ys) - y });
        }
        // The poster: a big title over the photo's faded foot (or over crossed
        // swords), the date in a pill, and the facts and the code on paper
        // behind a battlement edge.
        function poster() {
            var tall = portraitArr;
            var base = mono ? PAPER : BAND.on, ink = mono ? INK : BAND.ink;
            var G = { stops: [base], ink: ink, on: base };
            var acc = mono ? INK : brightOn(base, ink);
            var qs = d.qr.kind === 'none' ? 0 : qrBoxPx(d.product, d.job, d.qr.size);
            var info, up, i;
            var tooth = art.edge === 'straight' ? 0 : (art.edge === 'battlements' ? 3 * u : EDGE_AMP[art.edge] * u);
            if (tall) {
                var need = qs ? qs + 5 * blockH(1, sz.body, LK) + 2 * gap + 2 * pad : 6 * blockH(1, sz.body * 1.3, LK) + 2 * pad;
                if (creditText) need += blockH(1, fl.creditPx, LK) + gap;
                var ih = Math.max(frame.h * 0.24, Math.min(frame.h * 0.42, need));
                info = rect(frame.x, frame.y + frame.h - ih, frame.w, ih);
                up = rect(frame.x, frame.y, frame.w, frame.h - ih);
            } else {
                var iw = Math.max(frame.w * 0.32, Math.min(frame.w * 0.42, qs * 1.5 + 2 * pad));
                info = rect(frame.x + frame.w - iw, frame.y, iw, frame.h);
                up = rect(frame.x, frame.y, frame.w - iw, frame.h);
            }
            ground(bg(up), base, 'band');
            var U = inner(tall ? rect(up.x, up.y, up.w, up.h - tooth) : rect(up.x, up.y, up.w - tooth, up.h));

            // the group's mark and name, small, at the top
            var bd = badgeDims(), wm = wordmark(), mh = 0, right = d.style.badge.side === 'right';
            if (bd || wm) {
                mh = Math.max(BADGE_U[d.style.badge.size] * 0.85 * u, blockH(1, fl.capsPx, LK) + blockH(1, fl.bodyPx, LK_TITLE) + gap / 3);
                mh = Math.min(mh, U.h * 0.25);
            }
            var bw = bd ? Math.min(mh * bd.ar, U.w * 0.3) : 0, bh = bd ? bw / bd.ar : 0;
            var mt = wm && mh ? fitMarkText(U.w - (bd ? bw + gap : 0), mh, right ? 'right' : 'left') : null;
            if (wm && !mt) drop('wordmark');

            // the title block, sized before it is placed: it sits on the panel's edge
            var pill = pillText(), px0 = Math.max(fl.bodyPx, sz.body * 1.35);
            var pf = pill.text ? ImpCore.fitBox(mBody, pill.text, U.w - px0 * 1.4, 1e9, 1, px0, fl.bodyPx, LK) : null;
            if (pf && pf.cut) { pf = null; pill.skip = {}; }
            var pH = pf ? pf.px * 1.9 : 0, pG = pf ? gap * 1.1 : 0;
            var tag = str(d.text.tagline).trim();
            var room = U.h - (mh ? mh + 2 * gap : 0) - pH - pG;
            var gf = tag ? ImpCore.fitBox(mBody, tag, U.w, room * 0.3, 2, sz.body * 1.35, fl.bodyPx, LK) : null;
            if (gf && (gf.cut || !gf.lines.length)) { gf = null; drop('tagline'); }
            if (gf && gf.lines.length > 1) {   // no last word on a line of its own when a little smaller fits
                var g1 = ImpCore.fitBox(mBody, tag, U.w, room * 0.3, 1, gf.px, Math.max(fl.bodyPx, gf.px * 0.78), LK);
                if (!g1.cut) gf = g1;
            }
            var gH = gf ? blockH(gf.lines.length, gf.px, LK) + gap : 0;
            var lk = 1.0, tH = room - gH - gap;
            var most = (hasPhoto ? U.h * (tall ? 0.36 : 0.45) : tH) * Math.min(1, d.style.titleScale);
            var tf0 = bigTitle(d.text.title, U.w, Math.min(tH, most), hasPhoto ? 3 : 4, Math.min(T.w, T.h) * 0.24 * d.style.titleScale * tf.scale, lk);
            if (!tf0 && str(d.text.title).trim()) tf0 = ImpCore.fitBox(mTitle, d.text.title, U.w, tH, 5, sz.title, fl.titlePx, lk);
            var th = tf0 && tf0.lines.length ? blockH(tf0.lines.length, tf0.px, lk) : 0;
            var block = pH + pG + th + gH, y = U.y + U.h - block;
            if (!hasPhoto && !tall) y = Math.max(U.y + (mh ? mh + 2 * gap : 0), y - (y - U.y - mh) * 0.4);

            if (hasPhoto) {
                var full = bg(up);
                var solidAt = Math.min(full.y + full.h, y + block * 0.45);
                var pr = rect(full.x, full.y, full.w, solidAt - full.y);
                photoArea(multi ? rect(up.x, up.y, up.w, solidAt - up.y) : pr, 'row', 0, tileN);
                // Text never sits on bare photo: by the block's top the ground is 88% there.
                var run = Math.min(pr.h * 0.8, (solidAt - y) / 0.4), at = Math.max(0.4, 1 - (solidAt - y) / run);
                // (2 px past the photo's foot, so no seam shows at any scale)
                fade(rect(pr.x, solidAt - run, pr.w, run + 2), base, [[0, 0], [at * 0.6, 0.4], [at, 0.86], [0.96, 1], [1, 1]]);
                if (mh) fade(rect(pr.x, pr.y, pr.w, Math.min(pr.h, (U.y + mh - pr.y) * 1.6)), base, [[0, 0.74], [0.6, 0.62], [1, 0]]);
            } else if (!mono) {
                if (d.style.pattern === 'none') swords(rect(up.x, up.y, up.w, up.h), mixHex(base, ink, 0.09));
                else pattern(bg(up), up.x + up.w * 0.5, up.y + up.h * 0.45);
            }
            if (bd) badgeItem(right ? U.x + U.w - bw : U.x, U.y + (mh - bh) / 2, bw, bh);
            if (mt) mt.place(right || !bd ? U.x : U.x + bw + gap, U.y + (mh - mt.h) / 2, G);
            if (pf) {
                var pw = widest(mBody, pf.lines, pf.px) + pf.px * 1.4, pInk = mono ? PAPER : ImpCore.readableText([acc]).color;
                push({ kind: 'pill', x: U.x, y: y, w: pw, h: pH, r: pf.px * 0.28, color: acc });
                textItem('pill', pf, 'body', rect(U.x + pf.px * 0.7, y + (pH - pf.px * 1.2) / 2, pw - pf.px * 1.4, pf.px * 1.2), 'left', pInk, acc, pill.edit, LK);
                y += pH + pG;
            }
            if (th) { textItem('title', tf0, 'title', rect(U.x, y, U.w, th), 'left', ink, base, 'text.title', lk); y += th; }
            if (gf) textItem('tagline', gf, 'body', rect(U.x, y + gap, U.w, gH - gap), 'left', ink, base, 'text.tagline', LK);

            // the paper panel and its edge
            ground(bg(info), PAPER, 'sheet');
            if (tooth && art.edge !== 'battlements') cutEdge(bg(info), tall ? 'top' : 'left', [PAPER], acc);
            var len = tall ? frame.w : frame.h, cnt = Math.max(5, Math.round(len / (4.2 * u))), step;
            if (cnt % 2 === 0) cnt++;
            step = len / cnt;
            for (i = 0; art.edge === 'battlements' && i < cnt; i += 2) {
                var e = (i === 0 || i === cnt - 1) && !isMat ? B : 0;   // the end merlons reach the bleed
                var o0 = i * step - (i === 0 ? e : 0), o1 = (i + 1) * step + (i === cnt - 1 ? e : 0);
                var q = tall ? rect(info.x + o0, info.y - tooth, o1 - o0, tooth + 1) : rect(info.x - tooth, info.y + o0, tooth + 1, o1 - o0);
                ground(q, mono ? INK : PAPER, 'merlon');
            }
            if (mono && (!tooth || art.edge === 'battlements')) ground(tall ? rect(bg(info).x, info.y - 1, bg(info).w, pt(3)) : rect(info.x - 1, bg(info).y, pt(3), bg(info).h), INK, 'edge');
            var A = inner(info);
            function facts(area) {
                var bl = detailBlocks(area, true, pill.skip);
                bl.push(chipsBlock(area));
                bl.push(textBlock('host', d.text.host, 'body', sz.body, fl.bodyPx, 2, { area: area, edit: 'text.host', drop: 'host' }));
                bl.push(textBlock('extra', d.text.extra, 'body', sz.body, fl.bodyPx, 2, { area: area, edit: 'text.extra' }));
                bl.push(textBlock('footer', d.text.footer, 'body', sz.body * 0.9, fl.bodyPx, 2, { area: area, edit: 'text.footer' }));
                return bl;
            }
            content(A, { area: PAPER_AREA, credit: hasPhoto, creditAt: 'bottom', creditAlign: 'left', qr: tall ? 'column' : 'below', blocks: facts, grow: 7, centre: true });
        }
        function ground(r, color, role) { push({ kind: 'fill', x: r.x, y: r.y, w: r.w, h: r.h, stops: [color], angle: 0, role: role }); }
        function fade(r, color, stops) { push({ kind: 'fade', x: r.x, y: r.y, w: r.w, h: r.h, color: color, stops: stops, role: 'fade' }); }
        function typeOnly() {
            var head, rest;
            if (portraitArr) {
                head = rect(frame.x, frame.y, frame.w, frame.h * 0.18);
                rest = rect(frame.x, frame.y + head.h, frame.w, frame.h - head.h);
                fillItem(bg(head), 'band', BAND.stops);
                pattern(bg(head), head.x + head.w / 2, head.y + head.h);
                markRow(inner(head), BAND);
            } else {
                head = rect(frame.x, frame.y, frame.w * 0.28, frame.h);
                rest = rect(frame.x + head.w, frame.y, frame.w - head.w, frame.h);
                fillItem(bg(head), 'panel', BAND.stops);
                pattern(bg(head), head.x + head.w / 2, head.y + head.h / 2);
                markPanel(inner(head), BAND, 0.6);
            }
            content(inner(rest), { area: PAPER_AREA, credit: false, qr: 'column', blocks: flyerBlocks({ rule: true }) });
        }
        function tableSign() {
            var left = rect(frame.x, frame.y, frame.w * 0.38, frame.h);
            var right = rect(frame.x + left.w, frame.y, frame.w - left.w, frame.h);
            fillItem(bg(left), 'panel', BAND.stops);
            markPanel(inner(left), BAND, 0.6);
            content(inner(right), {
                area: PAPER_AREA, credit: false, qr: 'row',
                blocks: function (area) {
                    return [
                        textBlock('title', d.text.title, 'title', sz.title, fl.titlePx, 3, { area: area, edit: 'text.title' }),
                        textBlock('tagline', d.text.tagline, 'body', sz.body * 1.3, fl.bodyPx, 2, { area: area, edit: 'text.tagline', drop: 'tagline' }),
                        textBlock('footer', d.text.footer, 'body', sz.body * 0.9, fl.bodyPx, 2, { area: area, edit: 'text.footer' })
                    ];
                }
            });
        }
        function siteSign() {
            var head = rect(frame.x, frame.y, frame.w, frame.h * 0.16);
            fillItem(bg(head), 'band', BAND.stops);
            markRow(inner(head), BAND);
            var A = inner(rect(frame.x, frame.y + head.h, frame.w, frame.h - head.h));
            if (d.qr.kind !== 'none') A = qrRow(A, PAPER_AREA);
            var ft = str(d.text.footer).trim();
            if (ft && A.h > 0) {
                var ff = ImpCore.fitBox(mBody, ft, A.w, A.h * 0.2, 2, Math.max(fl.bodyPx, sz.body * 0.9), fl.bodyPx, LK);
                if (ff.lines.length) {
                    var fh = blockH(ff.lines.length, ff.px, LK);
                    textItem('footer', ff, 'body', rect(A.x, A.y + A.h - fh, A.w, fh), 'left', INK, PAPER, 'text.footer', LK);
                    A = rect(A.x, A.y, A.w, A.h - fh - gap);
                } else cutRole('footer');
            }
            var word = str(d.text.sign.word).trim();
            var dir = d.text.sign.arrow;
            var horiz = dir === 'left' || dir === 'up_left' || dir === 'right' || dir === 'up_right';
            var vert = dir === 'up' || dir === 'down';
            var aS = dir ? Math.min(0.22 * T.h, A.h * 0.4, A.w * 0.3) : 0;
            var color = mono ? INK : onPaper;
            if (!word) {
                if (dir && aS > 0) push({ kind: 'arrow', x: A.x + (A.w - aS) / 2, y: A.y + (A.h - aS) / 2, w: aS, h: aS, dir: dir, color: color });
                return;
            }
            var Wd = Math.min(0.86 * SF.w, A.w - (horiz ? aS + gap : 0));
            var Hb = A.h - (vert ? aS + gap : 0);
            if (!(Wd > 0) || !(Hb > 0)) { cutRole('sign'); return; }
            // The largest size that sets the word on one line within the width.
            var maxPx = Math.max(fl.titlePx, Math.min(Hb / 1.2, T.h * 0.3));
            var lo = fl.titlePx, hi = maxPx;
            if (mTitle(word, lo) <= Wd) {
                if (mTitle(word, hi) <= Wd) lo = hi;
                else for (var i = 0; i < 24; i++) { var mid = (lo + hi) / 2; if (mTitle(word, mid) <= Wd) lo = mid; else hi = mid; }
            }
            var wf = ImpCore.fitBox(mTitle, word, Wd, Hb, 2, lo, fl.titlePx, LK_TITLE);
            if (!wf.lines.length) { cutRole('sign'); return; }
            var wW = Math.min(Wd, widest(mTitle, wf.lines, wf.px)), wH = blockH(wf.lines.length, wf.px, LK_TITLE);
            var gw = horiz ? aS + gap + wW : wW;
            var gh = vert ? aS + gap + wH : Math.max(wH, horiz ? aS : 0);
            var want = dir === 'up' ? 0.45 * T.h - aS - gap : 0.45 * T.h;
            var gy = Math.max(A.y, Math.min(want, A.y + A.h - gh));
            var gx = A.x + (A.w - gw) / 2;
            var wx = gx, wy = gy, ax = gx, ay = gy;
            if (horiz) {
                var left = dir === 'left' || dir === 'up_left';
                wx = left ? gx + aS + gap : gx;
                ax = left ? gx : gx + wW + gap;
                wy = gy + (gh - wH) / 2;
                ay = gy + (gh - aS) / 2;
            } else if (dir === 'up') {
                ax = gx + (wW - aS) / 2; ay = gy; wy = gy + aS + gap;
            } else if (dir === 'down') {
                ax = gx + (wW - aS) / 2; ay = gy + wH + gap;
            }
            textItem('sign', wf, 'title', rect(wx, wy, wW, wH), 'center', color, PAPER, 'text.sign.word', LK_TITLE);
            if (dir && aS > 0) push({ kind: 'arrow', x: ax, y: ay, w: aS, h: aS, dir: dir, color: color });
        }

        // The page: paper under everything, then the layout, then the border.
        fillItem(rect(-B, -B, T.w + 2 * B, T.h + 2 * B), 'paper', [PAPER]);
        if (d.layout === 'poster' || d.layout === 'poster_row') poster();
        else if (d.layout === 'photo_hero') hero(false);
        else if (d.layout === 'event_card') hero(true);
        else if (d.layout === 'photo_grid') hero(false, 'grid');
        else if (d.layout === 'photo_strip') hero(false, 'strip');
        else if (d.layout === 'photo_ends') photoEnds();
        else if (d.layout === 'photo_shape') photoShape();
        else if (d.layout === 'photo_plaque') photoPlaque();
        else if (d.layout === 'photo_banners') photoBanners();
        else if (LAYOUTS[d.layout].scatter) photoScatter(LAYOUTS[d.layout].scatter);
        else if (d.layout === 'type_only') typeOnly();
        else if (d.layout === 'table_sign') tableSign();
        else siteSign();
        keepClear();
        if (d.style.border === 'keyline') push({ kind: 'border', style: 'keyline', inset: SF.x, lw: pt(1), color: mono ? INK : ruleColor });
        else if (isMat) push({ kind: 'border', style: 'mat', inset: SF.x, lw: 0, color: PAPER });
        return L;
    }

    // ---- Surprise me ----

    /**
     * Another look for the same flyer: layout, shape, edge, pattern, title font and
     * how the photos and the logo sit. The words, colors, photos, code, paper and
     * printer choices (white edge, white paper, photocopy-friendly) stay. o: {rand,
     * fonts: [keys], avoid: [layout keys seen lately]}.
     */
    function shuffleLook(doc, o) {
        o = isObj(o) ? o : {};
        var d = normalizeDoc(doc), s = d.style, n = d.photos.length, rand = o.rand || Math.random;
        function pick(a) { return a[Math.min(a.length - 1, Math.floor(rand() * a.length))]; }
        var fits = layoutsFor(d.product, d.orient, d.job).filter(function (k) {
            return n > 1 ? LAYOUTS[k].max >= n : !isMulti(k) && (!n || LAYOUTS[k].photo);
        });
        var fresh = fits.filter(function (k) { return list(o.avoid).indexOf(k) < 0; });
        if (fits.length) d.layout = pick(fresh.length ? fresh : fits);
        s.layoutTouched = true;
        s.shape = pick(SHAPE_KEYS);
        s.edge = pick(EDGE_KEYS);
        s.pattern = pick(['none', pick(PATTERN_KEYS), pick(PATTERN_KEYS)]);
        s.hero = pick(SIZES3);
        s.mix = pick([0, 1, 2, 3, 4, 5, 6, 7]);
        s.badge.side = pick(['left', 'right']);
        s.badge.size = pick(['S', 'M', 'M', 'L']);
        if (s.border !== 'mat') s.border = pick(['none', 'none', 'none', 'keyline']);
        if (list(o.fonts).length) { s.font = pick(o.fonts); s.fontTouched = true; }
        return normalizeDoc(d);
    }

    // ---- words (alt text, PDF metadata) ----

    var READING = ['rank', 'name', 'sign', 'title', 'tagline', 'pill', 'day', 'mon', 'date', 'time', 'place', 'fee', 'schedule', 'claim', 'host', 'extra', 'cta', 'qrurl', 'footer', 'credit'];
    /** The texts of a display list in reading order (the date tile is left out when the date line is there). */
    function words(L) {
        var texts = (isObj(L) ? list(L.items) : []).filter(function (i) { return isObj(i) && i.kind === 'text' && list(i.lines).length; });
        var hasDate = texts.some(function (t) { return (t.role === 'date' || t.role === 'pill') && /\d/.test(t.lines.join('')); });
        texts = texts.map(function (t, i) { return { t: t, i: i, r: READING.indexOf(t.role) }; })
            .filter(function (e) { return !(hasDate && (e.t.role === 'day' || e.t.role === 'mon')); });
        texts.sort(function (a, b) { return (a.r - b.r) || (a.t.box.y - b.t.box.y) || (a.t.box.x - b.t.box.x) || (a.i - b.i); });
        return texts.map(function (e) { return e.t.lines.join(e.t.role === 'qrurl' ? '' : ' '); });
    }

    // ---- preflight (print-design §9.8) ----

    var FIELD_NAMES = {
        title: 'title', tagline: 'tagline', date: 'date', time: 'time', place: 'place', fee: 'fee', host: 'host line',
        schedule: 'schedule', claim: 'claims', extra: 'extra line', cta: 'call to action', qrurl: 'web address',
        pill: 'date', rank: 'group name', name: 'group name', day: 'date', mon: 'date', sign: 'sign word', footer: 'footer', credit: 'credit'
    };
    var DROPPED_NAMES = { wordmark: 'the group name', claims: 'the claims', tagline: 'the tagline', host: 'the host line', credit: 'the photo credit' };
    function andList(a) { return a.length <= 1 ? a.join('') : a.slice(0, -1).join(', ') + ' and ' + a[a.length - 1]; }

    /**
     * The "Ready to print?" list: [{code, level:'block'|'warn', message,
     * target}], blocks first. ctx: {today, photos, qr (the reply, with
     * warnings), badge, badgeState (ImpFile.markLoader's), eventChanges}.
     */
    function preflight(doc, L, ctx) {
        var d = normalizeDoc(doc);
        ctx = isObj(ctx) ? ctx : {};
        L = isObj(L) ? L : { items: [], dropped: [], cut: [] };
        var items = list(L.items);
        var cls = L.cls || (PRODUCTS[d.product] || {}).cls || 'sheet';
        var out = [];
        function add(code, level, message, target) { out.push({ code: code, level: level, message: message, target: target }); }

        if (L.creditBlocked) add('credit_unfit', 'block', "This size is too small to carry the photographer's credit. Choose a larger size or a photo that doesn't require credit.", 'credit');
        var gone = d.photos.some(function (p) { return !photoIn(ctx.photos, p.id); });
        if (gone) add('photo_gone', 'block', (d.photos.length > 1 ? 'One of the photos' : 'This photo') + ' is no longer available. Choose another photo.', 'photo');
        var empty = items.filter(function (i) { return isObj(i) && i.kind === 'photo' && i.empty; }).length;
        if (empty) add('photo_missing', 'block', 'This layout needs ' + (empty === 1 ? 'one more photo' : 'at least ' + PHOTOS_MIN + ' photos') + '. Add ' + (empty === 1 ? 'it' : 'them') + ', or choose a layout for one photo.', 'photo');
        var q = isObj(L.qr) ? L.qr : null;
        var qrOn = d.qr.kind !== 'none';
        var tiny = !!(q && !q.pending && q.module > 0 && q.module < mm(0.33));
        if (tiny) add('qr_module_tiny', 'block', 'The QR code is too dense to print at this size. Make it larger or use a shorter address.', 'qr');
        if (qrOn && !qrTargetComplete(d.qr)) add('qr_target', 'block', 'Choose what the QR code opens, or turn the code off.', 'qr');
        else if (qrOn && (!q || q.pending)) add('qr_wait','block', 'The QR code is still loading. Check your connection and try again.', 'qr');

        // photo resolution, each photo at its own size
        items.forEach(function (ph) {
            if (!isObj(ph) || ph.kind !== 'photo' || gone) return;
            var ref = d.photos[ph.ref || 0];
            var pd = ref ? photoIn(ctx.photos, ref.id) : null;
            if (!pd) return;
            var ppi = effectivePpi(pd, ref, { w: ph.w, h: ph.h });
            var band = ppiBand(ppi, cls);
            var what = d.photos.length > 1 ? 'Photo ' + ((ph.ref || 0) + 1) : 'The photo';
            if (band === 'soft') add('photo_soft', 'warn', what + ' will print soft up close (' + Math.round(ppi) + ' ppi). Zoom out or pick a sharper photo.', 'photo');
            if (band === 'small') add('photo_small', 'warn', what + ' is too small for this size (' + Math.round(ppi) + ' ppi) and will look blurry.', 'photo');
        });
        // badge: did it load, and its resolution
        if (d.style.badge.show && ctx.badgeState === 'missing') add('badge_missing', 'block', "Your logo couldn't be loaded. Check your connection and try again, or untick Show the logo.", 'badge');
        else if (isObj(L.badge) && ctx.badgeState === 'fallback') add('badge_fallback', 'warn', "Your logo couldn't be loaded, so the phoenix is in its place. Choose another logo, or reload the page to try again.", 'badge');
        else if (isObj(L.badge) && isObj(ctx.badge) && ctx.badge.w > 0) {
            var ba = badgeAdvice(ctx.badge.w, L.badge.w, cls);
            if (ba.band === 'soft' || ba.band === 'small') add('badge_soft', 'warn', 'Your heraldry is small. It prints sharp up to ' + ba.maxIn + ' in.', 'badge');
        }
        // cut and dropped text
        var cutRoles = [];
        items.forEach(function (i) { if (isObj(i) && i.kind === 'text' && i.cut && cutRoles.indexOf(i.role) < 0) cutRoles.push(i.role); });
        list(L.cut).forEach(function (r) { if (cutRoles.indexOf(r) < 0) cutRoles.push(r); });
        var cutFields = [];
        cutRoles.forEach(function (r) {
            var f = FIELD_NAMES[r] || r;
            if (cutFields.indexOf(f) >= 0) return;
            cutFields.push(f);
            add('text_cut', r === 'title' || r === 'sign' ? 'block' : 'warn', "Some of the " + f + " didn't fit. Shorten it or choose a larger size.", r);
        });
        var dropped = list(L.dropped).filter(function (k) { return k !== 'qrurl'; });
        if (dropped.length) add('text_dropped', 'warn', "There wasn't room for " + andList(dropped.map(function (k) { return DROPPED_NAMES[k] || k; })) + ' at this size.', dropped[0]);
        if (list(L.dropped).indexOf('qrurl') >= 0) add('qrurl_dropped', 'warn', "The web address didn't fit under the code at this size. People without a camera can't reach it.", 'qr');

        // dates and places
        var eventJob = EVENT_JOBS.indexOf(d.job) >= 0;
        var w = d.when;
        if (w.mode === 'auto' && w.start && isoOk(ctx.today) && (w.end || w.start) < ctx.today) add('event_past', 'warn', 'This date has already passed.', 'date');
        if (eventJob && (w.mode === 'manual' ? !w.manual.trim() : !w.start)) add('event_no_date', 'warn', 'This flyer has no date.', 'date');
        if ((eventJob || d.job === 'recruit') && !placeLines(d.place).length) add('event_no_place', 'warn', 'This flyer has no place.', 'place');
        var changes = list(ctx.eventChanges).map(function (c) { return eventChangeText(c); }).filter(Boolean);
        if (changes.length) add('event_changed', 'warn', 'The event changed since this design was saved: ' + changes.join('; ') + '.', 'title');
        if (w.mode === 'manual') add('date_manual', 'warn', "You wrote the date yourself, so the weekday isn't checked. Read it once more.", 'date');

        // QR size and the server's warnings
        if (q && !q.pending) {
            var floorPx = qrBoxPx(d.product, d.job, 'M');
            if (q.size < floorPx - 0.5 || (!tiny && q.module < mm(0.5))) {
                add('qr_below_floor', 'warn', 'The QR code is small for this size. It may not scan from ' + (cls === 'poster' ? '2 m' : '1 m') + ' away.', 'qr');
            }
        }
        var reply = qrOn ? qrReply(ctx.qr) : null;
        if (reply) reply.warnings.forEach(function (x) { add(x.code, 'warn', x.message, 'qr'); });

        // contrast (luminance, so red on blue that photocopies gray on gray is caught)
        var seen = [];
        items.forEach(function (i) {
            if (!isObj(i) || i.kind !== 'text' || !hex(i.ink) || !hex(i.on)) return;
            var min = (i.role === 'title' || i.role === 'sign') ? 3 : 4.5;
            if (ImpCore.contrastRatio(i.ink, i.on) >= min || seen.indexOf(i.role) >= 0) return;
            seen.push(i.role);
            add('contrast_low', 'warn', 'The ' + (FIELD_NAMES[i.role] || i.role) + ' is hard to read on this color, and harder on a black-and-white copy.', i.role);
        });

        return out.filter(function (f) { return f.level === 'block'; }).concat(out.filter(function (f) { return f.level !== 'block'; }));
    }

    // ---- "See it photocopied" (PS-22) ----
    // A black-and-white copier sees lightness only (luma, Rec. 601 weights on
    // the sRGB values, as a scanner does), drops pale tones to paper, prints
    // dark ones solid and renders the rest as a few coarse grays. copyTone is
    // that curve; ImpPrintPaint's photocopy preview applies it per pixel and
    // photocopyFindings reads the same steps, so the check matches the preview.

    var COPY_BLACK = 0.2, COPY_WHITE = 0.85, COPY_STEPS = 3;
    /** A lightness 0..1 -> the copied gray 0 (toner) .. 1 (paper), in COPY_STEPS steps. */
    function copyTone(luma) {
        var t = clamp01((num(luma, 0, 1, 0) - COPY_BLACK) / (COPY_WHITE - COPY_BLACK));
        return Math.round(t * COPY_STEPS) / COPY_STEPS;
    }
    /** '#rrggbb' -> its copied gray (0..1), or null for anything else. */
    function copyGray(color) {
        var h = hex(color);
        if (!h) return null;
        var r = parseInt(h.slice(1, 3), 16), g = parseInt(h.slice(3, 5), 16), b = parseInt(h.slice(5, 7), 16);
        return copyTone((0.299 * r + 0.587 * g + 0.114 * b) / 255);
    }
    /**
     * What a black-and-white copy loses, for the "See it photocopied" toggle:
     * [{code, message, target}], one per field whose ink and background copy
     * less than two gray steps apart. Photocopy-friendly (mono) copies cleanly.
     */
    function photocopyFindings(L) {
        if (!isObj(L) || L.mono === true) return [];
        var out = [], fields = [];
        list(L.items).forEach(function (i) {
            if (!isObj(i) || i.kind !== 'text' || !list(i.lines).length) return;
            var a = copyGray(i.ink), b = copyGray(i.on);
            if (a === null || b === null || Math.abs(a - b) >= 0.5) return;
            var f = FIELD_NAMES[i.role] || i.role;
            if (fields.indexOf(f) >= 0) return;
            fields.push(f);
            out.push({ code: 'copy_text_faint', message: 'On a black-and-white copy the ' + f + ' turns gray on gray. A darker or lighter color keeps it readable.', target: i.role });
        });
        return out;
    }

    // ---- printing instructions (§9.9) ----

    var PAPER_NAMES = {
        letter: 'Letter (8.5 x 11 in)', a4: 'A4 (210 x 297 mm)', tabloid: 'Tabloid (11 x 17 in)', a3: 'A3 (297 x 420 mm)',
        half_letter: 'Half Letter (5.5 x 8.5 in)', quarter_letter: 'Quarter Letter (4.25 x 5.5 in)',
        a5: 'A5 (148 x 210 mm)', a6: 'A6 (105 x 148 mm)', card_us: 'Card (3.5 x 2 in)', card_iso: 'Card (85 x 55 mm)'
    };
    /** The lines for the download confirmation. out: {mode:'home'|'shop', nup: bool}. */
    function instructions(doc, out) {
        var d = normalizeDoc(doc);
        out = isObj(out) ? out : {};
        var p = PRODUCTS[d.product];
        var shop = out.mode === 'shop';
        var sheet = !shop && out.nup ? sheetGeom(d.product) : null;
        var lines = ['Print at Actual size (100%), not Fit to page.'];
        lines.push('Paper: ' + (sheet ? PAPER_NAMES[sheet.paper] : (PAPER_NAMES[d.product] || p.label)) + '.');
        if (sheet) {
            lines.push('Cut along the gray lines.');
            lines.push('Saves paper and ink: ' + sheet.count + (p.cls === 'card' ? ' cards' : ' flyers') + ' per sheet.');
        }
        if (shop) lines.push('Tell the shop: “Full bleed, trim to ' + p.size + '.” They will know what it means.');
        if (d.qr.kind !== 'none') lines.push('Print one copy and scan it with your phone before you print the rest.');
        if (p.cls === 'poster') lines.push('Paper tip: matte 80 lb / 120 gsm cover; gloss glares under store lights.');
        if (p.cls === 'handbill') lines.push('Paper tip: regular copy paper is fine.');
        return lines;
    }

    return {
        // tables
        PRODUCTS: PRODUCTS,
        PRODUCT_KEYS: PRODUCT_KEYS,
        FAMILY_TWIN: FAMILY_TWIN,
        FLOORS: FLOORS,
        JOBS: JOBS,
        JOB_KEYS: JOB_KEYS,
        LAYOUTS: LAYOUTS,
        TAGLINES: TAGLINES,
        CLAIMS: CLAIMS,
        CTA: CTA,
        SIGN_WORDS: SIGN_WORDS,
        ARROWS: ARROWS,
        FLOOR_HEX: FLOOR_HEX,
        PX: PX,
        pt: pt,
        mm: mm,
        inch: inch,
        layoutsFor: layoutsFor,
        isMulti: isMulti,
        MIXES: MIXES,
        EDGES: EDGES,
        artFor: artFor,
        shuffleLook: shuffleLook,
        jobTakesPhoto: jobTakesPhoto,
        jobsFor: jobsFor,
        floorKey: floorKey,
        // geometry
        pageGeom: pageGeom,
        viewport: viewport,
        sheetGeom: sheetGeom,
        cropMarks: cropMarks,
        copyTone: copyTone,
        copyGray: copyGray,
        photocopyFindings: photocopyFindings,
        regions: regions,
        stripPlan: stripPlan,
        // words
        weekdayOf: weekdayOf,
        dateText: dateText,
        timeText: timeText,
        dateTile: dateTile,
        scheduleLine: scheduleLine,
        feeText: feeText,
        placeLines: placeLines,
        shortUrl: shortUrl,
        fileName: fileName,
        slug: slug,
        // document
        newDoc: newDoc,
        normalizeDoc: normalizeDoc,
        migrateDoc: migrateDoc,
        applyEvent: applyEvent,
        applyPark: applyPark,
        applyBrand: applyBrand,
        switchProduct: switchProduct,
        switchFamily: switchFamily,
        reconcile: reconcile,
        eventChangeText: eventChangeText,
        toHandoff: toHandoff,
        fromHandoff: fromHandoff,
        // photo and badge
        PPI_LABELS: PPI_LABELS,
        photoCrop: photoCrop,
        zoomPhoto: zoomPhoto,
        effectivePpi: effectivePpi,
        ppiBand: ppiBand,
        photoFitness: photoFitness,
        badgeAdvice: badgeAdvice,
        // credit
        creditFor: creditFor,
        creditsFor: creditsFor,
        // QR
        qrTargetComplete: qrTargetComplete,
        qrPick: qrPick,
        qrRuns: qrRuns,
        qrFloorIn: qrFloorIn,
        qrBoxPx: qrBoxPx,
        // layout and checks
        layout: layout,
        words: words,
        preflight: preflight,
        instructions: instructions
    };
});
