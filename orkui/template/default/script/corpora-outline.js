/* The corpora outline as plain data: numbering, structure edits, and the text
   format. No page access, so tests/js/corpora-outline.test.js runs it in node.
   number(), table() and inline() are the live twins of CorporaOutline.php,
   which numbers and checks everything again when it is saved.

   A block is { id, kind, depth, style, num, label, text, was }. Blocks are never
   changed in place: every edit returns a new list, so undo is a list of lists. */
(function (root, make) {
	if (typeof module === 'object' && module.exports) { module.exports = make(); } else { root.Outline = make(); }
})(typeof self === 'undefined' ? this : self, function () {
	'use strict';
	var DEEPEST = 8;
	var nextId = 1;
	function block(o) { return Object.assign({ id: nextId++, kind: 'item', depth: 2, style: '', num: 0, label: '', text: '', was: '' }, o); }
	function change(b, o) { return Object.assign({}, b, o); }
	function loose(b) { return b.kind === 'para' || b.kind === 'table'; }

	/* -- markers ---------------------------------------------------------------- */
	var ROMAN = [[1000, 'm'], [900, 'cm'], [500, 'd'], [400, 'cd'], [100, 'c'], [90, 'xc'], [50, 'l'], [40, 'xl'], [10, 'x'], [9, 'ix'], [5, 'v'], [4, 'iv'], [1, 'i']];
	function marker(n, style) {
		var s = '';
		if (style === 'num') { return String(n); }
		if (style === 'alpha') { for (; n > 0; n = Math.floor((n - 1) / 26)) { s = String.fromCharCode(97 + (n - 1) % 26) + s; } return s; }
		ROMAN.forEach(function (r) { while (n >= r[0]) { s += r[1]; n -= r[0]; } });
		return style === 'roman_upper' ? s.toUpperCase() : s;
	}
	/** 0 when it cannot be read in that style. */
	function value(m, style) {
		m = String(m).trim().toLowerCase();
		if (style === 'num') { return /^\d+$/.test(m) ? +m : 0; }
		if (!/^[a-z]+$/.test(m)) { return 0; }
		var n = 0, i;
		if (style === 'alpha') { for (i = 0; i < m.length; i++) { n = n * 26 + m.charCodeAt(i) - 96; } return n; }
		i = 0;
		ROMAN.forEach(function (r) { while (m.substr(i, r[1].length) === r[1]) { n += r[0]; i += r[1].length; } });
		return i === m.length && marker(n, 'roman') === m ? n : 0;
	}
	function styleAt(depth) { return ['num', 'alpha', 'roman'][Math.max(0, depth - 2) % 3]; }
	function kindAt(depth) { return depth <= 0 ? 'article' : (depth === 1 ? 'section' : 'item'); }

	/** Blocks numbered as CorporaOutline::number() will: each gains cite, marker, value, auto (its number if not pinned). */
	function number(blocks) {
		var path = {}, prev = {}, used = {}, last = -1;
		return blocks.map(function (b) {
			var free = loose(b);
			var depth = b.kind === 'article' ? 0 : (b.kind === 'section' ? 1 : Math.max(free ? 1 : 2, Math.min(b.depth, Math.max(last, free ? 0 : 1) + 1)));
			var under = '', p, n, cite, mark = '', style = '', val = 0, auto = 0;
			for (p = depth - 1; p >= 0 && !under; p--) { under = path[p] || ''; }
			if (free) {
				var tag = under + (b.kind === 'table' ? ' Table ' : ' ¶');
				for (n = 1; used[tag + n]; n++) { /* next free one */ }
				cite = tag + n;
			} else {
				for (p = depth + 1; p <= DEEPEST + 3; p++) { delete path[p]; delete prev[p]; }
				if (b.kind === 'article' && b.label) { cite = b.label; } else {
					style = b.kind === 'article' ? 'roman_upper' : (b.kind === 'section' ? 'num' : b.style || styleAt(depth));
					auto = (prev[depth] || 0) + 1;
					val = b.num > 0 ? Math.min(999, b.num) : auto;
					prev[depth] = val;
					mark = marker(val, style);
					cite = under ? under + '.' + mark : mark;
				}
				var base = cite;
				for (n = 2; used[cite]; n++) { cite = base + ' (' + n + ')'; }
				path[depth] = cite;
				last = depth;
			}
			used[cite] = true;
			return Object.assign({}, b, { depth: depth, style: style, cite: cite, marker: mark, value: val, auto: auto });
		});
	}
	/** Holds every depth to what the text above allows, once an edit has moved things. */
	function settle(blocks) {
		var n = number(blocks);
		return blocks.map(function (b, i) { return b.depth === n[i].depth ? b : change(b, { depth: n[i].depth, kind: loose(b) ? b.kind : kindAt(n[i].depth) }); });
	}

	/** Saved provisions as blocks. A number is pinned only where it breaks the count. */
	function load(nodes) {
		var blocks = nodes.map(function (n) {
			var b = block({ kind: n.kind, depth: n.depth, style: n.kind === 'item' ? n.style : '', text: n.text, was: n.was || n.cite });
			if (n.kind === 'article' && !n.marker) { b.label = n.cite; }
			if (n.marker) { b.num = value(n.marker, n.style === 'roman_upper' ? 'roman' : n.style); }
			return b;
		});
		return number(blocks).map(function (n, i) { return n.value && n.value === n.auto ? change(blocks[i], { num: 0 }) : blocks[i]; });
	}
	/** What the server is sent. */
	function pack(blocks) {
		return blocks.map(function (b) {
			var o = { kind: b.kind, depth: b.depth, text: b.text };
			['style', 'num', 'label', 'was'].forEach(function (k) { if (b[k]) { o[k] = b[k]; } });
			return o;
		});
	}

	/* -- structure ------------------------------------------------------------------ */
	/** Index just past a block and everything under it. */
	function endOf(blocks, i) {
		var j = i + 1;
		if (loose(blocks[i])) { return j; }
		while (j < blocks.length && blocks[j].depth > blocks[i].depth) { j++; }
		return j;
	}
	function above(blocks, i) { for (i--; i >= 0; i--) { if (!loose(blocks[i])) { return i; } } return -1; }
	function parentOf(blocks, i) { var d = blocks[i].depth; for (i--; i >= 0; i--) { if (!loose(blocks[i]) && blocks[i].depth < d) { return i; } } return -1; }
	/** Indexes of the numbered blocks in the same list, this one included. */
	function siblings(blocks, i) {
		var d = blocks[i].depth, out = [i], j;
		for (j = i - 1; j >= 0 && (blocks[j].depth >= d || loose(blocks[j])); j--) { if (blocks[j].depth === d && !loose(blocks[j])) { out.unshift(j); } }
		for (j = i + 1; j < blocks.length && (blocks[j].depth >= d || loose(blocks[j])); j++) { if (blocks[j].depth === d && !loose(blocks[j])) { out.push(j); } }
		return out;
	}
	/** The style a block should take on at its new place: its neighbours', or the usual one. */
	function fit(blocks, i) {
		var b = blocks[i];
		if (b.kind !== 'item') { return change(b, { style: '', num: 0 }); }
		var near = siblings(blocks, i).filter(function (j) { return j !== i; })[0];
		return change(b, { style: near === undefined ? styleAt(b.depth) : blocks[near].style || styleAt(b.depth), num: 0 });
	}
	function replace(blocks, from, count) { return blocks.slice(0, from).concat(Array.prototype.slice.call(arguments, 3), blocks.slice(from + count)); }
	/** Whole subtrees covering from..to, so an edit never leaves children behind. */
	function cover(blocks, from, to) {
		var end = to;
		for (var i = from; i <= to; i++) { end = Math.max(end, endOf(blocks, i) - 1); }
		return end;
	}

	/** Enter. Splits at the caret; an empty line steps out a level instead. Returns [blocks, index to focus, caret]. */
	function enter(blocks, i, before, after) {
		var b = blocks[i], out, made;
		if (!before && !after) {
			if (loose(b)) { made = block({ depth: Math.max(2, b.depth - 1) }); out = replace(blocks, i, 1, made); out[i] = fit(out, i); return [settle(out), i, 0]; }
			return b.depth > 0 ? [shift(blocks, i, i, -1), i, 0] : [blocks, i, 0];
		}
		if (!before) {
			out = replace(blocks, i, 0, block({ kind: b.kind, depth: b.depth, style: b.style, num: b.num }));
			out[i + 1] = change(b, { num: 0, text: after });
			return [out, i + 1, 0];
		}
		var kids = !loose(b) && endOf(blocks, i) > i + 1 && !loose(blocks[i + 1]);
		// A title already followed by an empty line goes on to it.
		if (b.depth < 2 && !after && blocks[i + 1] && !blocks[i + 1].text && blocks[i + 1].depth === b.depth + 1) { return [blocks, i + 1, 0]; }
		var deeper = b.depth < 2 || (!after && b.kind === 'item' && (kids || /:\W*$/.test(before)));
		if (loose(b)) { made = block({ kind: 'para', depth: b.depth, text: after }); } else {
			var d = Math.min(DEEPEST, deeper ? b.depth + 1 : b.depth);
			made = block({ kind: kindAt(d), depth: d, style: deeper ? '' : b.style, text: after });
		}
		out = replace(blocks, i, 1, change(b, { text: before }), made);
		if (deeper) { out[i + 1] = fit(out, i + 1); }
		return [out, i + 1, 0];
	}
	/** Shift+Enter: unnumbered text under this provision. */
	function addText(blocks, i, kind, text) {
		var b = blocks[i];
		return [replace(blocks, i + 1, 0, block({ kind: kind || 'para', depth: loose(b) ? b.depth : b.depth + 1, text: text || '' })), i + 1, 0];
	}
	/** Backspace at the start: numbered text loses its number, then joins what is above it. */
	function backspace(blocks, i) {
		var b = blocks[i];
		if (!b.text && blocks.length > 1) { return [settle(replace(blocks, i, 1)), Math.max(0, i - 1), i ? -1 : 0]; }
		if (i === 0) { return [blocks, 0, 0]; }
		if (b.kind === 'item') { return [settle(replace(blocks, i, 1, change(b, { kind: 'para', style: '', num: 0, depth: blocks[above(blocks, i)].depth + 1 }))), i, 0]; }
		if (b.kind !== 'para') { return [shift(blocks, i, i, 1), i, 0]; }
		var up = blocks[i - 1];
		if (up.kind === 'table') { return [blocks, i, 0]; }
		var glue = up.text && !/\s$/.test(up.text) ? ' ' : '';
		return [replace(blocks, i - 1, 2, change(up, { text: up.text + glue + b.text })), i - 1, plain(up.text).length + glue.length];
	}
	/** Tab and Shift+Tab, for a block or a run of them, with everything under it. */
	function shift(blocks, from, to, by) {
		to = cover(blocks, from, to);
		var a = above(blocks, from), top = blocks[from];
		var limit = a < 0 ? 0 : blocks[a].depth + 1;
		if (loose(top)) {
			var d = Math.max(1, Math.min(limit, top.depth + by));
			return d === top.depth ? blocks : replace(blocks, from, 1, change(top, { depth: d }));
		}
		var target = Math.max(0, Math.min(DEEPEST, limit, top.depth + by));
		by = target - top.depth;
		if (!by || (by > 0 && top.kind === 'article' && top.label)) { return blocks; }
		var out = blocks.slice(), i, b;
		for (i = from; i <= to; i++) {
			b = blocks[i];
			var deep = Math.max(loose(b) ? 1 : 0, Math.min(DEEPEST + (loose(b) ? 1 : 0), b.depth + by));
			out[i] = change(b, { depth: deep, kind: loose(b) ? b.kind : kindAt(deep), label: '', num: b.depth === top.depth ? 0 : b.num, style: b.kind === 'item' && b.style !== styleAt(b.depth) && deep > 1 ? b.style : (deep > 1 && !loose(b) ? styleAt(deep) : '') });
		}
		for (i = from; i <= to; i++) { if (blocks[i].depth === top.depth && !loose(out[i])) { out[i] = fit(out, i); } }
		return settle(out);
	}
	/** Moves from..to, with what is under it, past the neighbour above or below. Returns [blocks, new index]. */
	function move(blocks, from, to, dir) {
		to = cover(blocks, from, to);
		var d = blocks[from].depth, at;
		if (dir < 0) {
			for (at = from - 1; at >= 0 && blocks[at].depth > d; at--) { /* to the sibling above, or the parent */ }
			if (at < 0) { return [blocks, from]; }
			if (blocks[at].depth < d && !loose(blocks[from])) { var up = above(blocks, at); if (up < 0 || blocks[up].depth < d - 1) { return [blocks, from]; } }
		} else {
			if (to + 1 >= blocks.length) { return [blocks, from]; }
			at = blocks[to + 1].depth < d ? to + 2 : endOf(blocks, to + 1);
		}
		return place(blocks, from, to, at);
	}
	/** Drops from..to in front of index at, at a depth if one is given. */
	function place(blocks, from, to, at, depth) {
		to = cover(blocks, from, to);
		if (at >= from && at <= to + 1) { return depth === undefined ? [blocks, from] : [shift(blocks, from, to, depth - blocks[from].depth), from]; }
		var taken = blocks.slice(from, to + 1).map(function (b, i) { return i === 0 ? change(b, { num: 0 }) : b; });
		var rest = replace(blocks, from, to + 1 - from);
		var to2 = at > to ? at - taken.length : at;
		var out = rest.slice(0, to2).concat(taken, rest.slice(to2));
		if (depth !== undefined) { out = shift(out, to2, to2 + taken.length - 1, depth - blocks[from].depth); }
		return [settle(out), to2];
	}
	function remove(blocks, from, to) {
		var out = settle(replace(blocks, from, to + 1 - from));
		return [out.length ? out : [block({ kind: 'article', depth: 0 })], Math.max(0, Math.min(from, out.length - 1))];
	}
	/** Turns a block into an article, section, item or unnumbered text. */
	function become(blocks, i, kind) {
		var b = blocks[i];
		if (b.kind === kind || b.kind === 'table') { return blocks; }
		if (kind === 'para') { var a = above(blocks, i); return a < 0 ? blocks : settle(replace(blocks, i, 1, change(b, { kind: 'para', depth: blocks[a].depth + 1, style: '', num: 0, label: '' }))); }
		if (loose(b)) {
			var up = above(blocks, i), d = kind === 'article' ? 0 : (kind === 'section' ? 1 : Math.max(2, up < 0 ? 2 : blocks[up].depth));
			var out = replace(blocks, i, 1, change(b, { kind: kind, depth: d }));
			out[i] = fit(out, i);
			return settle(out);
		}
		return shift(blocks, i, i, (kind === 'article' ? 0 : (kind === 'section' ? 1 : 2)) - b.depth);
	}
	function restyle(blocks, i, style) {
		var out = blocks.slice();
		siblings(blocks, i).forEach(function (j) { if (blocks[j].kind === 'item') { out[j] = change(blocks[j], { style: style }); } });
		return out;
	}
	/** Closes gaps in one list, or everywhere when i is null. */
	function renumber(blocks, i) {
		var only = i === null ? null : siblings(blocks, i);
		return blocks.map(function (b, j) { return b.num && (!only || only.indexOf(j) >= 0) ? change(b, { num: 0 }) : b; });
	}
	/** Sets the number a person typed: "7", "g", "IV", or a name such as "Appendix B" for an article. */
	function setNumber(blocks, i, typed) {
		var b = blocks[i], n = number(blocks)[i];
		typed = typed.trim().replace(/^(article|section)\s+/i, '').replace(/[.):]+$/, '');
		if (loose(b)) { return blocks; }
		if (!typed) { return replace(blocks, i, 1, change(b, { num: 0, label: '' })); }
		var v = value(typed, n.style === 'roman_upper' || b.kind === 'article' ? 'roman' : n.style);
		if (v) { return replace(blocks, i, 1, change(b, { num: v === n.auto ? 0 : v, label: '' })); }
		return b.kind === 'article' ? replace(blocks, i, 1, change(b, { num: 0, label: typed.slice(0, 80) })) : null;
	}

	/* -- markers typed as text ------------------------------------------------------------ */
	/** Reads "b." or "Section 3:" at the start of a line and puts the block where it belongs, or null. */
	function typed(blocks, i, text) {
		var b = blocks[i], m;
		if (b.kind === 'table') { return null; }
		if ((m = /^Article\s+([IVXLC]+)\s*[:.–-]$/i.exec(text))) { return pinned(settle(replace(blocks, i, 1, change(b, { kind: 'article', depth: 0, style: '', num: 0, label: '', text: '' }))), i, value(m[1], 'roman')); }
		if ((m = /^((?:Appendix|Addendum|Schedule|Annex)\s+\w{1,4})\s*[:.–-]$/i.exec(text))) { return settle(replace(blocks, i, 1, change(b, { kind: 'article', depth: 0, style: '', num: 0, label: m[1], text: '' }))); }
		if ((m = /^Section\s+(\d+)\s*[:.–-]$/i.exec(text))) { return pinned(settle(replace(blocks, i, 1, change(b, { kind: 'section', depth: 1, style: '', num: 0, label: '', text: '' }))), i, +m[1]); }
		if (!(m = /^\(?([0-9]{1,3}|[a-z]{1,5})[.)]$/i.exec(text)) || b.kind === 'article' || b.kind === 'section') { return null; }
		var said = m[1].toLowerCase(), a = above(blocks, i);
		if (a < 0) { return null; }
		var list = number(blocks.slice(0, i)), ways = [], seen = 99, j;
		['num', 'roman', 'alpha'].forEach(function (s) { var v = value(said, s); if (v) { ways.push([s, v]); } });
		if (!ways.length) { return null; }
		var put = function (depth, style, v) {
			var out = settle(replace(blocks, i, 1, change(b, { kind: 'item', depth: depth, style: style, num: 0, text: '' })));
			return pinned(out, i, v);
		};
		var open = [];      // the last item at each depth still open here
		for (j = a; j >= 0 && blocks[j].depth > 1; j--) { if (!loose(blocks[j]) && blocks[j].depth < seen) { open.push(list[j]); seen = blocks[j].depth; } }
		var k, w;
		// It continues a list that is open, the deepest first; or starts one inside the line above.
		for (k = 0; k < open.length; k++) { for (w = 0; w < ways.length; w++) { if (open[k].style === ways[w][0] && open[k].value + 1 === ways[w][1]) { return put(open[k].depth, ways[w][0], ways[w][1]); } } }
		var into = Math.min(DEEPEST, Math.max(2, blocks[a].depth + 1));
		var first = ways.filter(function (x) { return x[1] === 1; });
		if (first.length) { return put(into, (first.filter(function (x) { return x[0] === styleAt(into); })[0] || first[0])[0], 1); }
		// Past here it would leave a gap, so a short word such as "of." must not pass for a number.
		ways = ways.filter(function (x) { return x[0] === 'num' || said.length === 1 || (x[0] === 'roman' && x[1] < 40); });
		if (!ways.length) { return null; }
		for (k = 0; k < open.length; k++) { for (w = 0; w < ways.length; w++) { if (open[k].style === ways[w][0]) { return put(open[k].depth, ways[w][0], ways[w][1]); } } }
		return ways[0][0] === 'num' || said.length === 1 ? put(open.length ? open[0].depth : 2, ways[ways.length - 1][0], ways[ways.length - 1][1]) : null;
	}
	function pinned(blocks, i, v) {
		var n = number(blocks)[i];
		return v && v !== n.auto ? replace(blocks, i, 1, change(blocks[i], { num: v })) : blocks;
	}

	/** Puts pasted provisions after block i, or in place of it when it is empty. Returns [blocks, index of the last one]. */
	function insert(blocks, i, nodes) {
		var b = blocks[i], add = load(nodes).map(function (x) { return change(x, { was: '' }); });
		if (!add.length) { return [blocks, i]; }
		var low = Math.min.apply(null, add.map(function (x) { return x.depth; }));
		var by = low >= 2 ? (loose(b) ? b.depth : Math.max(b.depth, b.depth < 2 ? b.depth + 1 : 2)) - low : 0;
		if (add[0].kind === 'table' && low > 1) { by = (loose(b) ? b.depth : b.depth + 1) - low; }
		if (low >= 2 && by + low < 2 && !loose(add[0])) { by = 2 - low; }
		add = add.map(function (x) {
			var d = Math.min(DEEPEST, x.depth + by);
			return by ? change(x, { depth: d, style: x.kind === 'item' && x.style === styleAt(x.depth) ? styleAt(d) : x.style }) : x;
		});
		var empty = !b.text && (low >= 2 ? b.depth >= 2 : true) && endOf(blocks, i) === i + 1;
		// Where it joins a list that is already there, it is numbered like that list.
		var top = Math.min.apply(null, add.filter(function (x) { return x.kind === 'item'; }).map(function (x) { return x.depth; }).concat(99));
		var peer = low >= 2 && top < 99 ? siblings(replace(blocks, i, 1, change(b, { kind: 'item', depth: top })), i).filter(function (j) { return j !== i; })[0] : undefined;
		if (!empty && peer === undefined && b.kind === 'item' && b.depth === top) { peer = i; }
		if (peer !== undefined) { add = add.map(function (x) { return x.kind === 'item' && x.depth === top ? change(x, { style: blocks[peer].style }) : x; }); }
		var at = empty ? i : (low < 2 ? endOf(blocks, low === 0 ? topOf(blocks, i, 0) : topOf(blocks, i, 1)) : i + 1);
		var out = blocks.slice(0, at).concat(add, blocks.slice(empty ? at + 1 : at));
		out = settle(out);
		var n = number(out);
		if (out[at].num && n[at].auto === out[at].num) { out[at] = change(out[at], { num: 0 }); }
		return [out, at + add.length - 1];
	}
	function topOf(blocks, i, depth) { while (i > 0 && (loose(blocks[i]) || blocks[i].depth > depth)) { i--; } return i; }

	/* -- text -------------------------------------------------------------------------------- */
	function esc(s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
	/** Bold, italic and links as HTML. Everything else is escaped. */
	function inline(text) {
		return esc(text)
			.replace(/\[([^\]]+)\]\((https?:[^)\s]+)\)/g, '<a href="$2" rel="noopener nofollow">$1</a>')
			.replace(/\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)/g, '<strong>$1</strong>')
			.replace(/(?<!\*)\*(?=[^\s*])([^*]+?)(?<=\S)\*(?!\*)/g, '<em>$1</em>');
	}
	function plain(text) {
		return text.replace(/\[([^\]]+)\]\(https?:[^)\s]+\)/g, '$1').replace(/\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)/g, '$1').replace(/(?<!\*)\*(?=[^\s*])([^*]+?)(?<=\S)\*(?!\*)/g, '$1');
	}
	function table(text) {
		var rows = [], wide = 0;
		var ok = String(text).trim().split(/\r\n|\r|\n/).every(function (line) {
			line = line.trim();
			if (line[0] !== '|') { return false; }
			var cells = line.replace(/^\||(?<!\\)\|$/g, '').split(/(?<!\\)\|/).map(function (c) { return c.replace(/\\\|/g, '|').replace(/\s+/g, ' ').trim(); });
			if (!cells.every(function (c) { return /^:?-{2,}:?$/.test(c); })) { rows.push(cells); wide = Math.max(wide, cells.length); }
			return true;
		});
		if (!ok || !rows.length) { return null; }
		rows.forEach(function (r) { while (r.length < wide) { r.push(''); } });
		return { head: rows[0], rows: rows.slice(1) };
	}
	function tableText(t) {
		var line = function (cells) { return '| ' + cells.map(function (c) { return c.replace(/\s+/g, ' ').trim().replace(/\|/g, '\\|'); }).join(' | ') + ' |'; };
		return [line(t.head), '|' + t.head.map(function () { return '---|'; }).join('')].concat(t.rows.map(line)).join('\n');
	}

	/* -- reading a page's HTML: a field being typed in, or a paste from Word or Google Docs ------- */
	/** Runs of like formatting below a node, as { s, b, i, href }. */
	function runs(node, out, f) {
		out = out || [];
		f = f || {};
		for (var c = node.firstChild; c; c = c.nextSibling) {
			if (c.nodeType === 3) { out.push({ s: c.nodeValue.replace(/[\s\u00a0\u200b]+/g, ' '), b: !!f.b, i: !!f.i, href: f.href || '' }); continue; }
			if (c.nodeType !== 1) { continue; }
			var tag = c.nodeName.toLowerCase(), css = (c.getAttribute('style') || '').replace(/\s/g, '').toLowerCase();
			if (/^(style|script|title|meta|link|img|input|button|sup)$/.test(tag) || (/^(ol|ul|table)$/.test(tag) && f.shallow)) { continue; }
			if (tag === 'br') { out.push({ s: ' ', b: false, i: false, href: '' }); continue; }
			var weight = /font-weight:(\w+)/.exec(css), slant = /font-style:(\w+)/.exec(css), href = tag === 'a' ? c.getAttribute('href') || '' : '';
			runs(c, out, {
				b: weight ? /^(bold|[6-9]00)$/.test(weight[1]) : f.b || tag === 'b' || tag === 'strong',
				i: slant ? slant[1] === 'italic' : f.i || tag === 'i' || tag === 'em',
				href: /^https?:/.test(href) ? href : f.href, shallow: f.shallow
			});
			if (/^(p|div|li)$/.test(tag)) { out.push({ s: ' ', b: false, i: false, href: '' }); }
		}
		return out;
	}
	/** Runs as text, each mark hugging its words so that it reads back the same. */
	function mark(list, key) {
		var keys = ['href', 'b', 'i'], k = keys[key || 0], out = '', i = 0;
		if (!k) { return list.map(function (r) { return r.s; }).join(''); }
		while (i < list.length) {
			var j = i, on = list[i][k];
			// A space between two bold words is bold too, whatever the page says.
			while (j < list.length && (list[j][k] === on || (on && !list[j].s.trim() && j + 1 < list.length && list[j + 1][k] === on))) { j++; }
			var s = mark(list.slice(i, j), (key || 0) + 1);
			var core = s.trim();
			if (on && core) {
				var pad = [s.slice(0, s.indexOf(core)), s.slice(s.indexOf(core) + core.length)];
				s = pad[0] + (k === 'href' ? '[' + core + '](' + on + ')' : (k === 'b' ? '**' + core + '**' : '*' + core + '*')) + pad[1];
			}
			out += s;
			i = j;
		}
		return out;
	}
	function fromHtml(node, shallow) { return mark(runs(node, [], { shallow: shallow }), 0).replace(/\s+/g, ' '); }

	/** A pasted page as the lines CorporaOutline::parse() reads. Lists carry their numbers over. */
	function lines(rootNode) {
		var out = [];
		function walk(node, depth) {
			for (var c = node.firstChild; c; c = c.nextSibling) {
				if (c.nodeType === 3) { if (c.nodeValue.trim()) { out.push(c.nodeValue.replace(/\s+/g, ' ').trim()); } continue; }
				if (c.nodeType !== 1) { continue; }
				var tag = c.nodeName.toLowerCase();
				if (/^(style|script|title|meta|link|head)$/.test(tag)) { continue; }
				if (/^h[1-6]$/.test(tag)) { var t = plain(fromHtml(c)).trim(); if (t) { out.push('', '#'.repeat(+tag[1]) + ' ' + t); } continue; }
				if (tag === 'table') { grid(c); continue; }
				if (tag === 'ol' || tag === 'ul') { list(c, depth, tag === 'ol'); continue; }
				if (/^(p|li)$/.test(tag) || (tag === 'div' && !c.querySelector('p,div,ol,ul,table,h1,h2,h3,h4,h5,h6'))) {
					var s = fromHtml(c).trim();
					if (s) { out.push('', s); }
					continue;
				}
				if (c.querySelector('p,div,ol,ul,table,h1,h2,h3,h4,h5,h6,br')) { walk(c, depth); } else { var x = fromHtml(c).trim(); if (x) { out.push(x); } }
			}
		}
		function list(el, depth, ordered) {
			var n = (+el.getAttribute('start') || 1) - 1;
			for (var c = el.firstChild; c; c = c.nextSibling) {
				if (c.nodeType !== 1) { continue; }
				var tag = c.nodeName.toLowerCase();
				if (tag === 'ol' || tag === 'ul') { list(c, depth + 1, tag === 'ol'); continue; }
				if (tag !== 'li') { continue; }
				n = +c.getAttribute('value') || n + 1;
				var level = c.getAttribute('aria-level') ? c.getAttribute('aria-level') - 1 : depth;
				var css = ((c.getAttribute('style') || '') + ';' + (el.getAttribute('style') || '')).toLowerCase();
				var type = /list-style-type:\s*([\w-]+)/.exec(css), given = el.getAttribute('type') || '';
				var style = type && /alpha|latin/.test(type[1]) || /^a$/i.test(given) ? 'alpha' : (type && /roman/.test(type[1]) || /^i$/i.test(given) ? 'roman' : (type && type[1] === 'decimal' || given === '1' ? 'num' : styleAt(level + 2)));
				var s = fromHtml(c, true).trim();
				if (s) { out.push('    '.repeat(level) + marker(n, ordered ? style : styleAt(level + 2)) + '. ' + s); } else { n--; }
				Array.prototype.forEach.call(c.children, function (k) { var kt = k.nodeName.toLowerCase(); if (kt === 'ol' || kt === 'ul') { list(k, level + 1, kt === 'ol'); } else if (kt === 'table') { grid(k); } });
			}
		}
		function grid(el) {
			var rows = Array.prototype.map.call(el.querySelectorAll('tr'), function (tr) {
				return Array.prototype.map.call(tr.children, function (td) { return fromHtml(td).trim(); });
			}).filter(function (r) { return r.length; });
			if (!rows.length) { return; }
			if (rows[0].length < 2) { rows.forEach(function (r) { if (r[0]) { out.push('', r[0]); } }); return; }
			var wide = Math.max.apply(null, rows.map(function (r) { return r.length; }));
			rows.forEach(function (r) { while (r.length < wide) { r.push(''); } });
			rows[0] = rows[0].map(function (c) { return plain(c); });
			out.push('', tableText({ head: rows[0], rows: rows.slice(1) }), '');
		}
		walk(rootNode, 0);
		return out.join('\n').trim();
	}

	return {
		block: block, change: change, loose: loose, marker: marker, value: value, number: number, load: load, pack: pack, endOf: endOf, cover: cover, siblings: siblings, parentOf: parentOf,
		enter: enter, addText: addText, backspace: backspace, shift: shift, move: move, place: place, remove: remove, become: become, restyle: restyle, renumber: renumber, setNumber: setNumber,
		typed: typed, insert: insert, esc: esc, inline: inline, plain: plain, table: table, tableText: tableText, fromHtml: fromHtml, mark: mark, lines: lines
	};
});
