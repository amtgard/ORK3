/* Reading the corpora: fixing a typo in place, ways of looking at tracked
   changes, and pasting a formatted document into the import box. */
(function () {
	'use strict';
	var O = window.Outline, F = window.CorporaField, el = F.el;

	/* -- fix a typo ----------------------------------------------------------- */
	var src = document.getElementById('bl-fixable');
	if (src) {
		var texts = JSON.parse(src.textContent);
		document.getElementById('bl-doc-text').addEventListener('click', function (e) {
			var b = e.target.closest('[data-fix]');
			if (b) { open(b.dataset.fix); }
		});
	}
	function open(cite) {
		var was = texts[cite], now = was;
		var d = el('dialog', 'bl-dialog bl-dialog-wide'), f = el('form', 'bl-page'), host = el('div', 'bl-rich'), why = el('label', 'bl-field'), box = el('input'), msg = el('p', 'bl-msg');
		d.setAttribute('aria-label', 'Fix ' + cite);
		f.appendChild(el('h2', '', 'Fix ' + cite));
		f.appendChild(el('p', 'bl-sub', 'For typos, grammar and formatting. It takes effect at once and is listed publicly. Anything that could change the meaning needs a vote.'));
		if (O.table(was)) { host.className = ''; F.table(host, { value: was, fixed: true, input: function (v) { now = v; } }); } else { F.rich(host, { value: was, label: cite, input: function (v) { now = v; } }); }
		f.appendChild(host);
		var bar = el('div', 'bl-head-row');
		[['bold', 'Bold'], ['italic', 'Italic'], ['link', 'Link']].forEach(function (x) {
			var b = el('button', 'bl-btn bl-btn-small', x[1]);
			b.type = 'button';
			b.onmousedown = function (e) { e.preventDefault(); };
			b.onclick = function () { var c = document.activeElement.closest('[contenteditable]'); if (c && f.contains(c)) { F.format(c, x[0]); } };
			bar.appendChild(b);
		});
		if (!O.table(was)) { f.appendChild(bar); }
		why.appendChild(el('span', '', 'Reason'));
		box.type = 'text';
		box.maxLength = 300;
		why.appendChild(box);
		why.hidden = true;
		msg.hidden = true;
		msg.setAttribute('role', 'alert');
		f.append(why, msg);
		var row = el('div', 'bl-head-row'), no = el('button', 'bl-btn', 'Go back'), yes = el('button', 'bl-btn bl-btn-go', 'Fix it');
		no.type = 'button';
		no.onclick = function () { d.close(); };
		row.append(no, yes);
		f.appendChild(row);
		f.onsubmit = function (e) {
			e.preventDefault();
			var data = new FormData();
			data.append('document_id', src.dataset.document);
			data.append('cite', cite);
			data.append('original', was);
			data.append('text', now);
			data.append('note', box.value);
			yes.disabled = true;
			window.BlSend('corpora_fix', data).then(function () { window.location.reload(); }).catch(function (err) {
				yes.disabled = false;
				if (err.code === 8) { why.hidden = false; box.focus(); }
				window.BlSay(msg, err.message);
			});
		};
		d.appendChild(f);
		d.addEventListener('close', function () { d.remove(); });
		document.body.appendChild(d);
		d.showModal();
		var c = host.isContentEditable ? host : host.querySelector('.bl-cell');
		F.setCaret(c, -1);
	}

	/* -- tracked changes: what to show, and stepping through ------------------------ */
	var doc = document.getElementById('bl-tracked');
	if (doc) {
		document.querySelectorAll('[data-bl-view]').forEach(function (r) {
			r.addEventListener('change', function () { doc.classList.toggle(r.dataset.blView, r.value === '1'); });
		});
		var marks = Array.prototype.slice.call(doc.querySelectorAll('[data-change]')), at = -1;
		var step = function (by) {
			if (!marks.length) { return; }
			at = (at + by + marks.length) % marks.length;
			marks.forEach(function (m, i) { m.classList.toggle('is-here', i === at); });
			marks[at].scrollIntoView({ block: 'center' });
			document.getElementById('bl-step').textContent = (at + 1) + ' of ' + marks.length;
		};
		document.querySelectorAll('[data-bl-step]').forEach(function (b) { b.addEventListener('click', function () { step(+b.dataset.blStep); }); });
	}

	/* -- a formatted paste keeps its numbering and tables in a plain box --------------- */
	document.querySelectorAll('textarea[data-bl-outline]').forEach(function (t) {
		t.addEventListener('paste', function (e) {
			var html = e.clipboardData.getData('text/html');
			if (!/<(ol|ul|table|h[1-6])\b/i.test(html)) { return; }
			var text = O.lines(new DOMParser().parseFromString(html, 'text/html').body);
			if (text) { e.preventDefault(); t.setRangeText(text, t.selectionStart, t.selectionEnd, 'end'); }
		});
	});
})();
