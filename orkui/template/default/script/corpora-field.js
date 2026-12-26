/* Editable fields for corpora text: a line with bold, italic and links, and a
   table as a grid. Both read and write the text format of corpora-outline.js.
   Used by the outline editor, the proposal builder and the typo fix. */
(function () {
	'use strict';
	var O = window.Outline;
	function el(tag, cls, text) { var x = document.createElement(tag); if (cls) { x.className = cls; } if (text !== undefined) { x.textContent = text; } return x; }
	function read(host) { return O.fromHtml(host).trim(); }

	/* -- the caret, counted in characters ------------------------------------- */
	function caretAt(host) {
		var s = window.getSelection();
		if (!s.rangeCount || !host.contains(s.getRangeAt(0).startContainer)) { return null; }
		var r = s.getRangeAt(0), a = document.createRange();
		a.selectNodeContents(host);
		a.setEnd(r.startContainer, r.startOffset);
		var from = a.toString().length;
		return { from: from, to: from + r.toString().length, all: host.textContent.length };
	}
	/** Puts the caret at a character; below zero means the end. */
	function setCaret(host, at) {
		host.focus();
		var r = document.createRange(), left = at, found = false;
		(function walk(n) {
			for (var c = n.firstChild; c && !found; c = c.nextSibling) {
				if (c.nodeType === 3) { if (left >= 0 && left <= c.length) { r.setStart(c, left); found = true; } else { left -= c.length; } } else { walk(c); }
			}
		})(host);
		if (!found) { r.selectNodeContents(host); r.collapse(at === 0); }
		var s = window.getSelection();
		s.removeAllRanges();
		s.addRange(r);
	}
	/** The text on each side of the caret; anything selected is dropped. */
	function around(host) {
		var r = window.getSelection().getRangeAt(0), out = [];
		[[host, 0, r.startContainer, r.startOffset], [r.endContainer, r.endOffset, host, host.childNodes.length]].forEach(function (p) {
			var x = document.createRange(), d = el('div');
			x.setStart(p[0], p[1]);
			x.setEnd(p[2], p[3]);
			d.appendChild(x.cloneContents());
			out.push(O.fromHtml(d).trim());
		});
		return out;
	}

	/* -- formatting -------------------------------------------------------------- */
	function format(host, what) {
		if (what !== 'link') { document.execCommand('styleWithCSS', false, false); document.execCommand(what); return; }
		var s = window.getSelection();
		if (!s.rangeCount || !host.contains(s.anchorNode)) { return; }
		var keep = s.getRangeAt(0).cloneRange(), on = s.anchorNode.parentElement.closest('a');
		askFor('Web address for the link. Leave it empty for no link.', on ? on.href : 'https://').then(function (url) {
			if (url === null) { return; }
			host.focus();
			s.removeAllRanges();
			s.addRange(keep);
			if (on) { s.selectAllChildren(on); }
			if (/^https?:\/\/[^\s)]+\.[^\s)]+$/.test(url)) {
				if (s.isCollapsed) { document.execCommand('insertHTML', false, O.inline('[link](' + url + ')')); } else { document.execCommand('createLink', false, url); }
			} else { document.execCommand('unlink'); }
			host.dispatchEvent(new Event('input', { bubbles: true }));
		});
	}
	/** A one-line question in a dialog. Resolves to null when left. */
	function askFor(label, value) {
		return new Promise(function (done) {
			var d = el('dialog', 'bl-dialog'), f = el('form'), l = el('label', 'bl-field'), i = el('input'), row = el('div', 'bl-head-row');
			var no = el('button', 'bl-btn', 'Go back'), yes = el('button', 'bl-btn bl-btn-go', 'Set');
			l.appendChild(el('span', '', label));
			i.type = 'text';
			i.value = value || '';
			no.type = 'button';
			no.onclick = function () { d.close(); };
			f.onsubmit = function (e) { e.preventDefault(); d.close('set'); };
			l.appendChild(i);
			row.append(no, yes);
			f.append(l, row);
			d.appendChild(f);
			d.addEventListener('close', function () { done(d.returnValue === 'set' ? i.value.trim() : null); d.remove(); });
			document.body.appendChild(d);
			d.showModal();
			i.select();
		});
	}

	/** Pasted content as { text } for one line, or { many } in the importer's format. */
	function pasted(e) {
		var c = e.clipboardData, html = c.getData('text/html'), text = c.getData('text/plain').replace(/\r/g, '');
		if (html) {
			var body = new DOMParser().parseFromString(html, 'text/html').body;
			var all = O.lines(body);
			if (all.split('\n').filter(function (l) { return l.trim(); }).length > 1) { return { many: all }; }
			if (all) { return { text: O.fromHtml(body).trim() }; }
		}
		return text.trim().indexOf('\n') >= 0 ? { many: text } : { text: text.replace(/\s+/g, ' ') };
	}

	/**
	 * Makes an element a line of rich text.
	 * o: value, label, input(text), many(text) for a paste of several lines
	 */
	function rich(host, o) {
		host.contentEditable = 'true';
		host.setAttribute('role', 'textbox');
		host.setAttribute('aria-multiline', 'true');
		host.setAttribute('aria-label', o.label || 'Text');
		host.spellcheck = true;
		host.innerHTML = O.inline(o.value || '');
		host.addEventListener('input', function () { if (!host.textContent.trim()) { host.textContent = ''; } o.input(read(host)); });
		host.addEventListener('keydown', function (e) {
			var k = (e.ctrlKey || e.metaKey) && !e.altKey && { b: 'bold', i: 'italic', k: 'link' }[e.key.toLowerCase()];
			if (k) { e.preventDefault(); format(host, k); }
			if (e.key === 'Enter' && !e.defaultPrevented && !o.enter) { e.preventDefault(); }
		});
		host.addEventListener('drop', function (e) { e.preventDefault(); });
		host.addEventListener('paste', function (e) {
			e.preventDefault();
			e.stopPropagation();
			var p = pasted(e);
			if (p.many && o.many) { o.many(p.many); return; }
			document.execCommand('insertHTML', false, O.inline(p.text !== undefined ? p.text : p.many.replace(/\s+/g, ' ')));
		});
		return host;
	}

	/**
	 * A table as a grid. Tab walks the cells and adds a row at the end; a block copied
	 * from a spreadsheet fills cells from where it is pasted.
	 * o: value, input(text), fixed to leave out adding and removing
	 */
	function table(host, o) {
		var t = O.table(o.value) || { head: ['', ''], rows: [['', '']] };
		var at = [0, 0];
		function all() { return [t.head].concat(t.rows); }
		function tell() { o.input(O.tableText(t)); }
		function go(r, c) { var x = host.querySelector('[data-r="' + r + '"][data-c="' + c + '"]'); if (x) { setCaret(x, -1); } }
		function draw(focus) {
			host.textContent = '';
			var wrap = el('div', 'bl-scroll'), g = el('table', 'bl-grid-table'), b = el('tbody');
			all().forEach(function (cells, r) {
				var tr = el('tr');
				cells.forEach(function (text, c) {
					var td = el(r ? 'td' : 'th'), d = el('div', 'bl-cell');
					d.dataset.r = r;
					d.dataset.c = c;
					rich(d, {
						value: text, label: (r ? 'Row ' + r : 'Heading') + ', column ' + (c + 1),
						input: function (v) { all()[r][c] = v; tell(); },
						many: function (v) { fill(r, c, v); }
					});
					d.addEventListener('focus', function () { at = [r, c]; });
					d.addEventListener('keydown', function (e) {
						var wide = t.head.length, n = r * wide + c + (e.shiftKey ? -1 : 1);
						if (e.key === 'Tab') {
							if (n < 0 || (n >= wide * all().length && o.fixed)) { return; }
							e.preventDefault();
							e.stopPropagation();
							if (n >= wide * all().length) { t.rows.push(t.head.map(function () { return ''; })); draw(); tell(); }
							go(Math.floor(n / wide), n % wide);
						} else if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); go(r + (e.shiftKey ? -1 : 1), c); }
					});
					td.appendChild(d);
					tr.appendChild(td);
				});
				b.appendChild(tr);
			});
			g.appendChild(b);
			wrap.appendChild(g);
			host.appendChild(wrap);
			if (!o.fixed) {
				var bar = el('div', 'bl-head-row bl-grid-tools');
				[['Add row', function () { t.rows.splice(at[0], 0, t.head.map(function () { return ''; })); at[0]++; }],
					['Add column', function () { all().forEach(function (r) { r.splice(at[1] + 1, 0, ''); }); at[1]++; }],
					['Remove row', function () { if (at[0] && t.rows.length > 1) { t.rows.splice(at[0] - 1, 1); at[0] = Math.min(at[0], t.rows.length); } }],
					['Remove column', function () { if (t.head.length > 2) { all().forEach(function (r) { r.splice(at[1], 1); }); at[1] = Math.min(at[1], t.head.length - 1); } }]
				].forEach(function (x) {
					var k = el('button', 'bl-btn bl-btn-small', x[0]);
					k.type = 'button';
					k.onclick = function () { x[1](); draw(true); tell(); };
					bar.appendChild(k);
				});
				host.appendChild(bar);
			}
			if (focus) { go(at[0], at[1]); }
		}
		function fill(r, c, text) {
			var grid = text.indexOf('|') === 0 ? O.table(text) : null;
			var rows = grid ? [grid.head].concat(grid.rows) : text.split('\n').filter(function (l) { return l.trim(); }).map(function (l) { return l.split('\t'); });
			rows.forEach(function (cells, i) {
				if (r + i > t.rows.length) { if (o.fixed) { return; } t.rows.push(t.head.map(function () { return ''; })); }
				cells.forEach(function (v, j) {
					if (c + j >= t.head.length) { if (o.fixed) { return; } all().forEach(function (x) { x.push(''); }); }
					all()[r + i][c + j] = v.trim();
				});
			});
			draw(true);
			tell();
		}
		draw();
		return { focus: function () { go(0, 0); } };
	}

	/* -- showing a comparison; bl_diff() in _ballot_head.tpl is the twin ----------------- */
	function words(runs) {
		return runs.map(function (r) {
			var s = O.table(r.s) ? show(r.s) : O.esc(r.s);
			return r.t === '=' ? s : (r.t === '-' ? '<del>' + s + '</del>' : '<ins>' + s + '</ins>');
		}).join('');
	}
	/** Cells already in HTML. */
	function grid(head, rows) {
		var row = function (cells, tag) { return '<tr>' + cells.map(function (x) { return '<' + tag + '>' + x + '</' + tag + '>'; }).join('') + '</tr>'; };
		return '<div class="bl-scroll"><table class="bl-grid-table"><thead>' + row(head, 'th') + '</thead><tbody>' + rows.map(function (r) { return row(r, 'td'); }).join('') + '</tbody></table></div>';
	}
	function diff(d) {
		return d.table ? grid(d.table.head.map(words), d.table.rows.map(function (r) { return r.cells.map(words); })) : words(d.diff);
	}
	function show(text) {
		var t = O.table(text), cells = function (r) { return r.map(function (c) { return O.inline(c); }); };
		return t ? grid(cells(t.head), t.rows.map(cells)) : O.inline(text);
	}

	/** Adds bold, italic and link buttons to bar. target() is the field they act on, or null. */
	function formatButtons(bar, target) {
		[['bold', 'Bold'], ['italic', 'Italic'], ['link', 'Link']].forEach(function (x) {
			var b = el('button', 'bl-btn bl-btn-small', x[1]);
			b.type = 'button';
			b.onmousedown = function (e) { e.preventDefault(); };
			b.onclick = function () { var host = target(); if (host) { format(host, x[0]); } };
			bar.appendChild(b);
		});
	}

	window.CorporaField = { el: el, caretAt: caretAt, setCaret: setCaret, around: around, format: format, formatButtons: formatButtons, rich: rich, table: table, diff: diff, show: show };
})();
