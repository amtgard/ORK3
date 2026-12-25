/* Elections and Althings: forms, one-click actions, confirmations, tabs, the
   player picker and list filters for every Ballot page. Markup hooks:
     form[data-bl=action]        posts its fields to BallotAjax/action
     button[data-bl-do=action]   posts its other data-* attributes
     data-confirm                asks first; data-done shows a note, no reload
     data-bl-save=selector       saves that form first, if it was edited
     data-bl-link=route          copies the address of a page
     data-bl-when="name=a,b"     shown (and submitted) only while that holds */
(function () {
	'use strict';
	var cfg = window.BlConfig || {};
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

	function send(action, body) {
		return fetch(cfg.uir + 'BallotAjax/' + action, { method: 'POST', body: body, headers: { 'X-CSRF-Token': cfg.csrf }, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				if (d.status !== 0) { throw Object.assign(new Error(d.error || 'That did not work.'), { code: d.status }); }
				return d;
			}, function () { throw new Error('The ORK did not answer. Check your connection and try again.'); });
	}
	window.BlSend = send;

	function say(el, text, good) {
		if (!el) { return; }
		el.textContent = text;
		el.hidden = !text;
		el.classList.toggle('is-good', !!good);
		if (text && !good) { el.scrollIntoView({ block: 'nearest' }); }
	}
	window.BlSay = say;

	/* Resolves true or false. With pick, the list is tickable and it resolves to the ticked indexes, or false. */
	function ask(text, list, ok, pick) {
		return new Promise(function (resolve) {
			var d = document.createElement('dialog');
			d.className = 'bl-dialog';
			var p = document.createElement('p');
			p.textContent = text;
			d.appendChild(p);
			if (list) {
				var ul = document.createElement('ul');
				list.forEach(function (t) { var li = document.createElement('li'); 
					if (pick) {
						var l = document.createElement('label'), c = document.createElement('input');
						c.type = 'checkbox';
						c.checked = true;
						l.append(c, ' ' + t);
						li.appendChild(l);
					} else { li.textContent = t; }
					ul.appendChild(li);
				});
				if (pick) { ul.className = 'is-pick'; }
				d.appendChild(ul);
			}
			var row = document.createElement('div');
			row.className = 'bl-head-row';
			[['Go back', false], [ok || 'Yes', true]].forEach(function (b) {
				var x = document.createElement('button');
				x.type = 'button';
				x.textContent = b[0];
				x.className = 'bl-btn' + (b[1] ? ' bl-btn-go' : '');
				x.onclick = function () { d.returnValue = b[1] ? 'yes' : ''; d.close(d.returnValue); };
				row.appendChild(x);
			});
			d.appendChild(row);
			d.addEventListener('close', function () {
				var on = [];
				$$('.is-pick input', d).forEach(function (c, i) { if (c.checked) { on.push(i); } });
				resolve(d.returnValue === 'yes' ? (pick ? on : true) : false);
				d.remove();
			});
			document.body.appendChild(d);
			d.showModal();
		});
	}
	window.BlAsk = ask;

	/* Before the page reloads: true unless a form other than these has edits the person wants to keep. */
	function leave(but) {
		var lost = $$('form[data-bl].is-edited').some(function (f) { return but.indexOf(f) < 0; });
		return lost ? ask('You have typed something else on this page that is not saved. Going on loses it.', null, 'Go on without it') : Promise.resolve(true);
	}
	function finish(d) {
		if (d.warnings && d.warnings.length) {
			return ask(d.provisions + ' provisions read. Worth a look:', d.warnings.slice(0, 12), 'Open the draft').then(function () { go(d); });
		}
		go(d);
	}
	function go(d) {
		if (d.goto) { window.location.href = cfg.uir + d.goto; } else { window.location.reload(); }
	}

	/* -- forms ------------------------------------------------------------- */
	document.addEventListener('submit', function (e) {
		var f = e.target;
		if (!f.matches('form[data-bl]')) { return; }
		e.preventDefault();
		if (f.classList.contains('is-busy')) { return; }
		var msg = f.querySelector('.bl-msg');
		var data = new FormData(f);
		if (e.submitter && e.submitter.name) { data.append(e.submitter.name, e.submitter.value); }
		$$('[data-lines]', f).forEach(function (t) {
			if (t.disabled) { return; }
			t.value.split('\n').forEach(function (l) { if (l.trim()) { data.append(t.dataset.lines + '[]', l.trim()); } });
		});
		var before = Promise.resolve(true);
		if (f.dataset.bl === 'cast') { before = review(f); } else if ((e.submitter && e.submitter.dataset.confirm) || f.dataset.confirm) { before = ask((e.submitter && e.submitter.dataset.confirm) || f.dataset.confirm); }
		if (!f.dataset.done || f.dataset.bl === 'update') { before = before.then(function (yes) { return yes && leave([f]); }); } // the rest reload the page
		before.then(function (yes) {
			if (!yes) { return; }
			f.classList.add('is-busy');
			say(msg, '');
			send(f.dataset.bl, data).then(function (d) {
				if (f.dataset.done && !d.goto) { f.classList.remove('is-busy', 'is-edited'); say(msg, f.dataset.done, true); if (f.dataset.bl === 'update') { window.location.reload(); } return; }
				finish(d);
			}).catch(function (err) { f.classList.remove('is-busy'); say(msg, err.message); });
		});
	});

	function review(f) {
		var names = {};
		$$('input[type=radio]', f).forEach(function (r) { names[r.name] = names[r.name] || r.dataset.label.replace(/: [^:]*$/, ''); });
		var lines = Object.keys(names).map(function (n) {
			var on = f.querySelector('input[name="' + n + '"]:checked');
			return on ? on.dataset.label : names[n] + ': Abstain (left blank)';
		});
		return ask('Cast this ballot? You cannot change it afterwards.', lines, 'Cast my vote');
	}
	var cast = document.getElementById('bl-cast');
	if (cast) {
		var total = {};
		$$('input[type=radio]', cast).forEach(function (r) { total[r.name] = 1; });
		var tally = function () { cast.querySelector('[data-bl-tally]').textContent = $$('input[type=radio]:checked', cast).length + ' of ' + Object.keys(total).length + ' answered'; };
		cast.addEventListener('change', tally);
		tally();
	}

	/* -- one-click actions ---------------------------------------------------- */
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-bl-do]');
		if (!b || b.disabled) { return; }
		e.preventDefault();
		var data = new FormData();
		Object.keys(b.dataset).forEach(function (k) { if (['blDo', 'confirm', 'blSave'].indexOf(k) < 0) { data.append(k, b.dataset[k]); } });
		(b.dataset.confirm ? ask(b.dataset.confirm) : Promise.resolve(true)).then(function (yes) {
			return yes && leave([b.dataset.blSave && document.querySelector(b.dataset.blSave)]);
		}).then(function (yes) {
			if (!yes) { return; }
			b.disabled = true;
			var form = b.dataset.blSave && document.querySelector(b.dataset.blSave), edited = form && form.classList.contains('is-edited');
			(edited ? send(form.dataset.bl, new FormData(form)) : Promise.resolve()).then(function () { return send(b.dataset.blDo, data).catch(function (err) {
				/* Its checks have changed with what was just saved: show them. */
				if (edited) { window.location.reload(); return new Promise(function () {}); }
				throw err;
			}); }).then(finish).catch(function (err) {
				b.disabled = false;
				var home = b.closest('form, .bl-card, .bl-note, .bl-head-row');
				var msg = home && home.querySelector('.bl-msg');
				if (msg) { say(msg, err.message); } else { ask(err.message, null, 'OK'); }
			});
		});
	});

	/* -- times: also in the reader's own zone, when it is another ------------------ */
	$$('time[datetime]').forEach(function (t) {
		var at = new Date(t.dateTime), off = /([+-])(\d\d):(\d\d)$/.exec(t.dateTime);
		if (isNaN(at) || !off || -at.getTimezoneOffset() === (off[1] === '-' ? -1 : 1) * (off[2] * 60 + +off[3])) { return; }
		var s = document.createElement('small');
		s.textContent = ' (' + at.toLocaleString([], { weekday: 'short', hour: 'numeric', minute: '2-digit' }) + ' for you)';
		t.appendChild(s);
	});

	/* -- unsaved edits ------------------------------------------------------------- */
	$$('form[data-bl]').forEach(function (f) { f.addEventListener('input', function () { f.classList.add('is-edited'); }); });
	$$('[data-bl-link]').forEach(function (b) {
		b.addEventListener('click', function () {
			var url = new URL(cfg.uir + b.dataset.blLink, window.location.href).href;
			(navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(function () { b.textContent = 'Copied'; }, function () { window.prompt('Copy this link', url); });
		});
	});

	/* -- fields that depend on another ------------------------------------------ */
	$$('form').forEach(function (f) {
		var deps = $$('[data-bl-when]', f);
		if (!deps.length) { return; }
		var sync = function () {
			deps.forEach(function (d) {
				var w = d.dataset.blWhen.split('=');
				var src = f.elements[w[0]];
				var on = w[1].split(',').indexOf(src.value) >= 0 && !d.parentElement.closest('[data-bl-when][hidden]');
				d.hidden = !on;
				$$('input,select,textarea', d).forEach(function (i) { i.disabled = !on; });
			});
		};
		f.addEventListener('change', sync);
		sync();
	});

	/* -- tabs, kept across reloads in the address ---------------------------------- */
	var tabs = $$('[data-bl-tab]');
	function show(name) {
		if (!document.getElementById('pane-' + name)) { name = tabs[0].dataset.blTab; }
		tabs.forEach(function (t) {
			var on = t.dataset.blTab === name;
			t.setAttribute('aria-selected', on);
			t.tabIndex = on ? 0 : -1;
			document.getElementById('pane-' + t.dataset.blTab).hidden = !on;
		});
	}
	if (tabs.length) {
		tabs.forEach(function (t, i) {
			t.addEventListener('click', function () { history.replaceState(null, '', '#' + t.dataset.blTab); show(t.dataset.blTab); });
			t.addEventListener('keydown', function (e) {
				var step = e.key === 'ArrowRight' ? 1 : (e.key === 'ArrowLeft' ? -1 : 0);
				if (step) { var n = tabs[(i + step + tabs.length) % tabs.length]; n.focus(); n.click(); }
			});
		});
		show(location.hash.slice(1) || tabs[0].parentElement.dataset.blFirst);
		window.addEventListener('hashchange', function () { show(location.hash.slice(1)); });
	}

	/* -- order of items --------------------------------------------------------------- */
	$$('[data-bl-sort]').forEach(function (list) {
		list.addEventListener('click', function (e) {
			var b = e.target.closest('[data-bl-move]');
			if (!b) { return; }
			var li = b.closest('li');
			var to = b.dataset.blMove === '1' ? li.nextElementSibling : li.previousElementSibling;
			if (!to) { return; }
			list.insertBefore(b.dataset.blMove === '1' ? to : li, b.dataset.blMove === '1' ? li : to);
			b.focus();
			var data = new FormData();
			data.append('ballot_id', list.dataset.blSort);
			$$(':scope > li', list).forEach(function (x) { data.append('item_ids[]', x.dataset.id); });
			send('reorder', data).catch(function (err) { ask(err.message, null, 'OK'); });
		});
	});

	/* -- player picker ------------------------------------------------------------------- */
	$$('[data-bl-player]').forEach(function (box) {
		var input = box.querySelector('input[type=text]');
		var hidden = box.querySelector('input[type=hidden]');
		var list = box.querySelector('ul');
		var timer, at = -1, seq = 0;
		function close() { list.hidden = true; input.setAttribute('aria-expanded', 'false'); at = -1; }
		function pick(li) { hidden.value = li.dataset.id; input.value = li.dataset.name; close(); }
		input.addEventListener('input', function () {
			hidden.value = '';
			clearTimeout(timer);
			var q = input.value.trim(), mine = ++seq;
			if (q.length < 2) { close(); return; }
			timer = setTimeout(function () {
				fetch(cfg.uir + 'SearchAjax/universal&q=' + encodeURIComponent(q) + '&kid=' + cfg.kid + '&focus=player', { credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (d) {
						if (mine !== seq) { return; }
						list.textContent = '';
						(d.players || []).slice(0, 8).forEach(function (p) {
							var li = document.createElement('li');
							li.setAttribute('role', 'option');
							li.dataset.id = p.id;
							li.dataset.name = p.name;
							li.textContent = p.name;
							var s = document.createElement('small');
							s.textContent = p.abbr ? ' ' + p.abbr : '';
							li.appendChild(s);
							li.addEventListener('mousedown', function (e) { e.preventDefault(); pick(li); });
							list.appendChild(li);
						});
						if (!list.children.length) { var none = document.createElement('li'); none.className = 'is-none'; none.textContent = 'No one found'; list.appendChild(none); }
						list.hidden = false;
						at = -1;
						input.setAttribute('aria-expanded', 'true');
					}).catch(close);
			}, 200);
		});
		input.addEventListener('keydown', function (e) {
			var all = $$('[role=option]', list);
			if (list.hidden || !all.length) { return; }
			if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
				e.preventDefault();
				at = (at + (e.key === 'ArrowDown' ? 1 : -1) + all.length) % all.length;
				all.forEach(function (x, i) { x.setAttribute('aria-selected', i === at); });
			} else if (e.key === 'Enter') { e.preventDefault(); pick(all[Math.max(at, 0)]); } else if (e.key === 'Escape') { close(); }
		});
		input.addEventListener('blur', close);
	});

	/* -- filter a table or document in place ------------------------------------------------ */
	$$('[data-bl-filter]').forEach(function (i) {
		var rows = document.querySelector(i.dataset.blFilter).children;
		i.addEventListener('input', function () {
			var q = i.value.trim().toLowerCase();
			for (var n = 0; n < rows.length; n++) { rows[n].hidden = q !== '' && rows[n].textContent.toLowerCase().indexOf(q) < 0; }
		});
	});

	$$('[data-bl-copy]').forEach(function (b) {
		b.addEventListener('click', function () {
			navigator.clipboard.writeText(document.querySelector(b.dataset.blCopy).value).then(function () { b.textContent = 'Copied'; }, function () { b.textContent = 'Copying was blocked'; });
		});
	});
})();
