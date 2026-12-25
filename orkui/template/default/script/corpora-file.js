/* Reads a Word file or a PDF into the corpora outline, in the browser: the file
   itself is never uploaded. No page access, so tests/js/corpora-file.test.js
   runs it in node.

     docx(bytes)  a .docx's paragraphs, with the numbers Word would show
     pdf(pages)   the same from positioned text, as pdf.js hands it over
     outline()    paragraphs into articles, sections and items
     read(file)   picks by content, and answers { blocks, warnings, title, counts }

   A paragraph is { runs, x, size, bold, center, head, wrap } where wrap means it
   may be the last line carrying on, plus what Word knew: label ('Article I.',
   'a)'), fmt, val, list, level. A table is { table: text }. */
(function (root, make) {
	if (typeof module === 'object' && module.exports) { module.exports = make(require('./corpora-outline.js')); } else { root.CorporaFile = make(root.Outline); }
})(typeof self === 'undefined' ? this : self, function (O) {
	'use strict';
	var BIGGEST = 40e6, UNPACKED = 80e6, PAGES = 500;

	/* -- text ---------------------------------------------------------------------- */
	function words(runs) { return runs.map(function (r) { return r.s; }).join(''); }
	/** One space between words, none at the ends, whatever run they fall in. */
	function tidy(runs) {
		var out = [], gap = true;
		runs.forEach(function (r) {
			var s = r.s.replace(/[\u00ad\u200b\ufeff]/g, '').replace(/[\s\u00a0]+/g, ' ');
			if (gap) { s = s.replace(/^ /, ''); }
			if (!s) { return; }
			gap = / $/.test(s);
			out.push({ s: s, b: !!r.b, i: !!r.i, href: r.href || '' });
		});
		while (out.length) {
			var last = out[out.length - 1];
			last.s = last.s.replace(/ $/, '');
			if (last.s) { break; }
			out.pop();
		}
		return out;
	}
	/** The runs without their first n characters. */
	function drop(runs, n) {
		var out = [];
		runs.forEach(function (r) {
			if (n >= r.s.length) { n -= r.s.length; return; }
			out.push(Object.assign({}, r, { s: r.s.slice(n) }));
			n = 0;
		});
		return tidy(out);
	}
	function text(runs) { return O.mark(runs, 0).replace(/\s+/g, ' ').trim(); }
	function titled(s) { return s.length > 0 && s.length <= 110 && !/[.;,]$/.test(s) && !/^(of|and|or|as|in|to|the following|subsection)\b/.test(s); }
	function most(list, weigh) {
		var n = {}, best = null;
		list.forEach(function (v) { n[v[0]] = (n[v[0]] || 0) + (weigh ? v[1] : 1); });
		Object.keys(n).forEach(function (k) { if (best === null || n[k] > n[best]) { best = k; } });
		return best === null ? 0 : +best;
	}
	function count(n, one, many) { return n + ' ' + (n === 1 ? one : many || one + 's'); }

	/* -- a .docx is a zip of XML ------------------------------------------------------- */
	function unzip(bytes) {
		var v = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength), end = bytes.length - 22, files = {};
		while (end >= 0 && v.getUint32(end, true) !== 0x06054b50) { end--; }
		if (end < 0) { throw new Error('This file is damaged. Open it in Word, save it again, and choose the new copy.'); }
		var at = v.getUint32(end + 16, true);
		for (var n = v.getUint16(end + 10, true); n > 0 && at + 46 <= bytes.length && v.getUint32(at, true) === 0x02014b50; n--) {
			var len = v.getUint16(at + 28, true);
			files[new TextDecoder().decode(bytes.subarray(at + 46, at + 46 + len))] = { how: v.getUint16(at + 10, true), size: v.getUint32(at + 20, true), at: v.getUint32(at + 42, true) };
			at += 46 + len + v.getUint16(at + 30, true) + v.getUint16(at + 32, true);
		}
		return {
			has: function (name) { return Object.prototype.hasOwnProperty.call(files, name); },
			text: async function (name) {
				var f = files[name], from = f.at + 30 + v.getUint16(f.at + 26, true) + v.getUint16(f.at + 28, true), data = bytes.subarray(from, from + f.size);
				if (f.how === 0) { return new TextDecoder().decode(data); }
				if (typeof DecompressionStream === 'undefined') { throw new Error('This browser is too old to open Word files. Update it, or paste the text instead.'); }
				var r = new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw')).getReader(), dec = new TextDecoder(), out = '', total = 0;
				for (var got = await r.read(); !got.done; got = await r.read()) {
					total += got.value.length;
					if (total > UNPACKED) { r.cancel(); throw new Error('That is too long to be one document.'); }
					out += dec.decode(got.value, { stream: true });
				}
				return out + dec.decode();
			}
		};
	}
	var ENTITY = { lt: '<', gt: '>', amp: '&', quot: '"', apos: "'" };
	function unescape(s) {
		return s.replace(/&(?:#x([\da-f]+)|#(\d+)|(\w+));/gi, function (m, hex, dec, name) {
			var c = hex ? parseInt(hex, 16) : +dec;
			return name ? ENTITY[name] || m : (c <= 0x10ffff ? String.fromCodePoint(c) : '');
		});
	}
	/** XML as { n: name, a: attributes, c: children }; text is a string among the children. */
	function xml(s) {
		var top = { n: '', a: {}, c: [] }, stack = [top], m;
		var re = /<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<!\[CDATA\[([\s\S]*?)\]\]>|<![^>]*>|<\/[^>]*>|<([^\s\/>]+)((?:[^>"']|"[^"]*"|'[^']*')*)>|([^<]+)/g;
		while ((m = re.exec(s))) {
			var open = stack[stack.length - 1];
			if (m[4] !== undefined || m[1] !== undefined) { open.c.push(m[4] !== undefined ? unescape(m[4]) : m[1]); continue; }
			if (m[2] === undefined) { if (m[0][1] === '/' && stack.length > 1) { stack.pop(); } continue; }
			var el = { n: m[2], a: {}, c: [] };
			m[3].replace(/([^\s=\/]+)\s*=\s*(?:"([^"]*)"|'([^']*)')/g, function (x, k, p, q) { el.a[k] = unescape(p === undefined ? q : p); });
			open.c.push(el);
			if (!/\/$/.test(m[3])) { stack.push(el); }
		}
		return top;
	}
	function kids(el, name) { return el ? el.c.filter(function (c) { return c.n === name; }) : []; }
	function kid(el, path) { return path.split('/').reduce(function (e, name) { return kids(e, name)[0]; }, el); }
	function val(el, path) { var e = kid(el, path); return e ? e.a['w:val'] : undefined; }
	function on(el, name) { var e = kid(el, name); return e ? !/^(0|false|off|none)$/.test(e.a['w:val'] || '') : undefined; }

	var STYLE = { lowerLetter: 'alpha', upperLetter: 'alpha', lowerRoman: 'roman', upperRoman: 'roman' };
	function shown(n, fmt) {
		if (fmt === 'decimalZero') { return n < 10 ? '0' + n : String(n); }
		var s = STYLE[fmt] === 'alpha' ? String.fromCharCode(97 + (n - 1) % 26).repeat(Math.ceil(n / 26)) : O.marker(n, STYLE[fmt] || 'num');
		return /^upper/.test(fmt) ? s.toUpperCase() : s;
	}
	/** Word keeps list numbers out of the text: this counts them the way it does. */
	function counter(numbering, styles) {
		var kinds = {}, lists = {}, at = {}, begun = {};
		kids(kid(numbering, 'w:numbering'), 'w:abstractNum').forEach(function (a) {
			var k = kinds[a.a['w:abstractNumId']] = { link: val(a, 'w:numStyleLink'), levels: {} };
			kids(a, 'w:lvl').forEach(function (l) { k.levels[l.a['w:ilvl']] = l; });
		});
		kids(kid(numbering, 'w:numbering'), 'w:num').forEach(function (n) {
			var o = lists[n.a['w:numId']] = { kind: val(n, 'w:abstractNumId'), start: {}, levels: {} };
			kids(n, 'w:lvlOverride').forEach(function (l) {
				var s = val(l, 'w:startOverride');
				if (s !== undefined) { o.start[l.a['w:ilvl']] = +s; }
				if (kid(l, 'w:lvl')) { o.levels[l.a['w:ilvl']] = kid(l, 'w:lvl'); }
			});
		});
		function kindOf(id) {
			var k = lists[id] && kinds[lists[id].kind], s = k && k.link && styles.get(k.link, 'w:pPr/w:numPr/w:numId');
			return s && lists[s] && s !== id ? lists[s].kind : (k ? lists[id].kind : null);
		}
		function level(id, l) { return lists[id].levels[l] || kinds[kindOf(id)].levels[l]; }
		return {
			has: function (id) { return kindOf(id) !== null; },
			/** The level a paragraph style is tied to. */
			tied: function (id, style) {
				var k = kinds[kindOf(id)];
				return Object.keys(k.levels).filter(function (l) { return val(k.levels[l], 'w:pStyle') === style; })[0] || '0';
			},
			next: function (id, l) {
				var kind = kindOf(id), def = level(id, l), n = at[kind] = at[kind] || {};
				if (!def) { return null; }
				var first = function (p) { var d = level(id, p); return lists[id].start[p] !== undefined ? lists[id].start[p] : +(val(d, 'w:start') || 1); };
				if (lists[id].start[l] !== undefined && !begun[id + ':' + l]) { delete n[l]; }
				begun[id + ':' + l] = true;
				n[l] = n[l] === undefined ? first(l) : n[l] + 1;
				Object.keys(n).forEach(function (p) { if (+p > +l) { delete n[p]; } });
				var fmt = val(def, 'w:numFmt') || 'decimal', plain = kid(def, 'w:isLgl');
				var label = fmt === 'none' ? '' : (val(def, 'w:lvlText') || '').replace(/%(\d)/g, function (m, d) {
					var p = String(d - 1), at = n[p] === undefined ? first(p) : n[p];
					return shown(at, plain && p !== l ? 'decimal' : val(level(id, p), 'w:numFmt') || 'decimal');
				});
				return { label: fmt === 'bullet' ? '•' : label.trim(), fmt: fmt, val: n[l], list: kind, level: +l, ind: kid(def, 'w:pPr/w:ind') };
			}
		};
	}

	async function docx(bytes) {
		var zip = unzip(bytes), main = 'word/document.xml', found = { images: 0, notes: 0, changes: 0, contents: 0 }, out = [], title = '';
		if (zip.has('_rels/.rels')) {
			kids(kid(xml(await zip.text('_rels/.rels')), 'Relationships'), 'Relationship').forEach(function (r) { if (/\/officeDocument$/.test(r.a.Type || '')) { main = r.a.Target.replace(/^\//, ''); } });
		}
		if (!zip.has(main) || !/\.xml$/.test(main)) { throw new Error('That is not a Word document. Choose a .docx or a PDF.'); }
		var part = async function (name) { var p = main.replace(/[^\/]*$/, '') + name; return zip.has(p) ? xml(await zip.text(p)) : null; };
		var sheet = kid(await part('styles.xml'), 'w:styles'), numbering = await part('numbering.xml'), rels = await part('_rels/' + main.replace(/^.*\//, '') + '.rels'), links = {};
		kids(kid(rels, 'Relationships'), 'Relationship').forEach(function (r) { if (r.a.TargetMode === 'External' && /^https?:/.test(r.a.Target)) { links[r.a.Id] = r.a.Target; } });
		var byId = {}, usual;
		kids(sheet, 'w:style').forEach(function (s) { byId[s.a['w:styleId']] = s; if (s.a['w:type'] === 'paragraph' && s.a['w:default'] === '1') { usual = s.a['w:styleId']; } });
		var styles = {
			/** The first style in the chain for which look() has an answer. */
			find: function (id, look) {
				for (var n = 0, s = byId[id]; s && n < 20; n++, s = byId[val(s, 'w:basedOn')]) { var r = look(s, s.a['w:styleId']); if (r !== undefined) { return r; } }
				return undefined;
			},
			get: function (id, path) { return styles.find(id, function (s) { return val(s, path); }); }
		};
		var counts = counter(numbering, styles);

		function runsOf(el, out, href, extra) {
			el.c.forEach(function (c) {
				if (c.n === 'w:del' || c.n === 'w:moveFrom') { found.changes++; return; }
				if (c.n === 'w:ins' || c.n === 'w:moveTo') { found.changes++; }
				if (c.n === 'w:hyperlink') { runsOf(c, out, links[c.a['r:id']] || '', extra); return; }
				if (c.n === 'w:sdt') { runsOf(kid(c, 'w:sdtContent') || { c: [] }, out, href, extra); return; }
				if (c.n !== 'w:r') { if (/^w:(ins|moveTo|smartTag|customXml|fldSimple|dir|bdo)$/.test(c.n || '')) { runsOf(c, out, href, extra); } return; }
				var p = kid(c, 'w:rPr'), style = val(p, 'w:rStyle');
				if (on(p, 'w:vanish')) { return; }
				var has = function (name) { var own = on(p, name); return own === undefined ? styles.find(style, function (s) { return on(kid(s, 'w:rPr'), name); }) : own; };
				var r = { b: has('w:b'), i: has('w:i'), href: href, size: +(val(p, 'w:sz') || styles.get(style, 'w:rPr/w:sz') || 0) / 2 };
				(function each(list) {
					list.forEach(function (t) {
						var s = null;
						if (t.n === 'w:t') { s = t.c.join(''); } else if (t.n === 'w:tab') { s = '\t'; } else if (t.n === 'w:br' || t.n === 'w:cr') { s = t.a['w:type'] === 'page' ? ' ' : '\n'; } else if (t.n === 'w:noBreakHyphen') { s = '-'; }
						else if (t.n === 'w:footnoteReference' || t.n === 'w:endnoteReference') { found.notes++; }
						else if (t.n === 'mc:AlternateContent') { each((kid(t, 'mc:Choice') || { c: [] }).c); }
						else if (t.n === 'w:drawing' || t.n === 'w:pict' || t.n === 'w:object') {
							var box = [];
							(function dig(e) { (e.c || []).forEach(function (k) { if (k.n === 'w:txbxContent') { box.push(k); } else { dig(k); } }); })(t);
							if (box.length) { box.forEach(function (b) { extra.push(b); }); } else { found.images++; }
						}
						if (s !== null) { out.push(Object.assign({ s: s }, r)); }
					});
				})(c.c);
			});
			return out;
		}
		var normal = +(val(sheet, 'w:docDefaults/w:rPrDefault/w:rPr/w:sz') || 20) / 2;
		function para(p, into) {
			var pr = kid(p, 'w:pPr'), id = val(pr, 'w:pStyle') || usual, name = (styles.get(id, 'w:name') || '').toLowerCase(), extra = [], runs = runsOf(p, [], '', extra);
			if (/^toc\b/.test(name)) { found.contents++; return; }
			var look = function (path) { var own = val(pr, path); return own === undefined ? styles.get(id, 'w:pPr/' + path) : own; };
			var num = look('w:numPr/w:numId'), n = null;
			if (num && num !== '0' && counts.has(num)) {
				var lvl = val(pr, 'w:numPr/w:ilvl') || (val(pr, 'w:numPr/w:numId') === undefined ? styles.find(id, function (s, sid) { return kid(s, 'w:pPr/w:numPr') ? val(s, 'w:pPr/w:numPr/w:ilvl') || counts.tied(num, sid) : undefined; }) : null) || '0';
				n = counts.next(num, lvl);
			}
			var side = function (e, names) { for (var k = 0; e && k < names.length; k++) { if (e.a['w:' + names[k]] !== undefined) { return +e.a['w:' + names[k]] / 20 || 0; } } return undefined; };
			var inds = [kid(pr, 'w:ind'), n && n.ind, styles.find(id, function (s) { return kid(s, 'w:pPr/w:ind'); })];
			var ind = function (names) { for (var k = 0; k < 3; k++) { var v = side(inds[k], names); if (v !== undefined) { return v; } } return 0; };
			var lead = /^[ \t]*/.exec(words(runs))[0], base = styles.get(id, 'w:rPr/w:sz') / 2 || normal, head = +(look('w:outlineLvl') || 9) + 1;
			var solid = function (key) { var own = styles.find(id, function (s) { return on(kid(s, 'w:rPr'), key); }); return runs.some(function (r) { return r.s.trim(); }) && runs.every(function (r) { return !r.s.trim() || (r.b === undefined ? own : r.b); }); };
			var o = {
				x: ind(['left', 'start']) + ind(['firstLine']) - ind(['hanging']) + (n ? 0 : lead.replace(/ /g, '').length * 36 + lead.replace(/\t/g, '').length * 3),
				size: most(runs.map(function (r) { return [r.size || base, r.s.length]; }), true) || base, bold: solid('w:b'), center: look('w:jc') === 'center',
				head: head <= 9 ? head : (/^heading (\d)/.exec(name) || [0, 0])[1] * 1
			};
			if (name === 'title' && !title) { title = words(tidy(runs)); o.cover = true; }
			// A line break inside a paragraph is often a list typed by hand.
			var line = [], first = true;
			var done = function () {
				var t = tidy(line);
				if (t.length) { into.push(Object.assign({}, o, { runs: t, wrap: !first }, first && n && n.label ? { label: n.label, fmt: n.fmt, val: n.val, list: n.list, level: n.level } : {})); first = false; }
				line = [];
			};
			runs.forEach(function (r) { r.s.split('\n').forEach(function (s, k) { if (k) { done(); } line.push(Object.assign({}, r, { s: s })); }); });
			done();
			extra.forEach(function (b) { blocks(b, into); });
		}
		function table(t, into) {
			var rows = [];
			(function each(el) {
				el.c.forEach(function (tr) {
					if (tr.n === 'w:sdt') { each(kid(tr, 'w:sdtContent') || { c: [] }); return; }
					if (tr.n === 'w:ins') { each(tr); return; }
					if (tr.n !== 'w:tr') { return; }
					var row = [];
					(function cells(el) {
						el.c.forEach(function (tc) {
							if (tc.n === 'w:sdt') { cells(kid(tc, 'w:sdtContent') || { c: [] }); return; }
							if (tc.n !== 'w:tc') { return; }
							var got = [], down = kid(tc, 'w:tcPr/w:vMerge');
							blocks(tc, got);
							row.push(down && down.a['w:val'] !== 'restart' ? [] : got);
							for (var n = +(val(tc, 'w:tcPr/w:gridSpan') || 1); n > 1 && n < 64; n--) { row.push([]); }
						});
					})(tr);
					rows.push(row);
				});
			})(t);
			// A box drawn with a one-cell table is just text.
			if (rows.length < 2 || rows.every(function (r) { return r.length < 2; })) { rows.forEach(function (r) { r.forEach(function (c) { c.forEach(function (p) { into.push(p); }); }); }); return; }
			var plain = rows.map(function (r) { return r.map(function (c) { return c.map(function (p) { return p.table ? O.table(p.table).rows.map(function (x) { return x.join(' '); }).join('; ') : (p.label && p.fmt !== 'bullet' ? p.label + ' ' : '') + text(p.runs); }).join(' '); }); })
				.filter(function (r) { return r.join(''); });
			if (plain.length) { into.push({ table: grid(plain) }); }
		}
		function blocks(el, into) {
			el.c.forEach(function (c) {
				if (c.n === 'w:p') { para(c, into); } else if (c.n === 'w:tbl') { table(c, into); } else if (c.n === 'w:sdt') {
					if (/table of contents/i.test(val(c, 'w:sdtPr/w:docPartObj/w:docPartGallery') || '')) { found.contents++; return; }
					blocks(kid(c, 'w:sdtContent') || { c: [] }, into);
				} else if (/^w:(ins|moveTo|customXml)$/.test(c.n || '')) { blocks(c, into); }
			});
		}
		blocks(kid(xml(await zip.text(main)), 'w:document/w:body') || { c: [] }, out);
		var warnings = [];
		if (found.changes) { warnings.push('The file has tracked changes that nobody accepted or rejected. It was read as if all were accepted.'); }
		if (found.notes) { warnings.push(count(found.notes, 'footnote was', 'footnotes were') + ' left out. Add any that are part of the rules.'); }
		if (found.images) { warnings.push(count(found.images, 'picture was', 'pictures were') + ' left out.'); }
		return { paras: out, warnings: warnings, contents: found.contents > 0, title: title };
	}
	function grid(rows) {
		var wide = Math.max.apply(null, rows.map(function (r) { return r.length; }));
		rows.forEach(function (r) { while (r.length < wide) { r.push(''); } });
		return O.tableText({ head: rows[0].map(O.plain), rows: rows.slice(1) });
	}

	/* -- a PDF is words at positions ------------------------------------------------------ */
	/** Items sharing a baseline, left to right, broken into cells where the space is wide. */
	function linesOf(items) {
		var lines = [];
		items.slice().sort(function (a, b) { return a.y - b.y || a.x - b.x; }).forEach(function (it) {
			var l = lines[lines.length - 1];
			if (l && Math.abs(it.y - l.y) < 0.45 * Math.max(it.size, l.size)) { l.items.push(it); if (it.size > l.size) { l.size = it.size; l.y = it.y; } } else { lines.push({ y: it.y, size: it.size, items: [it] }); }
		});
		return lines.map(function (l) {
			var cells = [], end = null;
			l.items.sort(function (a, b) { return a.x - b.x; }).forEach(function (it) {
				var gap = end === null ? 0 : it.x - end;
				if (end === null || gap > 0.9 * l.size) { cells.push({ x: it.x, runs: [] }); } else if (gap > 0.13 * l.size) { cells[cells.length - 1].runs.push({ s: ' ' }); }
				var c = cells[cells.length - 1];
				c.runs.push({ s: it.s, b: it.b, i: it.i, w: it.w });
				end = c.end = Math.max(end || 0, it.x + it.w);
			});
			var solid = l.items.every(function (it) { return it.b; });
			cells.forEach(function (c) { c.runs = tidy(c.runs); });
			return { x: cells[0].x, end: end, y: l.y, size: l.size, bold: solid, cells: cells.filter(function (c) { return c.runs.length; }) };
		}).filter(function (l) { return l.cells.length; });
	}
	function lineText(l) { return l.cells.map(function (c) { return words(c.runs); }).join(' '); }

	/** Two columns of prose, if a clear strip runs down the middle of the page. */
	function columns(page) {
		for (var g = 0.4; g <= 0.6; g += 0.02) {
			var at = g * page.w, left = [], right = [], over = [];
			page.items.forEach(function (it) { (it.x + it.w < at - 3 ? left : (it.x > at + 3 ? right : over)).push(it); });
			if (over.length > page.items.length * 0.08 || !left.length || !right.length) { continue; }
			var a = linesOf(left), b = linesOf(right);
			var full = function (lines, edge) { return lines.filter(function (l) { return l.end > edge; }).length > lines.length * 0.4; };
			if (a.length < 12 || b.length < 12 || !full(a, at - 0.1 * page.w) || !full(b, Math.max.apply(null, b.map(function (l) { return l.end; })) - 0.1 * page.w)) { continue; }
			// What crosses the strip splits the page: columns above it are read before columns below.
			var out = [], cuts = linesOf(over).map(function (l) { return l.y; }).concat([Infinity]), from = -Infinity;
			cuts.forEach(function (y) {
				[left, right].forEach(function (side) { var part = side.filter(function (it) { return it.y > from && it.y < y - 1; }); if (part.length) { out.push(linesOf(part)); } });
				var line = page.items.filter(function (it) { return Math.abs(it.y - y) <= 1; });
				if (line.length) { out.push(linesOf(line)); }
				from = y + 1;
			});
			return out;
		}
		return [linesOf(page.items)];
	}

	function pdf(pages) {
		var cols = [], warnings = [], seen = {}, cut = {};
		pages.forEach(function (p, at) { columns(p).forEach(function (lines) { cols.push({ page: at, w: p.w, h: p.h, lines: lines }); }); });

		var all = [].concat.apply([], cols.map(function (c) { return c.lines; }));
		var body = most(all.map(function (l) { return [Math.round(l.size * 2) / 2, lineText(l).length]; }), true) || 11;
		// What sits at the top or bottom of page after page is not part of the text.
		var edge = function (l, c) { return l.y < c.h * 0.12 || l.y > c.h * 0.88; };
		var same = function (l, dy) {
			var at = '@' + Math.round((l.y + (dy || 0)) / 6), t = lineText(l).replace(/\d+/g, '#').toLowerCase();
			// In small print the place alone tells: a running foot may name the section it is under.
			return [t + at].concat(l.size < body * 0.93 ? ['small' + at] : []);
		};
		cols.forEach(function (c) { c.lines.forEach(function (l) { if (edge(l, c)) { same(l).forEach(function (k) { (seen[k] = seen[k] || {})[c.page] = 1; }); } }); });
		cols.forEach(function (c) {
			c.lines = c.lines.filter(function (l) {
				if (!edge(l, c)) { return true; }
				var t = lineText(l), near = same(l).concat(same(l, 6), same(l, -6));
				if (/^\W*(page\s*)?(\d{1,4}|[ivxl]{1,6})(\s*(of|\/)\s*\d{1,4})?\W*$/i.test(t) && !/^(\(|.*[).]$)/.test(t)) { return false; }
				if (Math.max.apply(null, near.map(function (k) { return Object.keys(seen[k] || {}).length; })) < Math.max(Math.min(3, pages.length), 2, pages.length * 0.25)) { return true; }
				if (Object.keys(seen[near[0]] || {}).length > 1) { cut[t.replace(/\d+/g, '#')] = t; }
				return false;
			});
		});
		Object.keys(cut).slice(0, 3).forEach(function (k) { warnings.push('Left out "' + cut[k] + '", which repeats at the edge of the pages.'); });

		var steps = [];
		cols.forEach(function (c) { c.lines.forEach(function (l, i) { var d = i ? l.y - c.lines[i - 1].y : 0; if (d > 0 && Math.abs(l.size - body) < 1 && d < body * 2.5) { steps.push([Math.round(d * 2) / 2]); } }); });
		var pitch = most(steps) || body * 1.2, out = [], prev = null, tables = 0;
		cols.forEach(function (c) {
			var ends = c.lines.filter(function (l) { return Math.abs(l.size - body) < 1; }).map(function (l) { return l.end; }).sort(function (a, b) { return b - a; }), right = ends[Math.floor(ends.length * 0.03)] || 0, left = Math.min.apply(null, c.lines.map(function (l) { return l.x; }).concat([c.w]));
			for (var i = 0; i < c.lines.length; i++) {
				var t = tableAt(c.lines, i, pitch);
				if (t) {
					var last = out[out.length - 1];
					if (last && last.rows && i === 0 && last.rows[0].length === t.rows[0].length) {
						last.rows = last.rows.concat(t.rows.slice(last.rows[0].join() === t.rows[0].join() ? 1 : 0));
					} else { out.push({ rows: t.rows }); tables++; }
					i = t.next - 1;
					prev = null;
					continue;
				}
				var l = c.lines[i], runs = [];
				l.cells.forEach(function (x) { runs.push({ s: ' ' }); runs = runs.concat(x.runs); });
				runs = tidy(runs);
				var said = words(runs), mid = (l.x + l.end) / 2;
				var marked = RE.mark.test(said) || RE.path.test(said);
				var p = { runs: runs, x: l.x, size: Math.round(l.size * 2) / 2, bold: l.bold, center: l.x > left + 20 && Math.abs(mid - (left + right) / 2) < 12 && l.end < right - 20, head: 0, wrap: false, guess: true };
				if (prev && Math.abs(prev.size - l.size) < 0.7) {
					var word = /^\S*/.exec(said)[0], slack = prev.right - prev.end, room = l.size * 0.3 + 1.25 * (l.end - l.x) * word.length / Math.max(1, said.length) < slack;
					var turned = prev.col !== c, near = turned || l.y - prev.y < pitch * 1.3 * Math.max(1, l.size / body);
					var big = l.size > body * 1.1 && near && !turned && (p.center === prev.center) && prev.bold === l.bold;
					if (leader(prev.said)) { p.wrap = false; prev = null; }
					var open = prev && !/[.:;?!]["”)]?$/.test(prev.said);
					// A line carries on if the next word had no room above, or if the sentence plainly has not ended.
					p.wrap = !!prev && (big || (near && ((!room && (!turned || open || /^[a-z(]/.test(said))) || (!marked && (/^[a-z]/.test(said) || (open && slack < (right - left) * 0.2))))));
				}
				prev = { end: l.end, y: l.y, size: l.size, right: right, col: c, said: said, center: p.center, bold: l.bold };
				out.push(p);
			}
		});
		out = out.map(function (p) { return p.rows ? { table: grid(p.rows) } : p; });
		if (tables) { warnings.push(count(tables, 'table was', 'tables were') + ' worked out from where the words sit on the page. Compare ' + (tables === 1 ? 'it' : 'them') + ' with the PDF.'); }
		return { paras: out, warnings: warnings, contents: false, title: '' };
	}

	/** Rows whose words line up in columns, from line i: { rows, next } or null. */
	function tableAt(lines, i, pitch) {
		var listed = function (l) { return l.cells.length === 2 && /^(\(?\w{1,4}[.)]|[•●○▪■◦‣·o–—-]|[\uf000-\uf0ff])$/.test(words(l.cells[0].runs)) || leader(lineText(l)); };
		if (lines[i].cells.length < 2 || listed(lines[i])) { return null; }
		var cols = [], took = [];
		/** Which column each cell falls in, or null when one spans two. */
		var fit = function (l) {
			var at = [], fresh = cols.map(function (c) { return { x: c.x, end: c.end }; });
			for (var k = 0; k < l.cells.length; k++) {
				var c = l.cells[k], hits = fresh.filter(function (f) { return c.x < f.end && c.end > f.x; });
				if (hits.length > 1 || at.indexOf(hits[0]) >= 0 && hits[0]) { return null; }
				if (hits[0]) { hits[0].x = Math.min(hits[0].x, c.x); hits[0].end = Math.max(hits[0].end, c.end); at.push(hits[0]); } else { var n = { x: c.x, end: c.end }; fresh.push(n); at.push(n); }
			}
			if (cols.length && fresh.length > cols.length && took.length > 2) { return null; }
			cols = fresh;
			return at;
		};
		for (var j = i; j < lines.length; j++) {
			var l = lines[j], gap = j > i ? l.y - lines[j - 1].y : 0;
			if (listed(l) || gap > pitch * 3) { break; }
			var first = Math.min.apply(null, cols.map(function (c) { return c.x; }).concat([Infinity]));
			var more = lines.slice(j + 1, j + 4).some(function (n, k) { return n.cells.length > 1 && !listed(n) && n.y - l.y < pitch * 1.15 * (k + 1); });
			if (l.cells.length < 2 && (l.x < first + 6 && !(gap <= pitch * 1.15 && more))) { break; }
			if (l.cells.length < 2 && l.end - l.x > 0.7 * (Math.max.apply(null, cols.map(function (c) { return c.end; })) - first)) { break; }
			if (!fit(l)) { break; }
			took.push({ l: l, gap: gap });
		}
		if (took.filter(function (t) { return t.l.cells.length > 1; }).length < 2) { return null; }
		cols.sort(function (a, b) { return a.x - b.x; });
		var gaps = took.slice(1).map(function (t) { return t.gap; }), tight = Math.min.apply(null, gaps), rows = [];
		// Lines without a first cell, or with nothing else, carry on the row above: their spacing is what a wrapped row looks like.
		var sure = took.filter(function (t, n) { return n && (t.l.cells.length < 2 || t.l.cells[0].x > cols[0].end); }).map(function (t) { return t.gap; });
		tight = sure.length ? Math.min.apply(null, sure) * 1.02 : (Math.max.apply(null, gaps) > tight * 1.25 && tight <= pitch * 1.05 ? tight * 1.1 : 0);
		took.forEach(function (t, n) {
			var row = cols.map(function () { return ''; });
			t.l.cells.forEach(function (c) { cols.forEach(function (k, at) { if (c.x < k.end && c.end > k.x) { row[at] = text(c.runs); } }); });
			if (n && (row[0] === '' || t.gap <= tight)) {
				var last = rows[rows.length - 1];
				row.forEach(function (s, at) { last[at] = (last[at] + ' ' + s).trim(); });
			} else { rows.push(row); }
		});
		return rows.length > 1 && cols.length > 1 ? { rows: rows, next: i + took.length } : null;
	}

	/* -- what a line announces --------------------------------------------------------------- */
	var NUMBER = ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen', 'twenty'];
	var SEP = '\\s*(?:[:.)–—-]+\\s*|$|\\s(?=\\S))', N = '([IVXLC]+|\\d{1,3}|' + NUMBER.join('|') + ')';
	var RE = {
		article: new RegExp('^(article|art\\.)\\s+' + N + SEP, 'i'),
		part: new RegExp('^(chapter|title|part|book)\\s+' + N + SEP, 'i'),
		section: new RegExp('^(section|sec\\.|§+)\\s*(?:(?:[IVXLC]+|\\d{1,3})\\.)*([IVXLC]+|\\d{1,3}|[A-Z])' + SEP, 'i'),
		appendix: /^(appendix|exhibit|addendum|annex)\s+([A-Z]\d{0,2}|\d{1,2}|[IVX]+)\s*(?:[:.)–—-]+\s*|$|\s(?=\S))/i,
		path: /^((?:[IVXLC]+|\d{1,3})(?:\.(?:\d{1,3}|[a-z]{1,4}))+)[.):]?(?=\s|$)\s*(?:[–—]\s*)?/,
		mark: /^\(?(\d{1,3}|[a-z]{1,2}|[A-Z]{1,2}|[ivxl]{2,6}|[IVXL]{2,6})[.)](?=\s|$|["“(]?[A-Z]|(?<=[a-z][.)])\d)\s*(?:[–—]\s*)?/,
		bullet: /^([•●○▪■◦‣∙·*]|[\uf000-\uf0ff]|[–—-]|o)\s+/
	};
	function amount(s) {
		var w = NUMBER.indexOf(s.toLowerCase());
		return /^\d+$/.test(s) ? +s : (w >= 0 ? w + 1 : O.value(s, 'roman'));
	}
	/** The ways a marker can be read: 'i' is the ninth letter and roman one. */
	function readings(m) {
		if (/^\d+$/.test(m)) { return [{ style: 'num', val: +m, up: false }]; }
		var up = m !== m.toLowerCase(), low = m.toLowerCase(), out = [], doubled = /^([a-z])\1$/.test(low);
		if (low.length === 1 || /^a[a-z]$/.test(low) || doubled) { out.push({ style: 'alpha', val: low.length === 1 ? O.value(low, 'alpha') : (doubled ? 26 + O.value(low[0], 'alpha') : O.value(low, 'alpha')), up: up }); }
		if (O.value(low, 'roman') && /^[ivxl]+$/.test(low)) { out.push({ style: 'roman', val: O.value(low, 'roman'), up: up }); }
		return out;
	}
	var CONTENTS = /^(table of )?contents:?$/i;
	function leader(s) { return /(\.{4,}|…{2,}|(\s\.){3,}|_{4,})\s*(\d{1,4}|[ivxl]+)?$/i.test(s); }

	/** { kind, val, said, reads, parts, rest } where rest is the runs after the marker; null for plain text. */
	function announce(p) {
		var own = words(p.runs), lab = p.label ? (/^\w+$/.test(p.label) ? p.label + '.' : p.label) + ' ' : '', s = lab + own, m;
		if (p.fmt === 'bullet') { return { kind: 'bullet', rest: p.runs }; }
		var got = function (kind, o) { return Object.assign({ kind: kind, said: m[0].replace(/[\s:.)–—-]+$/, ''), rest: drop(p.runs, Math.max(0, m[0].length - lab.length)) }, o); };
		/** A reference that happens to open a line is not a heading. */
		var opens = function () {
			var after = s.slice(m[0].length);
			return p.label || p.head || !after || /[:.)–—-]\s*$/.test(m[0]) && !/^[a-z]/.test(after) || (titled(after) && !/^[a-z(,]/.test(after));
		};
		if ((m = RE.article.exec(s)) && amount(m[2]) && opens()) { return got('article', { val: amount(m[2]), roman: /^[ivxlc]+$/i.test(m[2]) }); }
		if ((m = RE.section.exec(s)) && opens()) { return got('section', { val: amount(m[2]) || O.value(m[2], 'alpha'), letter: !amount(m[2]) }); }
		if ((m = RE.appendix.exec(s)) && titled(s) && (p.head || p.bold || p.center || p.label || /[:.–—-]\s*$/.test(m[0]) || m[0] === s)) { return got('appendix', { name: m[1][0].toUpperCase() + m[1].slice(1).toLowerCase() + ' ' + m[2].toUpperCase() }); }
		if ((m = RE.part.exec(s)) && amount(m[2]) && titled(s) && opens()) { return got('part', { val: amount(m[2]) }); }
		if ((m = RE.path.exec(s))) { return got('path', { parts: m[1].split('.') }); }
		if ((m = RE.mark.exec(s))) {
			var reads = readings(m[1]);
			if (p.label && p.fmt) { reads = [{ style: STYLE[p.fmt] || 'num', val: p.val, up: /^upper/.test(p.fmt) }]; }
			return reads.length ? got('mark', { reads: reads, mark: m[1] }) : null;
		}
		if (!p.wrap && (m = RE.bullet.exec(s))) { return got('bullet', {}); }
		return null;
	}

	/* -- paragraphs into an outline --------------------------------------------------------------- */
	/** Titles set apart only by how they look get the level their size and weight suggest. */
	function guessHeads(paras) {
		var body = most(paras.map(function (p) { return p.table ? [0, 0] : [p.size, words(p.runs).length]; }), true);
		var looks = paras.map(function (p) {
			if (p.table || p.wrap || p.cover) { return 0; }
			var s = words(p.runs), plain = p.said && (p.said.kind === 'mark' || p.said.kind === 'bullet');
			if (!titled(s.replace(/[.:]$/, '')) || s.length < 3) { return 0; }
			return p.size > body * 1.08 ? p.size : (!plain && s.length <= 80 && (p.bold || (p.center && s === s.toUpperCase() && /[A-Z]{3}/.test(s))) ? 0.1 : 0);
		});
		var sizes = looks.filter(function (v, i) { return v && looks.indexOf(v) === i; }).sort(function (a, b) { return b - a; });
		paras.forEach(function (p, i) { if (looks[i]) { p.head = sizes.indexOf(looks[i]) + 1; p.large = looks[i] > 1; } });
	}

	/** Takes out a contents page: lines with leaders, or a run of titles that all come again later. */
	function withoutContents(paras) {
		var key = function (p) { return p.table ? '' : ((p.label || '') + words(p.runs)).toLowerCase().replace(/[^a-z0-9]+/g, ''); };
		var bare = paras.map(function (p) { return p.table ? '' : words(p.runs); }), keys = paras.map(key), where = {}, gone = {}, run = [], miss = 0, seen = -1;
		keys.forEach(function (k, i) { (where[k] = where[k] || []).push(i); });
		/** Where this title comes next, after the one before it did. */
		var again = function (i) {
			var k = keys[i], short = k.replace(/\d+$/, ''), from = Math.max(seen, i + 2);
			if (k.length < 4 || !titled(bare[i]) || paras[i].wrap) { return -1; }
			var at = (where[k] || []).concat(short.length > 3 && short !== k ? where[short] || [] : []).filter(function (j) { return j > from; });
			return at.length ? Math.min.apply(null, at) : -1;
		};
		var close = function () {
			var end = run[run.length - 1], kept = run.filter(function (j) { var a = announce(paras[j]); return leader(bare[j]) || /\s\d+$/.test(bare[j]) || (a && a.kind !== 'bullet'); }).length;
			var ok = run.length >= 4 && (run.first === undefined || run.first > end) && (kept > run.length / 2 || (run[0] > 0 && CONTENTS.test(bare[run[0] - 1])));
			if (ok) { for (var j = run[0]; j <= end; j++) { gone[j] = 1; } }
			run = [];
			miss = 0;
			seen = -1;
			return ok;
		};
		for (var i = 0; i < paras.length; i++) {
			var led = leader(bare[i]), next = led ? seen : again(i);
			if (led || next >= 0) {
				if (!led && run.first === undefined) { run.first = next; }
				run.push(i);
				seen = next;
				miss = 0;
				if (run.first !== undefined && run.first <= i + 1) { break; }
			} else if (run.length && (paras[i].table || bare[i].length > 90 || (miss += paras[i].wrap || /[.;]$/.test(bare[i]) ? 2 : 1) > 2) && close()) { break; }
		}
		close();
		paras.forEach(function (p, i) { if (leader(bare[i]) && bare[i].length < 200) { gone[i] = 1; } });
		var any = Object.keys(gone).length > 0;
		paras.forEach(function (p, i) { if (CONTENTS.test(bare[i])) { gone[i] = 1; } });
		var out = paras.filter(function (p, i) { return !gone[i]; });
		return { paras: out, any: any };
	}

	function outline(doc, name) {
		var clean = withoutContents(doc.paras), paras = clean.paras, warnings = doc.warnings.slice(), blocks = [], front = [], gaps = [], notes = [];
		var bullets = 0, capitals = 0, long = 0, contents = clean.any || doc.contents;
		var texts = paras.filter(function (p) { return !p.table; });
		texts.forEach(function (p) { p.said = announce(p); });
		var styled = texts.some(function (p) { return p.head; });
		if (!styled) { guessHeads(paras); texts.forEach(function (p) { p.said = announce(p); }); }

		/* What the document calls its largest parts. */
		var said = function (kind) { return texts.filter(function (p) { return p.said && p.said.kind === kind && !p.wrap; }); };
		var family = function (style, up) { return texts.filter(function (p) { return p.said && p.said.kind === 'mark' && !p.wrap && titled(words(p.said.rest)) && words(p.said.rest).length < 80 && p.said.reads.some(function (r) { return r.style === style && r.up === up; }); }); };
		var counts = {}, scheme, top = 0, topX = 0;
		texts.forEach(function (p) { if (p.head) { counts[p.head] = (counts[p.head] || 0) + 1; } });
		var levels = Object.keys(counts).map(Number).sort(function (a, b) { return a - b; });
		var climbs = function (list, style, up) { var n = 0; list.forEach(function (p) { p.said.reads.forEach(function (r) { if (r.style === style && r.up === up && r.val === n + 1) { n++; } }); }); return n; };
		var romans = family('roman', true), numbers = family('num', false), letters = family('alpha', true), many = levels.filter(function (l) { return counts[l] > 1; });
		if (said('article').length) { scheme = 'article'; top = Math.min.apply(null, said('article').map(function (p) { return p.head || 99; })); }
		else if (said('part').length > 1) { scheme = 'part'; top = Math.min.apply(null, said('part').map(function (p) { return p.head || 99; })); }
		else if (climbs(romans, 'roman', true) > 1) { scheme = 'roman'; topX = romans[0].x; }
		else if (many.length && (styled || many[0] < levels[levels.length - 1] || climbs(numbers, 'num', false) < 2)) { scheme = 'head'; top = many[0]; }
		else if (climbs(numbers, 'num', false) > 1 && (said('path').length > 1 || letters.length)) { scheme = 'num'; topX = numbers[0].x; }
		else if (climbs(letters, 'alpha', true) > 1) { scheme = 'upper'; topX = letters[0].x; }
		else { scheme = 'none'; }
		var sections = said('section').length > 0;
		var flat = texts.filter(function (p) { return p.said && p.said.kind === 'mark'; }).every(function (p, i, a) { return Math.abs(p.x - a[0].x) < 3; });

		var art = null, sec = null, stack = [], last = null, held = null, inset = null; // inset: where the open item's wrapped lines sit
		function push(o) { inset = null; last = O.block(o); blocks.push(last); return last; }
		function article(title, val, label) {
			var want = art ? art.val + 1 : 1;
			art = { val: label ? (art ? art.val : 0) : val || want };
			sec = null;
			stack = [];
			held = null;
			push({ kind: 'article', depth: 0, text: title, label: label || '', num: !label && val && val !== want ? val : 0 });
		}
		function section(title, val) {
			var want = sec ? sec.val + 1 : 1;
			sec = { val: val || want };
			stack = [];
			push({ kind: 'section', depth: 1, text: title, num: val && val !== want ? val : 0 });
			// 'Section 1. Dues. Every member pays.' is a title and its text.
			var m = /^(.{2,70}?)[.:]\s+(\S.{20,})$/.exec(O.plain(title));
			if (m && title.length > 80 && O.plain(title) === title) { last.text = m[1]; push({ kind: 'para', depth: 2, text: m[2] }); } else if (title.length > 110) { long++; }
		}
		function loose(kind, s, depth) { push({ kind: kind, depth: depth === undefined ? (stack.length ? stack.length + 2 : (sec ? 2 : 1)) : depth, text: s }); }
		function plainTitle(runs) { return words(runs).replace(/\s*[:.]$/, ''); }
		function join(p) {
			var s = text(p.runs), was = last.text;
			inset = p.x;
			if (/[a-z]-$/.test(was) && /^[a-z]/.test(s)) {
				// A word broken at the end of a line, unless it is written with a hyphen elsewhere.
				var a = /([A-Za-z]+)-$/.exec(was)[1], b = /^[a-z]+/.exec(s)[0], has = function (w) { return new RegExp('\\b' + w + '\\b', 'i').test(vocabulary); };
				last.text = (has(a + '-' + b) || !has(a + b) ? was : was.slice(0, -1)) + s;
				return;
			}
			last.text = (/\w-$/.test(was) && /^\w/.test(s) ? was + s : was + ' ' + s).trim();
			// Bold that runs over a line break is one stretch of bold.
			last.text = last.text.replace(/(\S)\*\* \*\*(?=\S)/g, '$1 ');
		}
		var vocabulary = texts.map(function (p) { return words(p.runs); }).join('\n');

		/** Whether the marker after this one turns up before the list could have ended. */
		function follows(at, style, up, n) {
			for (var k = at + 1; k < paras.length && k < at + 60; k++) {
				var a = paras[k].said;
				if (a && /^(article|section|appendix)$/.test(a.kind)) { return false; }
				if (a && a.kind === 'mark' && a.reads.some(function (r) { return r.style === style && r.up === up && r.val === n; })) { return true; }
			}
			return false;
		}
		/** Finds the open list a marker carries on, or starts one. False when it is not a marker after all. */
		function item(p, at) {
			var a = p.said, reads = a.reads, best = null, i, gap = false;
			if (reads.length > 1 && /^i$/i.test(a.mark)) {
				var roman = reads.filter(function (r) { return r.style === 'roman'; });
				if (follows(at, 'roman', roman[0].up, 2) && !follows(at, 'alpha', roman[0].up, 10)) { reads = roman; }
			}
			var near = function (e) { return Math.abs(e.x - p.x); };
			var open = function (test) {
				best = null;
				for (i = stack.length - 1; i >= 0; i--) {
					reads.forEach(function (r) { if (stack[i].style === r.style && stack[i].up === r.up && test(stack[i], r) && (!best || near(stack[i]) < near(stack[best.i]) - 3)) { best = { i: i, r: r }; } });
				}
				return best;
			};
			if (p.list !== undefined) {
				// Word says which list, and how deep in it.
				for (i = stack.length - 1; i >= 0 && !best; i--) { if (stack[i].list === p.list && stack[i].level === p.level) { best = { i: i, r: reads[0] }; } }
				if (!best) {
					for (i = stack.length - 1; i >= 0 && stack[i].list !== p.list; i--) { /* the deepest of its own list */ }
					if (i >= 0) {
						while (i > 0 && stack[i].list === p.list && stack[i].level > p.level) { i--; }
						stack = stack.slice(0, stack[i].list === p.list && stack[i].level > p.level ? i : i + 1);
						return start(p, reads[0], reads[0].val > 1);
					}
				}
			}
			if (!best) { open(function (e, r) { return e.val + 1 === r.val && (!p.wrap || near(e) < 7); }); }
			if (!best) {
				var one = reads.filter(function (r) { return r.val === 1; })[0];
				if (one && (!p.wrap || (last && /:$/.test(last.text)) || (inset !== null && p.x > inset + 6) || follows(at, one.style, one.up, 2))) {
					while (stack.length && !flat && stack[stack.length - 1].x > p.x + 6) { stack.pop(); }
					var top = stack[stack.length - 1];
					if (top && top.style === one.style && top.up === one.up && near(top) < 4) { best = { i: stack.length - 1, r: one }; } else { return start(p, one, false); }
				}
			}
			if (!best && open(function (e, r) { return r.val > e.val && (near(e) < 5 || (!p.wrap && r.val - e.val < 4)); })) { gap = true; }
			if (!best) { open(function (e, r) { return !p.wrap && r.val <= e.val && near(e) < 5; }); }
			if (!best) {
				if (p.wrap || (stack.length && p.x <= stack[stack.length - 1].x + 3)) { return false; }
				return start(p, reads[0], reads[0].val > 1);
			}
			var e = stack[best.i], want = e.val + 1;
			stack = stack.slice(0, best.i + 1);
			e.val = best.r.val;
			e.x = p.x;
			return add(p, e, want, gap);
		}
		function start(p, r, gap) {
			stack.push({ style: r.style, up: r.up, val: r.val, x: p.x, list: p.list, level: p.level });
			return add(p, stack[stack.length - 1], 1, gap);
		}
		function add(p, e, want, gap) {
			push({ kind: 'item', depth: stack.length + 1, style: e.style, num: e.val === want ? 0 : e.val, text: text(p.said.rest) });
			if (e.up) { capitals++; }
			if (gap) { gaps.push(last); }
			return true;
		}
		function bullet(p) {
			for (var i = stack.length - 1; i >= 0; i--) {
				if (stack[i].dot && (p.list !== undefined && stack[i].list === p.list ? stack[i].level === p.level : Math.abs(stack[i].x - p.x) < 5)) { break; }
			}
			bullets++;
			if (i >= 0) { stack = stack.slice(0, i + 1); stack[i].val++; return add(p, stack[i], stack[i].val, false); }
			while (stack.length && !flat && stack[stack.length - 1].x > p.x + 6) { stack.pop(); }
			start(p, { style: ['num', 'alpha', 'roman'][stack.length % 3], up: false, val: 1 }, false);
			stack[stack.length - 1].dot = true;
		}
		/** 'II.2.6.a' or '1.1': the whole way down, printed in front. */
		function path(p) {
			var parts = p.said.parts, num = function (s) { return amount(s); };
			if (art && num(parts[0]) === art.val && !(sec && scheme === 'article' && sections && num(parts[0]) === sec.val && /^\d/.test(parts[0]))) {
				parts = parts.slice(1);
				if (parts.length === 1 && !stack.length && !sections && (p.head || titled(words(p.said.rest)))) { section(plainTitle(p.said.rest), num(parts[0])); return true; }
				if (sec && num(parts[0]) === sec.val && parts.length > 1) { parts = parts.slice(1); }
			} else if (sec && num(parts[0]) === sec.val) { parts = parts.slice(1); } else if (!(stack[0] && stack[0].val === num(parts[0])) && p.list === undefined) { return false; }
			var was = stack;
			stack = parts.map(function (s, k) {
				var r = readings(s), keep = was[k] && r.filter(function (o) { return o.style === was[k].style; })[0];
				r = keep || (k % 3 === 2 && r[1]) || r[0];
				return r && { style: r.style, up: r.up, val: r.val, x: was[k] && k < parts.length - 1 ? was[k].x : p.x, list: p.list, level: p.level };
			});
			if (!stack.length || stack.some(function (e) { return !e; })) { stack = was; return false; }
			var k = stack.length - 1, same = was.length > k && was.slice(0, k).every(function (e, n) { return e.val === stack[n].val; }), want = same ? was[k].val + 1 : 1;
			if (p.wrap && stack[k].val !== want) { stack = was; return false; }
			return add(p, stack[k], want, stack[k].val > want);
		}

		if (scheme === 'none') { article(doc.title || name || 'Rules', 0); }
		paras.forEach(function (p, at) {
			if (p.table) { if (art) { loose('table', p.table); } else { front.push('a table'); } return; }
			var a = p.said, s = words(p.runs), title = a ? plainTitle(a.rest) : s, kind = a ? a.kind : '';

			// 'ARTICLE I' on one line and its title on the next.
			if (last && (last.kind === 'article' || last.kind === 'section') && !last.text && !last.label && !a && s.length <= 110) { last.text = plainTitle(p.runs); return; }

			if (kind === scheme && (kind === 'article' || kind === 'part') && (!p.wrap || p.head || p.bold)) {
				if (kind === 'part' || !a.roman) { notes.push(a.said); }
				article(title, a.val);
				return;
			}
			if (kind === 'appendix') { article(title, 0, a.name); return; }
			if (kind === 'section' && (!p.wrap || p.head || p.bold)) {
				if (!art) { article(doc.title || name || 'Rules', 0); }
				if (a.letter) { notes.push(a.said); }
				section(text(a.rest).replace(/^\*\*([^*]+)\*\*$/, '$1').replace(/^([^.]{0,110})\.$/, '$1'), a.val);
				return;
			}
			var mark = kind === 'mark' ? a.reads : [];
			var lead = function (style, up) { return mark.some(function (r) { return r.style === style && r.up === up && r.val === (art ? art.val : 0) + 1; }) && Math.abs(p.x - topX) < 12 && title.length < 110; };
			if ((scheme === 'roman' && lead('roman', true)) || (scheme === 'num' && lead('num', false)) || (scheme === 'upper' && lead('alpha', true))) {
				if (scheme !== 'roman') { notes.push(a.said); }
				article(title, (art ? art.val : 0) + 1);
				return;
			}
			if (p.head && !(kind === 'path' && sections)) {
				var head = plainTitle(a ? a.rest : p.runs) || s, val = mark.length ? mark[mark.length - 1].val : 0;
				if (scheme === 'head' && p.head === top) { article(head, val); return; }
				if ((scheme !== 'head' && p.head <= top && (styled || p.large || p.head < top) || (scheme === 'head' && p.head < top)) && !mark.length) {
					// As large as an article but not numbered like one: an introduction, or the title page.
					if (art && top < 99) { article('', 0, s.slice(0, 80)); art.named = true; } else { held = s; front.push(s); }
					return;
				}
				if (!art) { held = s; front.push(s); return; }
				if (!sections && !(mark.length && !styled)) { section(head, kind === 'path' ? amount(a.parts[a.parts.length - 1]) : val); return; }
				if (!a) { loose('para', '**' + s + '**', sec ? 2 : 1); return; }
			}
			if (!art) {
				// Nothing open yet. A real paragraph is worth keeping; a title page is not.
				if (s.length < 60 && !/^(introduction|preamble|foreword|definitions|glossary)$/i.test(s)) { front.push(s); if (/^\S+$/.test(s)) { held = null; } return; }
				if (s.length < 60) { held = s; return; }
				if (held && front[front.length - 1] === held) { front.pop(); }
				article('', 0, (held || 'Front matter').slice(0, 80));
			}
			if (kind === 'mark' && item(p, at)) { return; }
			if (kind === 'path' && path(p)) { return; }
			if (kind === 'bullet') { bullet(p); return; }
			if (last && (last.kind === 'item' || last.kind === 'para') && (p.wrap || (last.kind === 'item' && !last.text))) { join(p); return; }
			if (last && last.kind !== 'table' && last.text && p.wrap && !last.label) { last.text += ' ' + s; return; }
			// Loose text belongs to the deepest line it is set in from.
			var depth = stack.length;
			while (depth > 0 && !flat && stack[depth - 1].x >= p.x - 2) { depth--; }
			loose('para', text(p.runs), depth ? depth + 2 : (sec ? 2 : 1));
		});

		if (!sections) { blocks = promote(blocks); }
		blocks = blocks.map(function (b) { return b.text.length > 1 && b.text.split('**').length % 2 === 0 ? O.change(b, { text: b.text.replace(/\*\*/g, '') }) : b; });

		/* What to tell the officer. */
		var cites = {}, tally = { article: 0, section: 0, item: 0, para: 0, table: 0 };
		O.number(blocks).forEach(function (n, i) { cites[blocks[i].id] = n.cite; tally[blocks[i].kind]++; if (/ \(\d+\)$/.test(n.cite) && blocks[i].kind !== 'para') { notes.dup = (notes.dup || []).concat(n.cite.replace(/ \(\d+\)$/, '')); } });
		if (scheme === 'none' && blocks.length > 1) { warnings.unshift('No articles or headings were found, so everything is under one article. Divide it up in the editor.'); }
		if (contents) { warnings.push('The contents page was left out. The ORK makes its own.'); }
		if (front.length) { warnings.push('Left out from before the first article: ' + front.slice(0, 4).map(function (s) { return '"' + s.slice(0, 60) + '"'; }).join(', ') + (front.length > 4 ? ' and ' + (front.length - 4) + ' more' : '') + '.'); }
		if (notes.length) { warnings.push('Articles are numbered I, II, III here and sections 1, 2, 3. This document says ' + notes.slice(0, 3).map(function (s) { return '"' + s + '"'; }).join(', ') + (notes.length > 3 ? ' and so on' : '') + '.'); }
		if (capitals) { warnings.push(count(capitals, 'item') + ' marked with capitals, such as A. or II., ' + (capitals === 1 ? 'is' : 'are') + ' shown in small letters.'); }
		if (bullets) { warnings.push(count(bullets, 'bulleted line') + ' got a number or letter, so that people can cite ' + (bullets === 1 ? 'it' : 'them') + '.'); }
		if (gaps.length) { warnings.push('The numbering skips ahead at ' + some(gaps.map(function (b) { return cites[b.id]; })) + '. Check that nothing is missing.'); }
		if (notes.dup) { warnings.push('These numbers appear more than once: ' + some(notes.dup) + '.'); }
		if (long) { warnings.push(count(long, 'section has', 'sections have') + ' no title of ' + (long === 1 ? 'its' : 'their') + ' own, so the wording became the title.'); }
		return { blocks: blocks, warnings: warnings, title: doc.title, counts: tally };
	}
	function some(list) { return list.slice(0, 5).join(', ') + (list.length > 5 ? ' and ' + (list.length - 5) + ' more' : ''); }

	/** When every article goes straight to short numbered titles with text below, those are its sections. */
	function promote(blocks) {
		var firsts = [], short = 0, full = 0, any = false;
		blocks.forEach(function (b, i) {
			any = any || b.kind === 'section';
			if (b.kind !== 'item' || b.depth !== 2) { return; }
			firsts.push(b);
			if (titled(O.plain(b.text)) && b.text.length < 70) { short++; }
			if (blocks[i + 1] && blocks[i + 1].depth > 2) { full++; }
		});
		if (any || firsts.length < 2 || short < firsts.length * 0.8 || full < firsts.length * 0.5) { return blocks; }
		return blocks.map(function (b) {
			if (b.kind === 'item' && b.depth === 2) { return O.change(b, { kind: 'section', depth: 1, style: '', text: O.plain(b.text) }); }
			return b.depth > 2 ? O.change(b, { depth: b.depth - 1 }) : b;
		});
	}

	/* -- a file ------------------------------------------------------------------------------------ */
	/** The pages of a PDF as pdf() takes them. lib is pdf.js. */
	async function pdfPages(lib, bytes, progress) {
		var doc, task = lib.getDocument({ data: bytes, isEvalSupported: false, disableFontFace: true, verbosity: 0 });
		try {
			doc = await task.promise;
		} catch (e) {
			throw new Error(e && e.name === 'PasswordException' ? 'This PDF has a password. Save a copy without one and choose that.' : 'This PDF could not be opened. It may be damaged.');
		}
		if (doc.numPages > PAGES) { throw new Error('That is too long to be one document.'); }
		var pages = [];
		for (var n = 1; n <= doc.numPages; n++) {
			if (progress) { progress(n, doc.numPages); }
			var page = await doc.getPage(n), view = page.getViewport({ scale: 1 }), got = await page.getTextContent(), fonts = {};
			// Font names, which say what is bold, arrive with the drawing instructions.
			await page.getOperatorList();
			got.items.forEach(function (it) {
				if (it.fontName && fonts[it.fontName] === undefined) {
					var f = page.commonObjs.has(it.fontName) ? page.commonObjs.get(it.fontName) : {}, name = f.name || '';
					fonts[it.fontName] = { b: !!(f.bold || f.black) || /bold|black|heavy|demi/i.test(name), i: !!f.italic || /italic|oblique/i.test(name) };
				}
			});
			pages.push({ w: view.width, h: view.height, items: got.items.filter(function (it) { return it.str && it.str.trim(); }).map(function (it) {
				var t = lib.Util.transform(view.transform, it.transform), f = fonts[it.fontName] || {};
				return { s: it.str, x: t[4], y: t[5], w: it.width, size: Math.hypot(t[2], t[3]), b: f.b, i: f.i, tilt: Math.abs(t[1]) > Math.abs(t[0]) * 0.1 };
			}).filter(function (it) { return !it.tilt && it.size > 1; }) });
			page.cleanup();
		}
		await task.destroy();
		return pages;
	}

	/** pdfjs() answers a promise of the pdf.js library, fetched only for a PDF. */
	async function read(file, pdfjs, progress) {
		if (file.size > BIGGEST) { throw new Error('That file is over 40 MB. Save a copy without its pictures, or paste the text instead.'); }
		var bytes = new Uint8Array(await file.arrayBuffer()), start = String.fromCharCode.apply(null, bytes.subarray(0, 1024)), name = file.name.replace(/\.[^.]*$/, '').replace(/[_\s]+/g, ' ').trim(), doc;
		if (start.slice(0, 2) === 'PK') { doc = await docx(bytes); } else if (start.indexOf('%PDF-') >= 0) {
			var pages = await pdfPages(await pdfjs(), bytes, progress), empty = [];
			pages.forEach(function (p, i) { if (!p.items.length) { empty.push(i + 1); } });
			if (pages.reduce(function (n, p) { return n + p.items.reduce(function (k, it) { return k + it.s.length; }, 0); }, 0) < pages.length * 20) { throw new Error('This PDF is a scan: pictures of pages, with no text to read. Open it with Google Docs, which can turn it into text, then download that as Word and choose it here.'); }
			doc = pdf(pages);
			if (empty.length) { doc.warnings.push((empty.length === 1 ? 'Page ' : 'Pages ') + some(empty) + (empty.length === 1 ? ' has' : ' have') + ' no text, only pictures or nothing at all.'); }
		} else if (start.slice(0, 4) === '\u00d0\u00cf\u0011\u00e0') { throw new Error('This is an older Word file, or one with a password. Open it in Word, save it as .docx without a password, and choose that.'); } else { throw new Error('Choose a Word file (.docx) or a PDF. From another program, save it as one of those first.'); }
		var r = outline(doc, name);
		if (r.blocks.length < 2) { throw new Error('No text was found in that file.'); }
		return r;
	}

	return { read: read, docx: docx, pdf: pdf, pdfPages: pdfPages, outline: outline };
});
