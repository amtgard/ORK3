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

    function product(key, label, family, cls, floors, sw, sh, orients, nup) {
        var iso = family === 'iso';
        var u = iso ? mm : inch;
        return {
            key: key, label: label, family: family, cls: cls, floors: floors,
            w: u(sw), h: u(sh), orients: orients,
            safe: iso ? mm(6) : inch(0.25),
            bleed: iso ? mm(3) : inch(0.125),
            size: sw + ' x ' + sh + (iso ? ' mm' : ' in'),
            nup: nup || null
        };
    }

    var BOTH = ['portrait', 'landscape'], PORTRAIT = ['portrait'];
    var PRODUCTS = {
        letter: product('letter', 'Letter flyer', 'us', 'sheet', 'sheet', 8.5, 11, BOTH),
        a4: product('a4', 'A4 flyer', 'iso', 'sheet', 'sheet', 210, 297, BOTH),
        tabloid: product('tabloid', 'Tabloid poster', 'us', 'poster', 'poster', 11, 17, BOTH),
        a3: product('a3', 'A3 poster', 'iso', 'poster', 'poster', 297, 420, BOTH),
        half_letter: product('half_letter', 'Half-sheet handbill', 'us', 'handbill', 'handbill', 5.5, 8.5, PORTRAIT, { paper: 'letter', orient: 'landscape', cols: 2, rows: 1 }),
        quarter_letter: product('quarter_letter', 'Quarter-sheet handbill', 'us', 'handbill', 'handbill_small', 4.25, 5.5, PORTRAIT, { paper: 'letter', orient: 'portrait', cols: 2, rows: 2 }),
        a5: product('a5', 'A5 handbill', 'iso', 'handbill', 'handbill', 148, 210, PORTRAIT, { paper: 'a4', orient: 'landscape', cols: 2, rows: 1 }),
        a6: product('a6', 'A6 handbill', 'iso', 'handbill', 'handbill_small', 105, 148, PORTRAIT, { paper: 'a4', orient: 'portrait', cols: 2, rows: 2 })
    };
    var PRODUCT_KEYS = ['letter', 'a4', 'tabloid', 'a3', 'half_letter', 'quarter_letter', 'a5', 'a6'];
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
        sign: { body: 18, bodyStart: 22, title: 81, titleStart: 96, caps: 14, credit: 7 }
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
        recruit: { key: 'recruit', label: 'Recruit for my park', product: 'letter', orient: 'portrait', layouts: ['photo_hero', 'type_only'], title: 'Come fight with us', tagline: true, cta: CTA.recruit, qr: 'scope', levels: ['park', 'kingdom'], products: null, orients: null },
        event_poster: { key: 'event_poster', label: 'Event poster', product: 'letter', orient: 'portrait', layouts: ['photo_hero', 'event_card'], title: '', tagline: false, cta: CTA.event, qr: 'event', levels: ['park', 'kingdom'], products: null, orients: null },
        event_handbill: { key: 'event_handbill', label: 'Event handbill', product: 'quarter_letter', orient: 'portrait', layouts: ['event_card', 'event_card'], title: '', tagline: false, cta: CTA.event, qr: 'event', levels: ['park', 'kingdom'], products: null, orients: null },
        table_sign: { key: 'table_sign', label: 'Demo table sign', product: 'letter', orient: 'landscape', layouts: ['table_sign', 'table_sign'], title: 'Ask us about Amtgard', tagline: true, cta: CTA.sign, qr: 'scope', levels: ['park', 'kingdom', 'amtgard'], products: SIGN_PRODUCTS, orients: ['landscape'] },
        site_sign: { key: 'site_sign', label: 'Site sign', product: 'letter', orient: 'landscape', layouts: ['site_sign', 'site_sign'], title: '', tagline: false, cta: '', qr: 'none', levels: ['park', 'kingdom', 'amtgard'], products: SIGN_PRODUCTS, orients: ['landscape'] },
        custom: { key: 'custom', label: 'Flyer or poster', product: 'letter', orient: 'portrait', layouts: ['photo_hero', 'type_only'], title: '', tagline: false, cta: CTA.sign, qr: 'url', levels: ['amtgard'], products: null, orients: null }
    };
    var JOB_KEYS = ['recruit', 'event_poster', 'event_handbill', 'table_sign', 'site_sign', 'custom'];
    var EVENT_JOBS = ['event_poster', 'event_handbill'];
    var P18_JOBS = ['recruit', 'table_sign'];

    var FLYER_JOBS = ['recruit', 'event_poster', 'event_handbill', 'custom'];
    var LAYOUTS = {
        photo_hero: { key: 'photo_hero', label: 'Photo on top', orients: BOTH, photo: true, jobs: FLYER_JOBS },
        event_card: { key: 'event_card', label: 'Event card', orients: BOTH, photo: true, jobs: FLYER_JOBS },
        type_only: { key: 'type_only', label: 'Words only', orients: BOTH, photo: false, jobs: FLYER_JOBS },
        table_sign: { key: 'table_sign', label: 'Table sign', orients: ['landscape'], photo: false, jobs: ['table_sign'] },
        site_sign: { key: 'site_sign', label: 'Site sign', orients: ['landscape'], photo: false, jobs: ['site_sign'] }
    };
    var LAYOUT_KEYS = ['photo_hero', 'event_card', 'type_only', 'table_sign', 'site_sign'];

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
            return L.orients.indexOf(orient) >= 0 && (!job || L.jobs.indexOf(job) >= 0);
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
     * at the viewport's top-left: the photo rectangle (L.photoRect, else the
     * first photo item) clipped to the viewport is one 'jpeg' region, and the
     * rest is up to four 'flat' rectangles (above, left, right, below). An
     * exact, disjoint cover of pxW x pxH.
     */
    function regions(L, vp) {
        var W = vp.pxW, H = vp.pxH;
        var whole = [{ kind: 'flat', x: 0, y: 0, w: W, h: H }];
        var r = L && L.photoRect;
        if (!r && L && Array.isArray(L.items)) {
            for (var i = 0; i < L.items.length; i++) if (L.items[i] && L.items[i].kind === 'photo') { r = L.items[i]; break; }
        }
        if (!r || !(r.w > 0) || !(r.h > 0)) return whole;
        var sx = W / vp.w, sy = H / vp.h;
        function cl(v, max) { return v <= 0 ? 0 : (v >= max ? max : v); }
        var x0 = cl(Math.round((r.x - vp.x) * sx), W), x1 = cl(Math.round((r.x + r.w - vp.x) * sx), W);
        var y0 = cl(Math.round((r.y - vp.y) * sy), H), y1 = cl(Math.round((r.y + r.h - vp.y) * sy), H);
        if (x1 <= x0 || y1 <= y0) return whole;
        var out = [];
        if (y0 > 0) out.push({ kind: 'flat', x: 0, y: 0, w: W, h: y0 });
        if (x0 > 0) out.push({ kind: 'flat', x: 0, y: y0, w: x0, h: y1 - y0 });
        out.push({ kind: 'jpeg', x: x0, y: y0, w: x1 - x0, h: y1 - y0 });
        if (x1 < W) out.push({ kind: 'flat', x: x1, y: y0, w: W - x1, h: y1 - y0 });
        if (y1 < H) out.push({ kind: 'flat', x: 0, y: y1, w: W, h: H - y1 });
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

    /** One schedule entry in the doc's shape, from the doc's own rows or the server's park-day rows. */
    function schedEntry(x) {
        if (!isObj(x)) return null;
        function g(a, b) { return pick(x, a, b); }
        return {
            id: int(g('id', 'ParkDayId'), 0, 2147483647),
            on: bool(x.on),
            recurrence: oneOf(g('recurrence', 'Recurrence'), RECURRENCES, 'weekly'),
            weekDay: weekdayName(g('weekDay', 'WeekDay')),
            weekOfMonth: int(g('weekOfMonth', 'WeekOfMonth'), 0, 5),
            monthDay: int(g('monthDay', 'MonthDay'), 0, 31),
            weekInterval: int(g('weekInterval', 'WeekInterval'), 0, 52),
            time: timeOk(g('time', 'Time')),
            purpose: oneOf(g('purpose', 'Purpose'), PURPOSES, 'park-day'),
            description: clampStr(g('description', 'Description'), 120, ''),
            online: bool(g('online', 'Online')),
            alternate: bool(g('alternate', 'Alternate')),
            place: clampStr(g('place', 'Place'), 120, '')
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

    /** Up to two lines: the place's name, then "address, city, province" (without a name: the address, then "city, province"). */
    function placeLines(place) {
        if (!isObj(place)) return [];
        function g(a, b) { return str(pick(place, a, b)).trim(); }
        var name = g('name', 'Name'), address = g('address', 'Address');
        var cityLine = [g('city', 'City'), g('province', 'Province')].filter(Boolean).join(', ');
        var lines = name ? [name, [address, cityLine].filter(Boolean).join(', ')] : [address, cityLine];
        return lines.filter(Boolean).slice(0, 2);
    }

    /** The address printed under a QR code: scheme and "www." dropped (and a bare host's trailing slash). */
    function shortUrl(url) {
        var s = str(url).trim();
        s = s.replace(/^[a-z][a-z0-9+.\-]*:\/\//i, '').replace(/^www\./i, '');
        if (/^[^\/?#]+\/$/.test(s)) s = s.slice(0, -1);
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

    var FLOOR_HEX = '#14285a', FLOOR_C2 = '#3a6db5', FLOOR_FONT = 'open-sans';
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
    // studio's and the brand's {mode, c1, c2, dir}.
    function fillFromAny(f) {
        if (!isObj(f)) return floorFill();
        if (Array.isArray(f.stops) && f.stops.length) return normFill(f);
        var c1 = hex(f.c1), c2 = hex(f.c2);
        if (!c1) return floorFill();
        var mode = oneOf(f.mode, FILL_MODES, 'solid');
        return normFill({ mode: mode, stops: mode === 'custom' && c2 ? [c1, c2] : [c1], angle: f.dir === 'diagonal' ? 135 : 90 });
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
    function normPhotos(list) {
        var out = [];
        (Array.isArray(list) ? list : []).forEach(function (p) {
            if (out.length >= 1) return;   // 0 or 1 photo in v1
            var r = photoRef(p);
            if (r) out.push(r);
        });
        return out;
    }
    function normPlace(p) {
        var o = isObj(p) ? p : {};
        return {
            name: clampStr(pick(o, 'name', 'Name'), 120, ''),
            address: clampStr(pick(o, 'address', 'Address'), 120, ''),
            city: clampStr(pick(o, 'city', 'City'), 120, ''),
            province: clampStr(pick(o, 'province', 'Province'), 120, '')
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

    function defaultLayout(job, hasPhoto, offered) {
        var want = JOBS[job].layouts[hasPhoto ? 0 : 1];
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
                wordmark: true, mono: false, layoutTouched: false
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
        d.photos = normPhotos(r.photos);
        var offered = layoutsFor(d.product, d.orient, job);
        d.layout = offered.indexOf(r.layout) >= 0 ? r.layout : defaultLayout(job, d.photos.length > 0, offered);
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
            layoutTouched: bool(s.layoutTouched)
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

    // The server's Event payload (PascalCase) or the same in camelCase.
    function eventFacts(ev) {
        if (!isObj(ev)) return null;
        function g(a, b) { return pick(ev, a, b); }
        var host = g('Host', 'host');
        var fee = g('Fee', 'fee');
        var feeN = fee === null || fee === undefined || fee === '' ? NaN : num(fee, -Infinity, Infinity, NaN);
        return {
            eventId: int(g('EventId', 'eventId'), 0, 2147483647),
            detailId: int(g('DetailId', 'detailId'), 0, 2147483647),
            name: str(g('Name', 'name')),
            start: isoOk(g('Start', 'start')),
            end: isoOk(g('End', 'end')),
            startTime: timeOk(g('StartTime', 'startTime')),
            endTime: timeOk(g('EndTime', 'endTime')),
            place: normPlace(g('Place', 'place')),
            fee: feeN > 0 ? feeN : null,
            host: isObj(host) ? str(pick(host, 'Line', 'line')) : str(host),
            heraldry: str(g('Heraldry', 'heraldry')),
            snapshot: normSnapshot(g('Snapshot', 'snapshot'))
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
        var days = pick(park, 'Days', 'days');
        var on = 0;
        d.schedule = (Array.isArray(days) ? days : []).map(schedEntry).filter(Boolean).slice(0, SCHEDULE_MAX);
        d.schedule.forEach(function (s) {
            s.on = !s.online && on < SCHEDULE_ON_MAX && scheduleLine(s) !== '';
            if (s.on) on++;
        });
        d.fill = { kind: 'park', eventId: 0, detailId: 0, parkId: int(pick(park, 'ParkId', 'parkId'), 0, 2147483647), snapshot: null };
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
            var angle = isFinite(f.angle) && f.angle !== null && f.angle !== '' ? Number(f.angle) : (f.dir === 'diagonal' ? 135 : 90);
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
     * Removes photo references the photo map (an object keyed by id, or a
     * Map) does not hold. -> {doc, dropped:[ids]}. When the photo goes and
     * the user never chose a layout, the job's no-photo layout takes over.
     */
    function reconcile(doc, photoMap) {
        var d = normalizeDoc(doc);
        var dropped = [];
        function has(id) {
            if (photoMap && typeof photoMap.has === 'function') return photoMap.has(id) || photoMap.has(String(id));
            return isObj(photoMap) && Object.prototype.hasOwnProperty.call(photoMap, String(id)) && photoMap[id] !== null && photoMap[id] !== undefined;
        }
        d.photos = d.photos.filter(function (p) {
            if (has(p.id)) return true;
            dropped.push(p.id);
            return false;
        });
        if (dropped.length && !d.photos.length && !d.style.layoutTouched) {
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
     */
    function fromHandoff(handoff, ctx) {
        var h = isObj(handoff) ? handoff : {};
        ctx = isObj(ctx) ? ctx : {};
        var eventId = int(h.eventId, 0, 2147483647);
        var facts = eventFacts(ctx.event);
        var ev = facts && (eventId === 0 || facts.eventId === eventId) ? ctx.event : null;
        var job = (eventId > 0 || ev) ? 'event_poster' : 'custom';
        var photo = ctx.photo || (int(h.photoId, 0, 2147483647) > 0 ? { id: int(h.photoId, 0, 2147483647) } : null);
        var c = {};
        Object.keys(ctx).forEach(function (k) { c[k] = ctx[k]; });
        c.photo = photo;
        c.event = ev;
        c.title = '';
        c.date = '';
        var d = newDoc(job, c);
        if (d.photos.length) {
            var offered = layoutsFor(d.product, d.orient, d.job);
            if (offered.indexOf('photo_hero') >= 0) d.layout = 'photo_hero';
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

    return {
        // tables
        PRODUCTS: PRODUCTS,
        PRODUCT_KEYS: PRODUCT_KEYS,
        FAMILY_TWIN: FAMILY_TWIN,
        FLOORS: FLOORS,
        JOBS: JOBS,
        JOB_KEYS: JOB_KEYS,
        LAYOUTS: LAYOUTS,
        LAYOUT_KEYS: LAYOUT_KEYS,
        TAGLINES: TAGLINES,
        CLAIMS: CLAIMS,
        CTA: CTA,
        SIGN_WORDS: SIGN_WORDS,
        ARROWS: ARROWS,
        PAPERS: PAPERS,
        FLOOR_HEX: FLOOR_HEX,
        PX: PX,
        pt: pt,
        mm: mm,
        inch: inch,
        layoutsFor: layoutsFor,
        jobsFor: jobsFor,
        floorKey: floorKey,
        // geometry
        pageGeom: pageGeom,
        viewport: viewport,
        sheetGeom: sheetGeom,
        cropMarks: cropMarks,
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
        fromHandoff: fromHandoff
    };
});
