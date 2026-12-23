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
	var dirty = false, timer, seq = 0;

	function el(tag, cls, text) { var x = document.createElement(tag); if (cls) { x.className = cls; } if (text !== undefined) { x.textContent = text; } return x; }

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
			li.appendChild(el('p', '', snippet(n.text, cite ? [] : words)));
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
		(last.querySelector('textarea') || last).focus();
		last.scrollIntoView({ block: 'nearest' });
	}

	/* -- the changes ------------------------------------------------------------- */
	var verb = { amend: 'Change ', strike: 'Strike ', insert_after: 'Add after ', insert_under: 'Add under ' };
	function draw() {
		box.textContent = '';
		if (!changes.length) { box.appendChild(el('p', 'bl-empty', 'Find the provision you want to change, or the one your new text should follow.')); }
		changes.forEach(function (c, i) {
			var wrap = el('div', 'bl-edit');
			wrap.tabIndex = -1;
			var head = el('div', 'bl-item-row');
			head.appendChild(el('strong', '', verb[c.op] + c.cite));
			var rm = el('button', 'bl-icon');
			rm.type = 'button';
			rm.setAttribute('aria-label', 'Remove the change to ' + c.cite);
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
			if (c.op !== 'amend') {
				wrap.appendChild(el('p', 'bl-provision bl-quote', c.original));
			}
			if (c.op !== 'strike') {
				var label = el('label', 'bl-field');
				label.appendChild(el('span', '', c.op === 'amend' ? 'New wording' : 'Text to add'));
				var t = el('textarea');
				t.rows = 3;
				t.value = c.text;
				t.oninput = function () { c.text = t.value; grow(t); touched(); };
				label.appendChild(t);
				wrap.appendChild(label);
				setTimeout(function () { grow(t); });
			}
			wrap.appendChild(el('div', 'bl-live'));
			box.appendChild(wrap);
		});
	}
	function grow(t) { t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; }

	function live(described) {
		var spots = box.querySelectorAll('.bl-live');
		described.forEach(function (d, i) {
			var s = spots[i];
			if (!s) { return; }
			s.textContent = '';
			s.appendChild(el('p', 'bl-sub', d.instruction));
			var p = el('p', 'bl-provision');
			if (d.op === 'amend') {
				d.diff.forEach(function (r) { p.appendChild(r.t === '=' ? document.createTextNode(r.s) : el(r.t === '-' ? 'del' : 'ins', '', r.s)); });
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
		d.append('changes', JSON.stringify(changes));
		return d;
	}
	function touched() {
		dirty = true;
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

	document.getElementById('bl-save').onclick = function () {
		saved.textContent = 'Saving';
		window.BlSend('proposal_save', body()).then(function (d) {
			dirty = false;
			saved.textContent = 'Saved';
			window.BlSay(msg, '');
			live(d.described);
			checks(d.checks);
		}).catch(function (err) { saved.textContent = 'Not saved'; window.BlSay(msg, err.message); });
	};
	var submit = document.getElementById('bl-submit');
	if (submit) {
		submit.onclick = function () {
			window.BlAsk('Submit this to the corpora committee? You can edit it again only if they send it back.', null, 'Submit').then(function (yes) {
				if (!yes) { return; }
				window.BlSend('proposal_submit', body()).then(function () { dirty = false; window.location.reload(); })
					.catch(function (err) { window.BlSay(msg, err.message); });
			});
		};
	}
	window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); } });

	draw();
	live(P.described);
	checks(P.checks);
})();
