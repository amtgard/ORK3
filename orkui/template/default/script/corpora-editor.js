/* The corpora outline editor. Each provision is a row: its number, which the
   outline works out, and its words. Structure edits are the pure functions of
   corpora-outline.js; this file draws the list, keeps the caret, history and
   selection, and saves. The server renumbers and checks every save. */
(function () {
	'use strict';
	var O = window.Outline, F = window.CorporaField, E = window.BlOutline;
	var list = document.getElementById('ce-list');
	if (!E || !list) { return; }
	var el = F.el, $ = function (id) { return document.getElementById(id); };
	var blocks = O.load(E.nodes), numbered = O.number(blocks);
	var rows = {};                       // block id => { row, num, text, said }
	var here = null;                     // id of the block being worked on
	var picked = null;                   // [from id, to id] while whole rows are selected
	var past = [], future = [], typing = null, typeTimer;
	var revision = E.revision, saving = false, dirty = false, stopped = false, timer;
	var problems = E.problems.map(function (p) { return { id: blocks[p.index].id, cite: p.cite, level: p.level, text: p.text }; });
	var status = $('ce-status'), leaveTab = false;

	function indexIn(list, id) { for (var i = 0; i < list.length; i++) { if (list[i].id === id) { return i; } } return -1; }
	function indexOf(id) { return indexIn(blocks, id); }
	function name(n) {
		if (n.kind === 'article') { return n.marker ? 'Article ' + n.marker : n.label; }
		if (n.kind === 'section') { return 'Section ' + n.marker; }
		return n.kind === 'item' ? n.marker + '.' : (n.kind === 'table' ? 'Table' : 'Text');
	}

	/* -- drawing ------------------------------------------------------------------ */
	function build(b) {
		var r = { row: el('div', 'ce-row'), num: el('button', 'ce-num'), text: el('div', 'ce-text'), said: b.text, kind: b.kind };
		r.row.dataset.id = b.id;
		r.num.type = 'button';
		r.num.draggable = true;
		r.row.append(r.num, r.text);
		if (b.kind === 'table') { F.table(r.text, { value: b.text, input: function (v) { typed(b.id, v); } }); } else {
			F.rich(r.text, { value: b.text, enter: true, input: function (v) { typed(b.id, v); }, many: function (v) { paste(b.id, v); } });
		}
		return r;
	}
	function draw() {
		numbered = O.number(blocks);
		var keep = {}, bad = {};
		problems.forEach(function (p) { if (p.level !== 'info') { bad[p.id] = 1; } });
		numbered.forEach(function (n, i) {
			keep[n.id] = 1;
			var r = rows[n.id];
			if (r && (r.kind === 'table') !== (n.kind === 'table')) { r.row.remove(); r = null; }
			if (r && r.said !== n.text) {
				if (n.kind === 'table') { r.row.remove(); r = null; } else { r.text.innerHTML = O.inline(n.text); r.said = n.text; }
			}
			r = rows[n.id] = r || build(n);
			r.kind = n.kind;
			if (list.children[i] !== r.row) { list.insertBefore(r.row, list.children[i] || null); }
			var cls = 'ce-row ce-' + n.kind + (bad[n.id] ? ' is-bad' : '');
			if (r.cls !== cls) { r.row.className = r.cls = cls; }
			r.row.style.setProperty('--d', Math.max(0, n.depth - 2));
			var said = name(n);
			if (r.num.textContent !== said) { r.num.textContent = said; }
			if (r.cite !== n.cite) {
				r.cite = n.cite;
				r.num.title = n.cite + ': click to select, drag to move';
				r.num.setAttribute('aria-label', 'Select ' + n.cite);
				if (n.kind !== 'table') { r.text.setAttribute('aria-label', n.cite); }
			}
			r.text.dataset.hint = n.kind === 'article' && n.label ? 'Title, if it has one' : n.kind === 'article' || n.kind === 'section' ? 'Title' : (n.kind === 'item' ? 'Type the provision' : 'Type text without a number');
		});
		Object.keys(rows).forEach(function (id) { if (!keep[id]) { rows[id].row.remove(); delete rows[id]; } });
		paintPicked();
		outline();
		tools();
	}
	function focus(i, caret) {
		var b = blocks[Math.max(0, Math.min(i, blocks.length - 1))], r = rows[b.id];
		here = b.id;
		if (b.kind === 'table') { var c = r.text.querySelector('.bl-cell'); if (c) { F.setCaret(c, caret); } } else { F.setCaret(r.text, caret); }
		clear(r.row);
		tools();
	}
	/** Scrolls a row out from behind the sticky toolbar. */
	function clear(row) {
		var top = $('ce-bar').getBoundingClientRect().bottom + 8, box = row.getBoundingClientRect();
		if (box.top < top) { window.scrollBy(0, box.top - top); } else if (box.bottom > window.innerHeight - 20) { window.scrollBy(0, Math.min(box.top - top, box.bottom - window.innerHeight + 60)); }
	}

	/* -- history: lists of unchanged blocks, so a step costs little ----------------- */
	function keep(stack, caret) { stack.push({ blocks: blocks, here: here, caret: caret }); }
	function remember() {
		var i = indexOf(here), r = rows[here], c = r && i >= 0 && blocks[i].kind !== 'table' ? F.caretAt(r.text) : null;
		keep(past, c ? c.from : -1);
		if (past.length > 300) { past.shift(); }
		future = [];
	}
	function step(from, to) {
		if (!from.length) { return; }
		keep(to, -1);
		var s = from.pop();
		blocks = s.blocks;
		typing = null;
		picked = null;
		draw();
		focus(Math.max(0, indexOf(s.here)), s.caret);
		touched();
	}
	function undo() { step(past, future); }
	function redo() { step(future, past); }

	/** Takes an edited list, or does nothing when the edit changed nothing. */
	function take(next, i, caret) {
		if (!next || next === blocks) { return false; }
		remember();
		typing = null;
		blocks = next;
		draw();
		if (i !== undefined) { focus(i, caret === undefined ? -1 : caret); }
		touched();
		return true;
	}

	/* -- typing ----------------------------------------------------------------------- */
	function typed(id, text) {
		var i = indexOf(id);
		if (i < 0) { return; }
		if (typing !== id) { here = id; remember(); typing = id; }
		clearTimeout(typeTimer);
		typeTimer = setTimeout(function () { typing = null; }, 900);
		blocks = blocks.slice();
		blocks[i] = O.change(blocks[i], { text: text });
		rows[id].said = text;
		numbered[i].text = text;
		if (blocks[i].kind === 'article' || blocks[i].kind === 'section') { outline(); }
		touched();
	}
	list.addEventListener('input', function (e) {
		if (e.data !== ' ' || !e.target.classList.contains('ce-text')) { return; }
		var id = +e.target.parentElement.dataset.id, i = indexOf(id), side = F.around(e.target);
		if (side[0].length > 16) { return; }
		var next = O.typed(blocks, i, side[0]);
		if (next) {
			if (side[1]) { next = next.slice(); next[i] = O.change(next[i], { text: side[1] }); }
			take(next, i, 0);
		}
	});

	/* -- keys --------------------------------------------------------------------------- */
	list.addEventListener('keydown', function (e) {
		var row = e.target.closest('.ce-row');
		if (!row) { return; }
		var i = indexOf(+row.dataset.id), cmd = e.ctrlKey || e.metaKey, key = e.key;
		if (key === 'Escape') { leaveTab = true; if (picked) { pick(null); } return; }
		if (e.target.classList.contains('ce-num')) { onNumber(e, i); return; }
		if (key === 'Tab' && leaveTab) { leaveTab = false; return; }
		if (key !== 'Shift') { leaveTab = false; }
		if (e.altKey && (key === 'ArrowUp' || key === 'ArrowDown')) { e.preventDefault(); moveBy(key === 'ArrowUp' ? -1 : 1); return; }
		if (blocks[i].kind === 'table') { return; }
		var host = e.target, c = F.caretAt(host);
		if (key === 'Tab') { e.preventDefault(); indent(e.shiftKey ? -1 : 1); return; }
		if (cmd || e.altKey || !c) { return; }
		var side, r;
		if (key === 'Enter') {
			e.preventDefault();
			if (e.isComposing) { return; }
			side = F.around(host);
			if (e.shiftKey) { r = O.addText(blocks, i, 'para', side[1]); r[0] = r[0].slice(); r[0][i] = O.change(r[0][i], { text: side[0] }); } else { r = O.enter(blocks, i, side[0], side[1]); }
			if (!take(r[0], r[1], r[2])) { focus(r[1], r[2]); }
		} else if (key === 'Backspace' && c.to === 0) {
			e.preventDefault();
			r = O.backspace(blocks, i);
			if (!take(r[0], r[1], r[2]) && i) { focus(i - 1, -1); }
		} else if (key === 'Delete' && c.from === c.all && i + 1 < blocks.length && blocks[i + 1].kind !== 'table' && O.endOf(blocks, i + 1) === i + 2) {
			e.preventDefault();
			var next = O.remove(blocks, i + 1, i + 1)[0].slice(), at = O.plain(blocks[i].text).length;
			next[i] = O.change(next[i], { text: (blocks[i].text + ' ' + blocks[i + 1].text).trim() });
			take(next, i, at);
		} else if ((key === 'ArrowUp' || key === 'ArrowDown') && !e.shiftKey) {
			var up = key === 'ArrowUp', s = window.getSelection().getRangeAt(0).getClientRects()[0], box = host.getBoundingClientRect();
			var edge = !s || (up ? s.top < box.top + 14 : s.bottom > box.bottom - 14), to = i + (up ? -1 : 1);
			if (edge && blocks[to]) { e.preventDefault(); focus(to, up ? -1 : Math.min(c.from, O.plain(blocks[to].text).length)); }
		}
	});
	document.addEventListener('keydown', function (e) {
		if (!(e.ctrlKey || e.metaKey) || e.altKey || !$('ce').contains(e.target) || /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.nodeName)) { return; }
		var k = e.key.toLowerCase();
		if (k === 'z') { e.preventDefault(); if (e.shiftKey) { redo(); } else { undo(); } } else if (k === 'y') { e.preventDefault(); redo(); } else if (k === 's') { e.preventDefault(); save(); } else if (k === ']') { e.preventDefault(); indent(1); } else if (k === '[') { e.preventDefault(); indent(-1); }
	});

	/* -- whole rows ------------------------------------------------------------------------- */
	function range() {
		if (!picked) { var i = indexOf(here); return i < 0 ? null : [i, i]; }
		var a = indexOf(picked[0]), b = indexOf(picked[1]);
		return a < 0 || b < 0 ? null : [Math.min(a, b), Math.max(a, b)];
	}
	function pick(from, to) {
		picked = from ? [from, to || from] : null;
		if (from) { here = to || from; }
		paintPicked();
		tools();
	}
	function paintPicked() {
		var r = picked && range(), end = r ? O.cover(blocks, r[0], r[1]) : -1;
		blocks.forEach(function (b, i) { if (rows[b.id]) { rows[b.id].row.classList.toggle('is-picked', !!r && i >= r[0] && i <= end); } });
	}
	function onNumber(e, i) {
		var key = e.key, down = key === 'ArrowDown' ? 1 : (key === 'ArrowUp' ? -1 : 0);
		if (down && e.altKey) { moveBy(down); } else if (down) {
			var b = blocks[i + down];
			if (!b) { return; }
			pick(e.shiftKey && picked ? picked[0] : b.id, b.id);
			rows[b.id].num.focus();
		} else if (key === 'ArrowRight' || key === 'ArrowLeft') { indent(key === 'ArrowRight' ? 1 : -1); } else if (key === 'Tab' && picked) { indent(e.shiftKey ? -1 : 1); } else if (key === 'Delete' || key === 'Backspace') { removePicked(); } else { return; }
		e.preventDefault();
	}
	list.addEventListener('click', function (e) {
		var b = e.target.closest('.ce-num');
		if (!b) { return; }
		var id = +b.parentElement.dataset.id;
		pick(e.shiftKey && picked ? picked[0] : id, id);
		b.focus();
	});
	list.addEventListener('focusin', function (e) {
		if (e.target.classList.contains('ce-num')) { return; }
		here = +e.target.closest('.ce-row').dataset.id;
		if (picked) { pick(null); }
		tools();
	});
	document.addEventListener('copy', function (e) {
		if (!picked || !document.activeElement.classList.contains('ce-num')) { return; }
		var r = range(), end = O.cover(blocks, r[0], r[1]), low = numbered[r[0]].depth;
		e.clipboardData.setData('text/plain', numbered.slice(r[0], end + 1).map(function (n) {
			var pad = '    '.repeat(Math.max(0, n.depth - Math.max(2, low)));
			return n.kind === 'table' ? n.text : pad + (n.kind === 'para' ? '' : name(n) + (n.kind === 'item' ? ' ' : ': ')) + n.text;
		}).join('\n'));
		e.preventDefault();
	});
	/** Keeps the selection, or the caret, on what was just moved. */
	function again(next, at) {
		var held = picked, active = document.activeElement, onNum = active && active.classList.contains('ce-num');
		var i = indexOf(here), c = rows[here] && blocks[i].kind !== 'table' ? F.caretAt(rows[here].text) : null;
		if (next === blocks) { return; }
		take(next);
		if (held) { pick(held[0], held[1]); }
		if (onNum && rows[here]) { rows[here].num.focus(); clear(rows[here].row); } else { focus(at === undefined ? indexOf(here) : at, c ? c.from : -1); if (held) { pick(held[0], held[1]); } }
	}
	function indent(by) { var r = range(); if (r) { again(O.shift(blocks, r[0], r[1], by)); } }
	function moveBy(dir) { var r = range(); if (r) { again(O.move(blocks, r[0], r[1], dir)[0]); } }
	function removePicked() {
		var r = range();
		if (!r) { return; }
		var end = O.cover(blocks, r[0], r[1]), out = O.remove(blocks, r[0], end), n = end - r[0] + 1;
		picked = null;
		take(out[0], out[1], -1);
		note(n + (n === 1 ? ' provision' : ' provisions') + ' removed. Undo brings ' + (n === 1 ? 'it' : 'them') + ' back.');
	}

	/* -- dragging by the number --------------------------------------------------------------- */
	var drag = null, line = el('div', 'ce-drop');
	list.addEventListener('dragstart', function (e) {
		var b = e.target.closest && e.target.closest('.ce-num');
		if (!b) { return; }
		var id = +b.parentElement.dataset.id, r = picked && range(), i = indexOf(id);
		if (!r || i < r[0] || i > O.cover(blocks, r[0], r[1])) { pick(id); }
		drag = { at: null };
		e.dataTransfer.effectAllowed = 'move';
		e.dataTransfer.setData('text/plain', '');
	});
	list.addEventListener('dragover', function (e) {
		var row = drag && e.target.closest('.ce-row');
		if (!row) { return; }
		e.preventDefault();
		var i = indexOf(+row.dataset.id), box = row.getBoundingClientRect(), r = range();
		var at = e.clientY > box.top + box.height / 2 ? i + 1 : i, top = blocks[r[0]];
		var depth = top.depth < 2 ? top.depth : Math.max(O.loose(top) ? 1 : 2, 2 + Math.round((e.clientX - list.getBoundingClientRect().left - 40) / 22));
		var up = at - 1;
		while (up >= 0 && O.loose(blocks[up])) { up--; }
		if (top.depth >= 2) { depth = Math.min(depth, Math.max(2, (up < 0 ? 0 : blocks[up].depth) + 1)); }
		drag.at = at;
		drag.depth = depth;
		line.style.marginLeft = Math.max(0, depth - 2) * 22 + 'px';
		list.insertBefore(line, list.querySelectorAll('.ce-row')[at] || null);
	});
	list.addEventListener('drop', function (e) {
		if (!drag || drag.at === null) { return; }
		e.preventDefault();
		var r = range(), d = drag;
		line.remove();
		drag = null;
		again(O.place(blocks, r[0], r[1], d.at, blocks[r[0]].depth === d.depth ? undefined : d.depth)[0]);
	});
	document.addEventListener('dragend', function () { drag = null; line.remove(); });

	/* -- pasting more than a line ---------------------------------------------------------------- */
	function paste(id, text) {
		note('Reading what you pasted');
		var d = new FormData();
		d.append('kingdom_id', E.kingdom);
		d.append('text', text);
		window.BlSend('corpora_read', d).then(function (r) {
			var i = indexOf(id);
			if (i < 0 || !r.nodes.length) { note('Nothing in that could be read as text.'); return; }
			var out = O.insert(blocks, i, r.nodes);
			take(out[0], out[1], -1);
			note(r.nodes.length + (r.nodes.length === 1 ? ' provision' : ' provisions') + ' added. ' + r.warnings.slice(0, 2).join(' ') + ' Undo takes them out.');
		}).catch(function (err) { note(err.message); });
	}

	/* -- toolbar -------------------------------------------------------------------------------------- */
	var kind = $('ce-kind'), number = $('ce-number'), style = $('ce-style');
	function tools() {
		var i = indexOf(here), n = numbered[i];
		if (!n) { return; }
		kind.value = n.kind;
		kind.disabled = n.kind === 'table';
		if (document.activeElement !== number) { number.value = n.kind === 'article' && !n.marker ? n.label : n.marker; }
		number.disabled = O.loose(n);
		style.disabled = n.kind !== 'item';
		style.value = n.kind === 'item' ? n.style : 'num';
		$('ce-where').textContent = picked ? (function (r) { var c = O.cover(blocks, r[0], r[1]) - r[0] + 1; return c + ' selected'; })(range()) : n.cite;
		$('ce-undo').disabled = !past.length;
		$('ce-redo').disabled = !future.length;
	}
	kind.onchange = function () { var i = indexOf(here); if (!take(O.become(blocks, i, kind.value), i, -1)) { tools(); note('That needs something above it first.'); } };
	style.onchange = function () { var i = indexOf(here); take(O.restyle(blocks, i, style.value), i, -1); };
	number.addEventListener('change', function () {
		var i = indexOf(here), next = O.setNumber(blocks, i, number.value);
		if (next === null) { note('"' + number.value + '" is not a number in this list.'); tools(); } else { take(next); tools(); }
	});
	number.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); number.blur(); focus(indexOf(here), -1); } });
	var acts = {
		undo: undo, redo: redo, outdent: function () { indent(-1); }, indent: function () { indent(1); }, up: function () { moveBy(-1); }, down: function () { moveBy(1); }, remove: removePicked,
		renumber: function () {
			var n = blocks.filter(function (b) { return b.num; }).length;
			if (!n) { note('Every list already counts without gaps.'); return; }
			window.BlAsk('Close the gaps in ' + n + (n === 1 ? ' place' : ' places') + '? What follows each one is renumbered.', null, 'Renumber').then(function (yes) { if (yes) { take(O.renumber(blocks, null)); } });
		},
		section: function () { add(1); }, article: function () { add(0); },
		item: function () { var i = indexOf(here), j = O.endOf(blocks, i), b = blocks[i]; var d = Math.max(2, O.loose(b) ? 2 : b.depth); after(j, O.block({ depth: d, style: b.kind === 'item' ? b.style : '' })); },
		text: function () { var r = O.addText(blocks, indexOf(here), 'para', ''); take(r[0], r[1], 0); },
		table: function () { var r = O.addText(blocks, indexOf(here), 'table', O.tableText({ head: ['', ''], rows: [['', '']] })); take(r[0], r[1], 0); }
	};
	function after(j, b) { take(blocks.slice(0, j).concat(b, blocks.slice(j)), j, 0); }
	/** A new article or section after the one being worked in. */
	function add(depth) {
		var i = indexOf(here);
		while (i > 0 && (O.loose(blocks[i]) || blocks[i].depth > depth)) { i--; }
		after(O.endOf(blocks, i), O.block({ kind: depth ? 'section' : 'article', depth: depth }));
	}
	$('ce-bar').addEventListener('mousedown', function (e) { if (e.target.closest('button')) { e.preventDefault(); } });
	$('ce-bar').addEventListener('click', function (e) {
		var b = e.target.closest('button');
		if (!b) { return; }
		var i = indexOf(here), r = rows[here];
		if (b.dataset.f) {
			var host = r && (blocks[i].kind === 'table' ? document.activeElement.closest('.bl-cell') : r.text);
			if (!host) { return; }
			if (!host.contains(document.activeElement)) { host.focus(); }
			F.format(host, b.dataset.f);
		} else if (b.dataset.do) { var m = b.closest('details'); if (m) { m.open = false; } acts[b.dataset.do](); }
	});
	document.addEventListener('click', function (e) { var m = $('ce-more'); if (m.open && !m.contains(e.target)) { m.open = false; } });

	/* -- side panels ------------------------------------------------------------------------------------- */
	var nav = $('ce-nav'), navSaid = '';
	function outline() {
		var heads = numbered.filter(function (n) { return n.kind === 'article' || n.kind === 'section'; });
		var said = heads.map(function (n) { return n.id + n.cite + n.text; }).join('\n');
		if (said === navSaid) { return; }
		navSaid = said;
		nav.textContent = '';
		heads.forEach(function (n) {
			var li = el('li', 'ce-nav-' + n.kind), b = el('button', '', name(n) + (n.text ? ': ' + O.plain(n.text) : ''));
			b.type = 'button';
			b.onclick = function () { focus(indexOf(n.id), -1); };
			li.appendChild(b);
			nav.appendChild(li);
		});
	}
	function panel() {
		var box = $('ce-problems'), icon = { block: 'fa-times-circle', warn: 'fa-exclamation-triangle', moved: 'fa-random', info: 'fa-info-circle' }, rank = { block: 0, moved: 1, warn: 2, info: 3 };
		var moved = problems.filter(function (p) { return p.level === 'moved'; });
		$('ce-follow').hidden = !moved.length;
		box.textContent = '';
		if (!problems.length) { box.appendChild(el('li', 'bl-empty', 'Nothing to look at.')); return; }
		problems.slice().sort(function (a, b) { return rank[a.level] - rank[b.level]; }).slice(0, 60).forEach(function (p) {
			var li = el('li', 'bl-check-' + (p.level === 'moved' ? 'warn' : p.level)), i = el('i', 'fas ' + icon[p.level]), b = el('button', '', p.cite + ': ' + p.text);
			i.setAttribute('aria-hidden', 'true');
			b.type = 'button';
			b.onclick = function () { var at = indexOf(p.id); if (at >= 0) { focus(at, -1); } };
			li.append(i, b);
			box.appendChild(li);
		});
		if (problems.length > 60) { box.appendChild(el('li', 'bl-empty', (problems.length - 60) + ' more')); }
	}
	$('ce-follow').onclick = function () {
		var moved = problems.filter(function (p) { return p.level === 'moved'; }), said = {}, ids = [];
		moved.forEach(function (p) { if (!said[p.id]) { said[p.id] = []; ids.push(p.id); } said[p.id].push(p.text); });
		window.BlAsk('Update these references? Untick any you have already corrected by hand.', ids.map(function (id) { return moved.filter(function (p) { return p.id === id; })[0].cite + ': ' + said[id].join(' '); }), 'Update them', true).then(function (on) {
			if (on) { save({ follow: 1, keep: ids.filter(function (id, i) { return on.indexOf(i) < 0; }) }).catch(function () { /* said on the page */ }); }
		});
	};

	/* -- saving --------------------------------------------------------------------------------------------- */
	function note(text) { $('ce-note').textContent = text; }
	var edits = 0, waiting = null; // what was asked of save() while it was busy
	function touched() {
		dirty = true;
		edits++;
		if (stopped) { return; }
		status.textContent = 'Not saved';
		clearTimeout(timer);
		timer = setTimeout(save, 1500);
	}
	/** o.follow also updates references to what was renumbered, but for the blocks (by id) in o.keep. */
	function save(o) {
		o = o || waiting || {};
		clearTimeout(timer);
		if (stopped && !o.force) { return Promise.reject(new Error('stopped')); }
		if (saving) { waiting = o; timer = setTimeout(save, 500); return Promise.reject(new Error('busy')); }
		saving = true;
		waiting = null;
		var sent = blocks, at = edits, d = new FormData();
		status.textContent = 'Saving';
		d.append('document_id', E.id);
		d.append('revision', revision);
		d.append('blocks', JSON.stringify(O.pack(sent)));
		if (o.force) { d.append('force', '1'); }
		if (o.follow) { d.append('follow', '1'); o.keep.map(indexOf).forEach(function (i) { if (i >= 0) { d.append('keep[]', i); } }); }
		return window.BlSend('outline_save', d).then(function (r) {
			saving = false;
			stopped = false;
			revision = r.revision;
			problems = r.problems.map(function (p) { return { id: sent[p.index].id, cite: p.cite, level: p.level, text: p.text }; });
			if (o.follow) {
				var fresh = {}, was = O.number(sent);
				sent.forEach(function (b, i) { fresh[b.id] = { text: r.texts[i], was: was[i].cite }; });
				remember();
				blocks = blocks.map(function (b, i) { var f = fresh[b.id]; return f ? O.change(b, { was: f.was, text: f.text !== undefined && b.text === sent[indexIn(sent, b.id)].text ? f.text : b.text }) : b; });
				note(Object.keys(r.texts).length + ' updated.');
			}
			dirty = edits !== at;
			status.textContent = dirty ? 'Not saved' : 'Saved';
			if (dirty) { timer = setTimeout(save, 1500); }
			draw();
			panel();
		}).catch(function (err) {
			saving = false;
			status.textContent = 'Not saved';
			if (err.code === 9) { // BallotRefusal::CONFLICT
				stopped = true;
				return window.BlAsk('Someone else changed this draft since you opened it. Replace their version with yours?', ['Go back keeps both for now: copy what you need, then reload to see theirs.'], 'Replace theirs').then(function (yes) {
					if (yes) { return save(Object.assign({}, o, { force: 1 })); }
					note('Saving is off until you reload.');
				});
			}
			note(err.message);
			throw err;
		});
	}
	$('ce-save').onclick = function () { save().catch(function () { /* said on the page */ }); };
	$('ce-review').onclick = function () { save().then(function () { if (dirty) { return; } window.location.href = window.BlConfig.uir + 'Ballot/corpora/' + E.kingdom + '/' + E.id; }).catch(function () { /* said on the page */ }); };
	window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); } });

	here = blocks[0].id;
	draw();
	panel();
	if (blocks.length < 4) { focus(0, -1); }
})();
