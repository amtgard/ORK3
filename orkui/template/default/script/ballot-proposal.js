/* The corpora proposal builder: find a provision, choose what happens to it,
   write the words, and see the change and its checks as they will be read.
   The server owns the numbering, the comparison and the checks; this file only
   draws what it sends back. bl_changes() in _ballot_head.tpl is the read-only twin. */
(function () {
	'use strict';
	var P = window.BlProposal;
	var form = document.getElementById('bl-proposal');
	if (!P || !form) { return; }
	var nodes = P.nodes.map(function (n) { return { cite: n[0], text: n[1], depth: n[2], kind: n[3] }; });
	var byCite = {};
	nodes.forEach(function (n, i) { n.at = i; byCite[n.cite] = n; });
	var changes = P.changes.slice();
	var box = document.getElementById('bl-changes');
	var found = document.getElementById('bl-found');
	var find = document.getElementById('bl-find');
	var saved = document.getElementById('bl-saved');
	var msg = form.querySelector('.bl-msg');
	var dirty = false, edits = 0, revision = P.revision, timer, seq = 0;

	var F = window.CorporaField, O = window.Outline, el = F.el;
	function html(tag, cls, inner) { var x = el(tag, cls); x.innerHTML = inner; return x; }

	/* -- finding ------------------------------------------------------------- */
	function snippet(text, words) {
		var at = words.length ? text.toLowerCase().indexOf(words[0]) : 0;
		var from = Math.max(0, at - 60);
		return (from ? '…' : '') + text.slice(from, from + 190) + (text.length > from + 190 ? '…' : '');
	}
	find.addEventListener('input', function () {
		var q = find.value.trim();
		found.textContent = '';
		found.hidden = q.length < 2;
		if (found.hidden) { return; }
		var words = q.toLowerCase().split(/\s+/);
		var cite = /^[IVXLC]+(\.|$)/.test(q);
		var hits = nodes.filter(function (n) {
			if (cite) { return n.cite === q || n.cite.indexOf(q + '.') === 0 || n.cite.indexOf(q) === 0; }
			var t = n.text.toLowerCase();
			return words.every(function (w) { return t.indexOf(w) >= 0; });
		});
		hits.slice(0, 25).forEach(function (n) {
			var li = el('li');
			li.appendChild(el('span', 'bl-cite', n.cite));
			li.appendChild(el('p', '', n.kind === 'table' ? 'Table: ' + O.table(n.text).head.join(', ') : snippet(O.plain(n.text), cite ? [] : words)));
			var row = el('div', 'bl-head-row');
			[['amend', 'Change it'], ['strike', 'Strike it'], ['insert_after', 'Add after it'], ['insert_under', 'Add under it']].forEach(function (o) {
				var b = el('button', 'bl-btn bl-btn-small', o[1]);
				b.type = 'button';
				b.onclick = function () { add(o[0], n); };
				row.appendChild(b);
			});
			li.appendChild(row);
			found.appendChild(li);
		});
		if (!hits.length) { found.appendChild(el('li', 'bl-empty', 'No provision matches. Try fewer words.')); }
		if (hits.length > 25) { found.appendChild(el('li', 'bl-empty', (hits.length - 25) + ' more. Add a word to narrow it.')); }
	});

	function add(op, n) {
		changes.push({ op: op, cite: n.cite, original: n.text, text: op === 'amend' ? n.text : '' });
		find.value = '';
		found.hidden = true;
		draw();
		touched();
		var last = box.querySelector('.bl-edit:last-child');
		(last.querySelector('input, [contenteditable]') || last).focus();
		last.scrollIntoView({ block: 'nearest' });
	}

	/* With no corpora on file the author quotes the wording. */
	document.querySelectorAll('#bl-add button').forEach(function (b) { b.onclick = function () { add(b.dataset.op, { cite: '', text: '' }); }; });
	function quoted(wrap, c) {
		var where = el('label', 'bl-field'), at = el('input');
		where.appendChild(el('span', '', 'Where in the corpora'));
		at.type = 'text';
		at.maxLength = 80;
		at.placeholder = 'Article II, Section 6';
		at.value = c.cite;
		at.oninput = function () { c.cite = at.value; touched(); };
		where.appendChild(at);
		wrap.appendChild(where);
		if (c.op === 'insert_after') { return; }
		var field = el('div', 'bl-field'), host = el('div', 'bl-rich');
		field.appendChild(el('span', '', 'Current wording'));
		field.appendChild(host);
		F.rich(host, { value: c.original, label: 'Current wording', input: function (v) { c.original = v; touched(); } });
		wrap.appendChild(field);
	}

	/** Whether pasted lines are numbered items or headings, not one paragraph that was wrapped. */
	function several(text) {
		return text.split('\n').filter(function (l) { return l.trim(); }).slice(1).some(function (l) {
			return /^\s*(#{1,6}\s|[-*•]\s|\*{0,2}(\(?([0-9]{1,3}|[a-z]|[ivxl]{2,6})[.)]\s|Section\s+\d+\s*([:.–—-]|$)|Article\s+[IVXLC]+\s*([:.–—-]|$)))/i.test(l);
		});
	}

	/* -- the changes ------------------------------------------------------------- */
	var verb = { amend: 'Change ', strike: 'Strike ', insert_after: 'Add after ', insert_under: 'Add under ' };
	function draw() {
		box.textContent = '';
		if (!changes.length) { box.appendChild(el('p', 'bl-empty', P.quoted ? 'Say what should change. Add as many places as the change touches.' : 'Find the provision you want to change, or the one your new text should follow.')); }
		changes.forEach(function (c, i) {
			var wrap = el('div', 'bl-edit');
			wrap.tabIndex = -1;
			var head = el('div', 'bl-item-row');
			head.appendChild(el('strong', '', P.quoted ? { amend: 'Change wording', strike: 'Strike wording', insert_after: 'Add something new' }[c.op] : verb[c.op] + c.cite));
			var rm = el('button', 'bl-icon');
			rm.type = 'button';
			rm.setAttribute('aria-label', 'Remove ' + (c.cite ? 'the change to ' + c.cite : 'this change'));
			rm.innerHTML = '<i class="fas fa-trash" aria-hidden="true"></i>';
			rm.onclick = function () { changes.splice(i, 1); draw(); touched(); };
			head.appendChild(rm);
			wrap.appendChild(head);
			var now = byCite[c.cite];
			if (now && now.text !== c.original) {
				var stale = el('div', 'bl-note bl-note-bad', 'The corpora has changed here since you wrote this. ');
				var fix = el('button', 'bl-btn bl-btn-small', 'Use the current text');
				fix.type = 'button';
				fix.onclick = function () { c.original = now.text; draw(); touched(); };
				stale.appendChild(fix);
				wrap.appendChild(stale);
			}
			if (P.quoted) { quoted(wrap, c); } else if (c.op !== 'amend') {
				wrap.appendChild(html('div', 'bl-provision bl-quote', F.show(c.original)));
			}
			if (c.op !== 'strike') {
				var said = c.op === 'amend' ? 'New wording' : 'Text to add';
				var field = el('div', 'bl-field');
				var host = el('div', 'bl-rich');
				var put = function (v) { c.text = v; touched(); };
				field.appendChild(el('span', '', said));
				field.appendChild(host);
				if (O.table(c.text)) { host.className = ''; F.table(host, { value: c.text, input: put }); } else {
					F.rich(host, { value: c.text, label: said + ', ' + c.cite, input: put, many: function (v) {
						var t = O.table(v.trim());
						if (t || v.indexOf('\t') > 0) { c.text = t ? O.tableText(t) : O.tableText(asTable(v)); draw(); touched(); return; }
						if (!P.quoted && several(v)) {
							window.BlAsk('That is several provisions, and each change here holds one. Nothing was pasted.', ['Paste the items one at a time, each as its own change.', 'Items cannot go inside a section that is itself new here. Ask an officer to put the full wording on the agenda instead.'], 'OK');
							return;
						}
						document.execCommand('insertHTML', false, O.inline(v.replace(/\s+/g, ' ').trim()));
					} });
					field.appendChild(marks(host, c, said));
				}
				wrap.appendChild(field);
			}
			wrap.appendChild(el('div', 'bl-live'));
			box.appendChild(wrap);
		});
	}
	function asTable(v) {
		var rows = v.trim().split('\n').map(function (l) { return l.split('\t'); });
		var wide = Math.max.apply(null, rows.map(function (x) { return x.length; }));
		rows.forEach(function (x) { while (x.length < wide) { x.push(''); } });
		return { head: rows[0], rows: rows.slice(1) };
	}
	function marks(host, c, said) {
		var bar = el('div', 'bl-head-row bl-grid-tools');
		[['bold', 'Bold'], ['italic', 'Italic'], ['link', 'Link']].forEach(function (x) {
			var b = el('button', 'bl-btn bl-btn-small', x[1]);
			b.type = 'button';
			b.onmousedown = function (e) { e.preventDefault(); };
			b.onclick = function () { if (document.activeElement !== host) { host.focus(); } F.format(host, x[0]); };
			bar.appendChild(b);
		});
		if (c.op !== 'amend') {
			var t = el('button', 'bl-btn bl-btn-small', 'Add a table instead');
			t.type = 'button';
			t.onclick = function () { c.text = O.tableText({ head: [c.text || 'Heading', ''], rows: [['', '']] }); draw(); touched(); };
			bar.appendChild(t);
		}
		return bar;
	}

	function live(described) {
		var spots = box.querySelectorAll('.bl-live');
		described.forEach(function (d, i) {
			var s = spots[i];
			if (!s) { return; }
			s.textContent = '';
			s.appendChild(el('p', 'bl-sub', d.instruction));
			var p = el('div', 'bl-provision');
			if (d.op === 'amend') {
				p.innerHTML = F.diff(d);
				s.appendChild(p);
			} else if (d.op === 'strike' && d.children.length) {
				p.appendChild(el('del', '', d.children.length + (d.children.length === 1 ? ' item' : ' items') + ' under it'));
				s.appendChild(p);
			}
		});
	}
	function checks(list) {
		var out = document.getElementById('bl-checks');
		var icon = { block: 'fa-times-circle', warn: 'fa-exclamation-triangle', info: 'fa-info-circle' };
		var rank = { block: 0, warn: 1, info: 2 };
		out.textContent = '';
		if (!list.length) { out.appendChild(el('p', 'bl-empty', 'Nothing to raise.')); return; }
		var ul = el('ul', 'bl-checks');
		list.slice().sort(function (a, b) { return rank[a.level] - rank[b.level]; }).forEach(function (c) {
			var li = el('li', 'bl-check-' + c.level);
			var i = el('i', 'fas ' + icon[c.level]);
			i.setAttribute('aria-hidden', 'true');
			li.appendChild(i);
			li.appendChild(el('span', '', c.text));
			ul.appendChild(li);
		});
		out.appendChild(ul);
	}

	/* -- saving --------------------------------------------------------------------- */
	function body() {
		var d = new FormData(form);
		d.append('proposal_id', form.dataset.id);
		d.append('kingdom_id', form.dataset.kingdom);
		d.append('revision', revision);
		if (P.quoted) { d.append('quoted', '1'); }
		d.append('changes', JSON.stringify(changes));
		return d;
	}
	function touched() {
		dirty = true;
		edits++;
		saved.textContent = 'Not saved';
		clearTimeout(timer);
		timer = setTimeout(function () {
			var mine = ++seq;
			window.BlSend('proposal_preview', body()).then(function (d) {
				if (mine === seq) { live(d.described); checks(d.checks); }
			}).catch(function () { /* the save reports trouble; a missed preview is redrawn on the next key */ });
		}, 450);
	}
	form.addEventListener('input', function (e) { if (e.target !== find && !box.contains(e.target)) { touched(); } });
	form.addEventListener('submit', function (e) { e.preventDefault(); });

	/* Someone else saved first: say so, and let this writer choose. */
	function send(action, force) {
		var d = body();
		if (force) { d.append('force', '1'); }
		return window.BlSend(action, d).catch(function (err) {
			if (err.code !== 9) { throw err; }
			return window.BlAsk('Someone else changed this proposal since you opened it. Replace their version with yours?', ['Go back keeps both for now: copy what you need, then reload to see theirs.'], 'Replace theirs').then(function (yes) {
				if (!yes) { throw err; }
				return send(action, true);
			});
		});
	}
	function save() {
		var at = edits;
		saved.textContent = 'Saving';
		return send('proposal_save').then(function (d) {
			revision = d.revision;
			document.querySelectorAll('form[data-bl=proposal_review] [name=revision]').forEach(function (i) { i.value = revision; });
			dirty = edits !== at;
			saved.textContent = dirty ? 'Not saved' : 'Saved';
			window.BlSay(msg, '');
			if (!dirty) { live(d.described); checks(d.checks); }
		}).catch(function (err) { saved.textContent = 'Not saved'; throw err; });
	}
	function trouble(err) { window.BlSay(msg, err.message); }
	document.getElementById('bl-save').onclick = function () { save().catch(trouble); };
	var submit = document.getElementById('bl-submit');
	if (submit) {
		submit.onclick = function () {
			window.BlAsk('Submit this to the corpora committee? You can edit it again only if they send it back.', null, 'Submit').then(function (yes) {
				if (!yes) { return; }
				save().then(function () { return send('proposal_submit'); }).then(function () { dirty = false; window.location.reload(); }).catch(trouble);
			});
		};
	}
	window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); } });

	draw();
	live(P.described);
	checks(P.checks);
})();
