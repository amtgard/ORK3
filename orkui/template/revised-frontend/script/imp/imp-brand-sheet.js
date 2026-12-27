/*
 * ImpBrandSheet: the pure brand-sheet layout and the logo-pack manifest
 * (brand-design §7.4, marketing M10). No DOM, no network: the caller passes
 * a `measure(text, face, pt, bold) -> width in points` function, and
 * ImpBrandKit draws the ops and fetches the files.
 *
 *   layout(brand, {includeInternal, hasQr, measure}) -> {page:{w:612, h:792}, ops, dropped}
 *     One US Letter page, 36 pt margins, text never under 8 pt. Ops are in
 *     points with a top-left origin, each with x, y, w, h:
 *       rect   {color}                                    a filled rectangle
 *       text   {text, pt, bold, color, face:'open-sans'}  one line in Open Sans
 *       sample {text, pt, color, face:fontKey}            one line in a brand font
 *       mark   {markId, version, url, ground}             an image, contain-fitted in the box
 *       qr     {}                                         the QR code with its quiet zone
 *     Overflow (tested): rules go one at a time from the last ('rule:N'),
 *     then the third tagline ('tagline:3'), then the RGB lines ('rgb'); then
 *     the short About is cut line by line with an ellipsis ('about'), only
 *     while a cut lowers the page and never below one line. Then whole
 *     sections go: the hashtags ('hashtags'), the accounts ('accounts'), the
 *     taglines ('taglines'). Required lines are never cut short (no line
 *     limit, no ellipsis). If they still do not fit they run across the page
 *     with the QR in a narrow column beside them ('wide'). Then the rest of
 *     the optional content goes: the QR and its caption ('qr'), the last
 *     About line ('about:none'), the mark's usage note ('usage') and the
 *     font samples ('font-samples'). Only then do required lines go, whole
 *     and from the last ('required:N'); a page that still overflows has
 *     whatever crosses the bottom left off ('clip'). The most the editor
 *     saves (12 lines of 160 characters) is tested to fit whole, QR or not,
 *     internal or not. `dropped` lists what went, in order.
 *   qrRects(qrOp, {size, rows}) -> [{x, y, w, h}]  black modules (row runs
 *     merged) inside a 4-module quiet zone.
 *   packManifest(brand, {includeInternal}) -> [{name, kind:'file'|'square'|'text', …}]
 *     Per mark allowed by includeInternal: {slug}-{version}.{ext} from
 *     file.master, then {slug}-square-1080.png; then colors.txt and USAGE.txt.
 *
 * Depends on ImpBrandCore (node: require; browser: root.ImpBrandCore, read at
 * call time). UMD: module.exports in node, root.ImpBrandSheet in the browser.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(root, require('./imp-brand-core.js'));
    else if (!root.ImpBrandSheet) root.ImpBrandSheet = factory(root, null);
})(this, function (root, nodeCore) {
    'use strict';

    function BC() {
        var c = nodeCore || (root && root.ImpBrandCore) || (typeof window !== 'undefined' && window.ImpBrandCore) || null;
        if (!c) throw new Error('ImpBrandSheet needs ImpBrandCore (load imp-brand-core.js first).');
        return c;
    }

    var PAGE_W = 612, PAGE_H = 792;
    var M = 36;                       // margin
    var RIGHT = PAGE_W - M;           // 576
    var BOTTOM = PAGE_H - M;          // 756
    var CW = RIGHT - M;               // 540
    var MIN_PT = 8;
    var LEAD = 1.3;                   // line box = pt x LEAD

    // Two columns: the top block (mark and fonts | colors) and the words.
    var COL_L = { x: M, w: 250 };
    var COL_R = { x: M + 270, w: CW - 270 };

    var INK = '#111111', MUTED = '#555555', LINE = '#c8c8c8', WHITE = '#ffffff';
    var DARK_GROUND = '#1c1c1c', ALERT = '#a4161a';
    var ELLIPSIS = '…';
    var BULLET = '• ';
    var MAX_RULES_PER_KIND = 6;
    var MAX_TAGLINES = 3;
    var BODY_SAMPLE = 'Join us in the park for battle games, crafts and good company.';
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    var INTERNAL_HEADING = 'Internal: not for distribution';
    var ROLE_LABEL = { primary: 'Primary', secondary: 'Secondary', accent: 'Accent' };

    function list(v) { return Array.isArray(v) ? v : []; }
    function str(v) { return v === null || v === undefined ? '' : String(v).trim(); }
    function lh(pt) { return pt * LEAD; }

    function humanDate(ymd) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(str(ymd));
        if (!m || +m[2] < 1 || +m[2] > 12) return '';
        return MONTHS[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1];
    }

    function hexOf(c) {
        var h = str(c && c.hex).toLowerCase();
        return /^#[0-9a-f]{6}$/.test(h) ? h : '';
    }
    function rgbOf(c, hex) {
        if (c && Array.isArray(c.rgb) && c.rgb.length === 3) return c.rgb.map(function (v) { return Math.round(+v) || 0; });
        return [1, 3, 5].map(function (i) { return parseInt(hex.substr(i, 2), 16); });
    }

    function scopeNames(brand) {
        var s = (brand && brand.scope) || {};
        var full = str(s.fullName) || str(s.name) || 'Our group';
        var short = str(s.shortName) || str(s.name) || full;
        return { full: full, short: short };
    }

    // The rules a sheet may show: non-internal (internal too with
    // includeInternal), at most six of each kind, in brand order. Rule
    // numbers in `dropped` are positions in this list, from 1.
    function sheetRules(brand, includeInternal) {
        var out = [], n = { 'do': 0, dont: 0 };
        list(brand && brand.voice && brand.voice.rules).forEach(function (r) {
            if (!r || !str(r.text)) return;
            var kind = r.kind === 'dont' ? 'dont' : (r.kind === 'do' ? 'do' : '');
            if (!kind || (r.internal && !includeInternal) || n[kind] >= MAX_RULES_PER_KIND) return;
            n[kind]++;
            out.push({ kind: kind, text: str(r.text), internal: !!r.internal });
        });
        return out;
    }

    // ---- text ----

    function wrap(measure, text, face, pt, bold, width) {
        var lines = [];
        str(text).split(/\r?\n/).forEach(function (para) {
            var words = para.split(/\s+/).filter(Boolean);
            var cur = '';
            words.forEach(function (w) {
                var next = cur ? cur + ' ' + w : w;
                if (measure(next, face, pt, bold) <= width) { cur = next; return; }
                if (cur) lines.push(cur);
                // A word wider than the column breaks by characters.
                cur = '';
                while (measure(w, face, pt, bold) > width && w.length > 1) {
                    var k = w.length - 1;
                    while (k > 1 && measure(w.slice(0, k), face, pt, bold) > width) k--;
                    lines.push(w.slice(0, k));
                    w = w.slice(k);
                }
                cur = w;
            });
            if (cur) lines.push(cur);
        });
        return lines;
    }

    // The line cut to fit `width` with an ellipsis on the end.
    function withEllipsis(measure, line, face, pt, bold, width) {
        var s = line;
        while (s.length && measure(s + ELLIPSIS, face, pt, bold) > width) s = s.slice(0, -1);
        return s.replace(/\s+$/, '') + ELLIPSIS;
    }

    // The flow builder: pushes one op per line and returns the y under it.
    function writer(measure) {
        var ops = [];
        var self = {
            ops: ops,
            rect: function (x, y, w, h, color) { ops.push({ type: 'rect', x: x, y: y, w: w, h: h, color: color }); },
            // o {text, x, y, w, pt, bold, color, face, sample, maxLines, align}; -> {y, lines}
            block: function (o) {
                var face = o.sample ? o.face : 'open-sans';
                var pt = Math.max(MIN_PT, o.pt);
                var lines = wrap(measure, o.text, face, pt, !!o.bold, o.w);
                var max = o.maxLines === undefined ? Infinity : o.maxLines;
                if (lines.length > max) {
                    lines = lines.slice(0, max);
                    if (lines.length) lines[lines.length - 1] = withEllipsis(measure, lines[lines.length - 1], face, pt, !!o.bold, o.w);
                }
                var y = o.y;
                lines.forEach(function (line) {
                    var w = Math.min(o.w, measure(line, face, pt, !!o.bold));
                    var x = o.align === 'right' ? o.x + o.w - w : o.x;
                    var op = { type: o.sample ? 'sample' : 'text', x: x, y: y, w: w, h: lh(pt), text: line, pt: pt, color: o.color || INK, face: face };
                    if (!o.sample) op.bold = !!o.bold;
                    ops.push(op);
                    y += lh(pt);
                });
                return { y: y, lines: lines.length };
            },
            heading: function (text, col, y) {
                return self.block({ text: text, x: col.x, y: y, w: col.w, pt: 9, bold: true, maxLines: 2 }).y + 3;
            }
        };
        return self;
    }

    function fit(boxX, boxY, boxW, boxH, fw, fh) {
        if (!(fw > 0 && fh > 0)) return { x: boxX, y: boxY, w: boxW, h: boxH };
        var s = Math.min(boxW / fw, boxH / fh);
        var w = fw * s, h = fh * s;
        return { x: boxX + (boxW - w) / 2, y: boxY + (boxH - h) / 2, w: w, h: h };
    }

    // ---- the page ----

    function compose(brand, ctx, st) {
        var core = BC();
        var W = writer(ctx.measure);
        var names = scopeNames(brand);
        var y = M;

        if (ctx.includeInternal) {
            W.rect(M, y, CW, 20, ALERT);
            W.block({ text: INTERNAL_HEADING, x: M + 8, y: y + (20 - lh(10)) / 2, w: CW - 16, pt: 10, bold: true, color: WHITE, maxLines: 1 });
            y += 28;
        }
        y = W.block({ text: names.full, x: M, y: y, w: CW, pt: 20, bold: true, maxLines: 2 }).y;
        y = W.block({ text: 'Brand guide', x: M, y: y, w: CW, pt: 11, color: MUTED, maxLines: 1 }).y + 6;
        W.rect(M, y, CW, 0.75, LINE);
        y += 12;

        // -- top left: the primary mark on light and on dark, then fonts --
        var ly = W.heading('Main logo', COL_L, y);
        var usageShown = false;
        var onLight = core.brandMarkFor(brand, WHITE, {});
        if (onLight.mark && onLight.file) {
            var onDark = core.brandMarkFor(brand, DARK_GROUND, {});
            var tileW = (COL_L.w - 10) / 2, tileH = 96, pad = 10;
            [[onLight, WHITE, COL_L.x, 'On light'], [onDark, DARK_GROUND, COL_L.x + tileW + 10, 'On dark']].forEach(function (t) {
                var pick = t[0], ground = t[1], tx = t[2];
                W.rect(tx, ly, tileW, tileH, LINE);
                W.rect(tx + 0.75, ly + 0.75, tileW - 1.5, tileH - 1.5, ground);
                var f = pick.file;
                if (f && f.master) {
                    var b = fit(tx + pad, ly + pad, tileW - 2 * pad, tileH - 2 * pad, +f.w, +f.h);
                    W.ops.push({ type: 'mark', x: b.x, y: b.y, w: b.w, h: b.h, markId: pick.mark.id, version: pick.version, url: f.master, ground: ground,
                        cut: ground === DARK_GROUND && f.transparent === false });
                }
                W.block({ text: t[3], x: tx, y: ly + tileH + 2, w: tileW, pt: 8, color: MUTED, maxLines: 1 });
            });
            ly += tileH + 2 + lh(8) + 3;
            var mk = onLight.mark;
            var usage = str(mk.name);
            var cs = Math.round((+mk.clearSpace || 0) * 100);
            if (cs > 0) usage += (usage ? '. ' : '') + 'Keep ' + cs + '% of its height clear around it';
            var small = [];
            if (+mk.minIn > 0) small.push(mk.minIn + ' in in print');
            if (+mk.minPx > 0) small.push(mk.minPx + ' px on screen');
            if (small.length) usage += (usage ? '. ' : '') + 'Smallest: ' + small.join(', ');
            if (usage && st.usage) {
                ly = W.block({ text: usage + '.', x: COL_L.x, y: ly, w: COL_L.w, pt: 8, color: MUTED, maxLines: 3 }).y;
                usageShown = true;
            }
        }
        ly += 10;
        var fonts = core.brandFonts(brand);
        ly = W.heading('Fonts', COL_L, ly);
        ly = W.block({ text: 'Titles: ' + fonts.title.label, x: COL_L.x, y: ly, w: COL_L.w, pt: 8, color: MUTED, maxLines: 1 }).y;
        if (st.fontSamples) ly = W.block({ text: names.short, x: COL_L.x, y: ly, w: COL_L.w, pt: 18, sample: true, face: fonts.title.key, maxLines: 2 }).y + 4;
        ly = W.block({ text: 'Body: ' + fonts.body.label, x: COL_L.x, y: ly, w: COL_L.w, pt: 8, color: MUTED, maxLines: 1 }).y;
        if (st.fontSamples) ly = W.block({ text: BODY_SAMPLE, x: COL_L.x, y: ly, w: COL_L.w, pt: 10, sample: true, face: fonts.body.key, maxLines: 3 }).y;

        // -- top right: the palette --
        var ry = W.heading('Colors', COL_R, y);
        var sw = 34, tx = COL_R.x + sw + 10, tw = COL_R.w - sw - 10;
        list(brand && brand.palette).slice(0, 6).forEach(function (c) {
            var hex = hexOf(c);
            if (!hex) return;
            var top = ry;
            W.rect(COL_R.x, top, sw, sw, LINE);
            W.rect(COL_R.x + 0.75, top + 0.75, sw - 1.5, sw - 1.5, hex);
            var role = ROLE_LABEL[c.role] || '';
            var cy = W.block({ text: (str(c.name) || hex.toUpperCase()) + (role ? ' · ' + role : ''), x: tx, y: top, w: tw, pt: 9, bold: true, maxLines: 1 }).y;
            cy = W.block({ text: 'HEX ' + hex.toUpperCase(), x: tx, y: cy, w: tw, pt: 8, maxLines: 1 }).y;
            if (st.rgb) cy = W.block({ text: 'RGB ' + rgbOf(c, hex).join(', '), x: tx, y: cy, w: tw, pt: 8, maxLines: 1 }).y;
            if (str(c.print)) cy = W.block({ text: 'Print: ' + str(c.print), x: tx, y: cy, w: tw, pt: 8, maxLines: 1 }).y;
            ry = Math.max(top + sw, cy) + 6;
        });

        y = Math.max(ly, ry) + 4;
        W.rect(M, y, CW, 0.75, LINE);
        y += 12;

        // -- words: taglines, hashtags, accounts | the short About --
        var words = (brand && brand.words) || {};
        var wy = y;
        var has = { taglines: false, hashtags: false, accounts: false };
        var taglines = list(words.taglines).map(function (t) { return str(t && t.text); }).filter(Boolean).slice(0, st.taglines);
        if (taglines.length) {
            has.taglines = true;
            wy = W.heading('Taglines', COL_L, wy);
            taglines.forEach(function (t) { wy = W.block({ text: t, x: COL_L.x, y: wy, w: COL_L.w, pt: 10, maxLines: 2 }).y + 2; });
            wy += 6;
        }
        var req = core.hashtagLine(brand, { requiredOnly: true });
        var reqSet = {};
        req.split(' ').forEach(function (t) { if (t) reqSet[t.toLowerCase()] = 1; });
        var also = core.hashtagLine(brand).split(' ').filter(function (t) { return t && !reqSet[t.toLowerCase()]; }).join(' ');
        if ((req || also) && st.hashtags) {
            has.hashtags = true;
            wy = W.heading('Hashtags', COL_L, wy);
            if (req) wy = W.block({ text: 'Always use: ' + req, x: COL_L.x, y: wy, w: COL_L.w, pt: 9, maxLines: 3 }).y;
            if (also) wy = W.block({ text: 'Also: ' + also, x: COL_L.x, y: wy, w: COL_L.w, pt: 9, maxLines: 3 }).y;
            wy += 6;
        }
        var accounts = [];
        list(words.handles).forEach(function (h) {
            if (!h) return;
            var label = str(h.label) || str(h.platform);
            var v = h.platform === 'website' ? str(h.url) : (str(h.handle) ? '@' + str(h.handle) : str(h.url));
            if (v) accounts.push((label ? label + ': ' : '') + v);
        });
        if (str(words.website)) accounts.push('Website: ' + str(words.website));
        if (accounts.length && st.accounts) {
            has.accounts = true;
            wy = W.heading('Accounts', COL_L, wy);
            accounts.forEach(function (a) { wy = W.block({ text: a, x: COL_L.x, y: wy, w: COL_L.w, pt: 9, maxLines: 2 }).y; });
            wy += 6;
        }
        var ay = y;
        var aboutLines = 0;
        var about = core.aboutStack(brand, 'short')[0];
        if (about && st.about) {
            ay = W.heading(about.title, COL_R, ay);
            var a = W.block({ text: about.text, x: COL_R.x, y: ay, w: COL_R.w, pt: 9, maxLines: st.aboutLines });
            ay = a.y + 6;
            aboutLines = a.lines;
        }
        y = Math.max(wy, ay);

        // -- Do and Don't --
        var rules = ctx.rules.slice(0, st.rules);
        if (rules.length) {
            var colY = { 'do': y, dont: y };
            var cols = { 'do': COL_L, dont: COL_R };
            if (rules.some(function (r) { return r.kind === 'do'; })) colY['do'] = W.heading('Do', COL_L, y);
            if (rules.some(function (r) { return r.kind === 'dont'; })) colY.dont = W.heading('Don\'t', COL_R, y);
            rules.forEach(function (r) {
                var c = cols[r.kind];
                colY[r.kind] = W.block({ text: BULLET + r.text + (r.internal ? ' (internal)' : ''), x: c.x, y: colY[r.kind], w: c.w, pt: 9, maxLines: 3 }).y + 2;
            });
            y = Math.max(colY['do'], colY.dont) + 6;
        }

        // -- required lines | QR --
        // Required lines are never cut: each is set whole (no maxLines). The
        // narrow layout puts them in the left column with the QR on the
        // right; 'wide' runs them across the page with the QR in a narrow
        // column beside them; once the QR is gone they take the full width.
        // Only st.required of them are set (see layout: whole lines, last first).
        var ry2 = y, qy = y;
        var qr = ctx.hasQr && st.qr;
        var reqCol = !st.wide ? COL_L : (qr ? { x: M, w: CW - QR_COL - 10 } : { x: M, w: CW });
        var qrCol = !st.wide ? COL_R : { x: RIGHT - QR_COL, w: QR_COL };
        var allRequired = list(words.requiredLines).map(function (r) { return str(r && r.text); }).filter(Boolean);
        var required = allRequired.slice(0, st.required);
        if (required.length) {
            ry2 = W.heading('Words every post must carry', reqCol, ry2);
            required.forEach(function (t) { ry2 = W.block({ text: t, x: reqCol.x, y: ry2, w: reqCol.w, pt: 9 }).y + 2; });
        }
        if (qr) qy = qrBlock(W, brand, qrCol, qy);
        y = Math.max(ry2, qy);

        var bottom = M;
        W.ops.forEach(function (o) { bottom = Math.max(bottom, o.y + o.h); });
        return { ops: W.ops, bottom: bottom, aboutLines: aboutLines, has: has, required: allRequired.length, qr: qr, hasAbout: !!(about && st.about), hasUsage: usageShown };
    }

    // The QR and its caption at the top of col; -> the y under the caption.
    var QR_SIZE = 80, QR_COL = 100;
    function qrBlock(W, brand, col, y) {
        W.ops.push({ type: 'qr', x: col.x, y: y, w: QR_SIZE, h: QR_SIZE });
        var cap = brand && brand.public && brand.public.on ? 'Scan for our brand guide' : 'Scan to find us';
        return W.block({ text: cap, x: col.x, y: y + QR_SIZE + 2, w: col.w, pt: 8, color: MUTED, maxLines: 2 }).y;
    }

    function copyState(st) {
        var o = {};
        Object.keys(st).forEach(function (k) { o[k] = st[k]; });
        return o;
    }

    function footer(brand, measure) {
        var W = writer(measure);
        var names = scopeNames(brand);
        var fy = BOTTOM - lh(8);
        W.rect(M, fy - 6, CW, 0.75, LINE);
        var date = humanDate(brand && brand.updated);
        var right = date ? 'Updated ' + date : '';
        var rw = right ? Math.min(CW / 2, measure(right, 'open-sans', 8, false)) : 0;
        W.block({ text: names.full + ' brand guide', x: M, y: fy, w: CW - rw - 12, pt: 8, color: MUTED, maxLines: 1 });
        if (right) W.block({ text: right, x: M, y: fy, w: CW, pt: 8, color: MUTED, maxLines: 1, align: 'right' });
        return { ops: W.ops, top: fy - 6 };
    }

    function layout(brand, opts) {
        var o = opts || {};
        if (typeof o.measure !== 'function') throw new TypeError('ImpBrandSheet.layout needs a measure function');
        var ctx = { includeInternal: !!o.includeInternal, hasQr: !!o.hasQr, measure: o.measure, rules: sheetRules(brand, !!o.includeInternal) };
        var taglineCount = list(brand && brand.words && brand.words.taglines).filter(function (t) { return str(t && t.text); }).length;
        var st = { rules: ctx.rules.length, taglines: MAX_TAGLINES, rgb: true, aboutLines: Infinity, hashtags: true, accounts: true,
            wide: false, qr: true, about: true, usage: true, fontSamples: true, required: Infinity };
        var foot = footer(brand, o.measure);
        var limit = foot.top - 4;
        var dropped = [];
        var r;
        for (;;) {
            r = compose(brand, ctx, st);
            if (r.bottom <= limit) break;
            if (st.rules > 0) { dropped.push('rule:' + st.rules); st.rules--; continue; }
            if (st.taglines >= 3 && taglineCount >= 3) { dropped.push('tagline:3'); st.taglines = 2; continue; }
            if (st.rgb) { dropped.push('rgb'); st.rgb = false; continue; }
            // The About keeps at least one line, and a cut must lower the page
            // (a taller words column beside it gains nothing from it).
            if (r.aboutLines > 1) {
                var trial = copyState(st);
                trial.aboutLines = r.aboutLines - 1;
                if (compose(brand, ctx, trial).bottom < r.bottom) {
                    if (dropped.indexOf('about') < 0) dropped.push('about');
                    st = trial;
                    continue;
                }
            }
            if (r.has.hashtags) { dropped.push('hashtags'); st.hashtags = false; continue; }
            if (r.has.accounts) { dropped.push('accounts'); st.accounts = false; continue; }
            if (r.has.taglines) { dropped.push('taglines'); st.taglines = 0; continue; }
            if (!st.wide && r.required > 0) { dropped.push('wide'); st.wide = true; continue; }
            // Every optional item goes before a required line does: the QR,
            // the last About line, then the mark's usage note and the font
            // samples from the top block.
            if (r.qr) { dropped.push('qr'); st.qr = false; continue; }
            if (r.hasAbout) { dropped.push('about:none'); st.about = false; continue; }
            if (r.hasUsage) { dropped.push('usage'); st.usage = false; continue; }
            if (st.fontSamples) { dropped.push('font-samples'); st.fontSamples = false; continue; }
            // Then whole required lines, from the last: never part of one.
            var shown = Math.min(st.required, r.required);
            if (shown > 0) { dropped.push('required:' + shown); st.required = shown - 1; continue; }
            // Nothing left to drop: leave off whatever crosses the bottom.
            r.ops = r.ops.filter(function (op) { return op.y + op.h <= limit; });
            dropped.push('clip');
            break;
        }
        return { page: { w: PAGE_W, h: PAGE_H }, ops: r.ops.concat(foot.ops), dropped: dropped };
    }

    // ---- QR ----

    function qrRects(op, qr) {
        if (!op || !qr || !(qr.size > 0) || !Array.isArray(qr.rows) || !qr.rows.length) return [];
        var n = qr.size;
        var m = op.w / (n + 8);
        var x0 = op.x + 4 * m, y0 = op.y + 4 * m;
        var out = [];
        for (var r = 0; r < n && r < qr.rows.length; r++) {
            var row = String(qr.rows[r]);
            var c = 0;
            while (c < n) {
                if (row.charAt(c) !== '1') { c++; continue; }
                var s = c;
                while (c < n && row.charAt(c) === '1') c++;
                out.push({ x: x0 + s * m, y: y0 + r * m, w: (c - s) * m, h: m });
            }
        }
        return out;
    }

    // ---- the logo pack ----

    var VERSIONS = ['full', 'dark', 'mono'];
    var VERSION_LABEL = { full: 'full color', dark: 'for dark grounds', mono: 'one color' };

    function extOf(f) {
        var e = str(f && f.ext).toLowerCase();
        return e === 'jpeg' ? 'jpg' : (/^[a-z0-9]{2,4}$/.test(e) ? e : 'png');
    }

    function packManifest(brand, opts) {
        var o = opts || {};
        var core = BC();
        var names = scopeNames(brand);
        var used = {};
        function take(name) {
            var dot = name.lastIndexOf('.');
            var stem = dot > 0 ? name.slice(0, dot) : name, ext = dot > 0 ? name.slice(dot) : '';
            var n = name, k = 2;
            while (used[n]) n = stem + '-' + (k++) + ext;
            used[n] = 1;
            return n;
        }
        var bases = {};
        var out = [];
        var usage = [];
        if (o.includeInternal) usage.push(INTERNAL_HEADING, '');
        usage.push(names.full + ': how to use our logos', '');

        list(brand && brand.marks).forEach(function (mk) {
            if (!mk || !mk.versions || (mk.internal && !o.includeInternal)) return;
            var base = core.slug(mk.name), b = base, k = 2;
            while (bases[b]) b = base + '-' + (k++);
            bases[b] = 1;
            var files = [];
            VERSIONS.forEach(function (v) {
                var f = mk.versions[v];
                if (!f || !f.master) return;
                var name = take(b + '-' + v + '.' + extOf(f));
                out.push({ name: name, kind: 'file', url: f.master, markId: mk.id, version: v });
                files.push(name + ' (' + VERSION_LABEL[v] + ')');
            });
            var sqFile = core.downloadFile(mk);
            if (sqFile && sqFile.master) {
                var cut = !!(o.cuts && o.cuts[sqFile.master]);
                if (cut) {
                    var cutName = take(b + '-no-background.png');
                    out.push({ name: cutName, kind: 'cut', cut: true, url: sqFile.master, markId: mk.id });
                    files.push(cutName + ' (white background removed, for dark grounds)');
                }
                var sqName = take(b + '-square-1080.png');
                out.push({ name: sqName, kind: 'square', size: 1080, cut: cut, url: sqFile.master, markId: mk.id,
                    box: core.squareBox(+sqFile.w || 1, +sqFile.h || 1, +mk.clearSpace || 0, 1080) });
                files.push(sqName + ' (profile picture' + (cut || sqFile.transparent ? ', transparent ground)' : ')'));
            }
            if (!files.length) return;
            usage.push(str(mk.name) || b);
            var cs = Math.round((+mk.clearSpace || 0) * 100);
            if (cs > 0) usage.push('Leave empty space around the logo: ' + cs + '% of its height on every side.');
            var small = [];
            if (+mk.minIn > 0) small.push(mk.minIn + ' in in print');
            if (+mk.minPx > 0) small.push(mk.minPx + ' px on screen');
            if (small.length) usage.push('Smallest size: ' + small.join(', ') + '.');
            if (str(mk.blazon)) usage.push('Blazon: ' + str(mk.blazon));
            usage.push('Files: ' + files.join('; '));
            usage.push('');
        });

        var colors = [names.full + ' colors', ''];
        list(brand && brand.palette).forEach(function (c) {
            var hex = hexOf(c);
            if (!hex) return;
            var role = ROLE_LABEL[c.role] || '';
            colors.push((str(c.name) || hex.toUpperCase()) + (role ? ' (' + role.toLowerCase() + ')' : ''));
            colors.push('HEX ' + hex.toUpperCase());
            colors.push('RGB ' + rgbOf(c, hex).join(', '));
            if (str(c.print)) colors.push('Print match: ' + str(c.print));
            colors.push('');
        });

        var donts = list(brand && brand.voice && brand.voice.rules).filter(function (r) {
            return r && r.kind === 'dont' && !r.internal && str(r.text);
        });
        if (donts.length) {
            usage.push('Don\'t');
            donts.forEach(function (r) { usage.push('- ' + str(r.text)); });
            usage.push('');
        }

        out.push({ name: take('colors.txt'), kind: 'text', text: colors.join('\n') });
        out.push({ name: take('USAGE.txt'), kind: 'text', text: usage.join('\n') });
        return out;
    }

    return {
        PAGE: { w: PAGE_W, h: PAGE_H },
        MARGIN: M,
        MIN_PT: MIN_PT,
        INTERNAL_HEADING: INTERNAL_HEADING,
        layout: layout,
        qrRects: qrRects,
        packManifest: packManifest,
        humanDate: humanDate
    };
});
