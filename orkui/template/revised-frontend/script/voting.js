/**
 * Voting: behaviour for every voting page. No dependencies.
 *
 * The pages are plain HTML; what a form or button does is written on it:
 *
 *   <form data-vt-action="add_race" data-vt-id="5">     POST the fields to VotingAjax/add_race/5
 *     data-vt-then="refresh" | "go" + data-vt-go="URL"  afterwards (default refresh)
 *     data-vt-done="Race added."                        what to announce
 *   <button data-vt-open="dialog-id">                   open a <dialog>
 *   <button data-vt-close>                              close the dialog it is in
 *   <section data-vt-section id="…">                    redrawn from the server after a change
 *   <div data-vt-search="candidate_search/Kingdom_3">    player picker: a text box and a hidden field for the id
 *     data-vt-many                                     takes several people; the hidden field holds "12,34"
 *   <button data-vt-more="template-id">                 add another copy of a <template> above the button
 *   <input type="datetime-local" data-vt-moves="id">    changing this date moves that one by as much
 *
 * Server replies carry `fields` (message per field, shown beside it) and `code`
 * (see Controller_VotingAjax).
 */
(function () {
	'use strict';
	var cfg = window.VOTING || {};
	var root = document.querySelector('.vt');
	if (!root) return;

	function $(sel, el) { return (el || document).querySelector(sel); }
	function $$(sel, el) { return Array.prototype.slice.call((el || document).querySelectorAll(sel)); }
	function make(tag, attrs, text) {
		var el = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
		if (text !== undefined) el.textContent = text;
		return el;
	}

	// ── Telling people what happened ──────────────────────────────────────
	var live = document.body.appendChild(make('div', { 'class': 'vt-sr', 'aria-live': 'polite', role: 'status' }));
	function announce(text) {
		live.textContent = '';
		setTimeout(function () { live.textContent = text; }, 60);
	}
	var toastTimer;
	function toast(text) {
		$$('.vt-toast').forEach(function (t) { t.remove(); });
		document.body.appendChild(make('div', { 'class': 'vt-toast', 'aria-hidden': 'true' }, text));
		announce(text);
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { $$('.vt-toast').forEach(function (t) { t.remove(); }); }, 5000);
	}

	// ── Times: shown in the reader's own zone, with the zone named ─────────
	function localTimes(el) {
		$$('time.vt-time', el).forEach(function (t) {
			var d = new Date(t.getAttribute('datetime'));
			if (isNaN(d) || t.dataset.vtLocal) return;
			t.dataset.vtLocal = '1';
			t.title = t.textContent;
			t.textContent = d.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' });
		});
	}

	// ── Requests ──────────────────────────────────────────────────────────
	var LOST = 'The ORK could not be reached, so nothing was sent. Check your connection and try again.';
	function send(path, options) {
		return fetch(cfg.ajax + path, Object.assign({ credentials: 'same-origin' }, options)).then(function (r) {
			return r.text();
		}).then(function (t) {
			try { return JSON.parse(t); } catch (e) { return { status: 1, code: 'unreadable', error: 'Something went wrong on the ORK, so this may not have been saved. Reload the page to check before trying again.', fields: {} }; }
		}, function () { return { status: 1, code: 'network', error: LOST, fields: {} }; });
	}
	function get(path, params) {
		return send(path + Object.keys(params || {}).map(function (k) { return '&' + k + '=' + encodeURIComponent(params[k]); }).join(''));
	}
	function newToken() {
		return fetch(location.href, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (t) {
			var m = t.match(/"csrf":"([0-9a-f]{64})"/);
			if (m) cfg.csrf = m[1];
			return !!m;
		}, function () { return false; });
	}
	function post(action, id, data, retried) {
		return send(action + '/' + (id || 0), {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': cfg.csrf },
			body: new URLSearchParams(data || {}).toString()
		}).then(function (r) {
			if (r.code !== 'token' || retried) return r;
			return newToken().then(function (ok) { return ok ? post(action, id, data, true) : r; });
		});
	}

	// ── Dialogs ───────────────────────────────────────────────────────────
	function openDialog(d) {
		if (typeof d === 'string') d = document.getElementById(d);
		if (!d) return;
		var from = document.activeElement;
		clearErrors(d);
		if (!d.open) d.showModal();
		d.addEventListener('close', function () { if (from && from.isConnected) from.focus(); }, { once: true });
		return d;
	}
	/** Ask before going on. Resolves true or false. `text` may hold several paragraphs. */
	function confirmBox(o) {
		return new Promise(function (resolve) {
			var d = make('dialog', { 'class': 'vt-dialog', 'aria-labelledby': 'vt-confirm-title' });
			d.appendChild(make('h2', { id: 'vt-confirm-title' }, o.title));
			[].concat(o.text).forEach(function (t) { d.appendChild(typeof t === 'string' ? make('p', {}, t) : t); });
			var foot = d.appendChild(make('div', { 'class': 'vt-dialog-foot' }));
			var no = foot.appendChild(make('button', { type: 'button', 'class': 'vt-btn vt-btn-quiet' }, o.no || 'Cancel'));
			var yes = foot.appendChild(make('button', { type: 'button', 'class': 'vt-btn ' + (o.danger ? 'vt-btn-danger' : 'vt-btn-main') }, o.yes || 'Continue'));
			var answer = false;
			no.onclick = function () { d.close(); };
			yes.onclick = function () { answer = true; d.close(); };
			d.addEventListener('close', function () { d.remove(); resolve(answer); });
			root.appendChild(d);
			openDialog(d);
			(o.danger ? no : yes).focus();
		});
	}

	// ── Field messages ────────────────────────────────────────────────────
	function clearErrors(el) {
		$$('.vt-error', el).forEach(function (e) { e.remove(); });
		$$('[aria-invalid]', el).forEach(function (e) { e.removeAttribute('aria-invalid'); e.removeAttribute('aria-describedby'); });
		$$('.vt-form-msg', el).forEach(function (e) { e.remove(); });
	}
	function showErrors(form, r) {
		clearErrors(form);
		var first = null;
		Object.keys(r.fields || {}).forEach(function (name) {
			var input = $('[data-vt-field="' + name + '"]', form) || $('[name="' + name + '"]:not([type="hidden"])', form);
			if (!input) return;
			var id = 'vt-err-' + name + '-' + Math.random().toString(36).slice(2, 7);
			var msg = make('div', { 'class': 'vt-error', id: id }, r.fields[name]);
			var field = input.closest('.vt-field, fieldset') || input.parentNode;
			field.appendChild(msg);
			input.setAttribute('aria-invalid', 'true');
			input.setAttribute('aria-describedby', id);
			first = first || input;
		});
		var box = make('div', { 'class': 'vt-form-msg vt-note vt-note-bad', role: 'alert', tabindex: '-1' }, r.error);
		if (first && Object.keys(r.fields).length === 1) {
			announce(r.error);
		} else {
			var foot = $('.vt-dialog-foot', form);
			foot ? foot.parentNode.insertBefore(box, foot) : form.insertBefore(box, form.firstChild);
		}
		var fold = first && first.closest('details');
		if (fold) fold.open = true;
		if (first && first.focus) first.focus(); else if (box.isConnected) { box.focus(); box.scrollIntoView({ block: 'nearest' }); }
	}

	// ── Unsaved work ──────────────────────────────────────────────────────
	var leaving = false;
	document.addEventListener('input', function (e) {
		var f = e.target.closest('.vt form[data-vt-keep], .vt [data-vt-ballot]');
		if (f) f.dataset.vtDirty = '1';
	});
	function markDirty(el) { var f = el.closest('[data-vt-keep], [data-vt-ballot]'); if (f) f.dataset.vtDirty = '1'; }
	window.addEventListener('beforeunload', function (e) {
		if (!leaving && $('[data-vt-dirty]')) { e.preventDefault(); e.returnValue = ''; }
	});
	function go(url) { leaving = true; location.href = url; }
	function reload() { leaving = true; location.reload(); }

	// ── Redrawing sections without losing what someone is doing ────────────
	function formKey(f) { return (f.dataset.vtAction || f.id) + '/' + (f.dataset.vtId || ''); }
	function redraw(quiet) {
		return fetch(location.href, { credentials: 'same-origin' }).then(function (r) {
			if (r.redirected && r.url.split('#')[0] !== location.href.split('#')[0]) { go(r.url); return null; }
			return r.text();
		}).then(function (html) {
			if (html === null) return;
			var doc = new DOMParser().parseFromString(html, 'text/html');
			if (!$('.vt', doc)) { if (!quiet) reload(); return; }
			$$('[data-vt-section]').forEach(function (old) {
				var fresh = doc.getElementById(old.id);
				if (!fresh) { if (!quiet) old.remove(); return; }
				// A background refresh never touches a part of the page someone is using.
				if (quiet && (old.contains(document.activeElement) && document.activeElement !== document.body || $('[data-vt-dirty], dialog[open]', old))) return;
				var kept = {};
				$$('form[data-vt-dirty]', old).forEach(function (f) { kept[formKey(f)] = f; });
				var open = $$('details[open][id]', old).map(function (d) { return d.id; });
				var focused = old.contains(document.activeElement) ? document.activeElement.id : '';
				old.replaceWith(document.importNode(fresh, true));
				var now = document.getElementById(fresh.id);
				$$('form', now).forEach(function (f) { if (kept[formKey(f)]) f.replaceWith(kept[formKey(f)]); });
				open.forEach(function (id) { var d = document.getElementById(id); if (d) d.open = true; });
				wire(now);
				if (focused && document.getElementById(focused)) document.getElementById(focused).focus();
			});
			var at = $('[data-vt-updated]');
			if (at) at.textContent = 'Updated at ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
		}, function () { if (!quiet) toast('Saved, but the page could not refresh. Reload to see the change.'); });
	}

	// ── Forms ─────────────────────────────────────────────────────────────
	function values(form) {
		var out = {};
		$$('input[name], select[name], textarea[name]', form).forEach(function (i) {
			if (i.disabled) return;
			if (i.type === 'checkbox') out[i.name] = i.checked ? '1' : '0';
			else if (i.type !== 'radio' || i.checked) out[i.name] = i.value;
		});
		return out;
	}
	var ASK = { confirm_required: 'Confirm' };
	function submitForm(form, extra) {
		if (form.dataset.vtBusy) return;
		form.dataset.vtBusy = '1';
		var button = $('button[type="submit"]', form);
		if (button) button.setAttribute('aria-disabled', 'true');
		var data = Object.assign(values(form), extra || {});
		post(form.dataset.vtAction, form.dataset.vtId, data).then(function (r) {
			delete form.dataset.vtBusy;
			if (button) button.removeAttribute('aria-disabled');
			if (r.status === 0) {
				delete form.dataset.vtDirty;
				clearErrors(form);
				var d = form.closest('dialog');
				if (d && d.open && form.dataset.vtThen !== 'show') d.close();
				var done = form.dataset.vtDone;
				if (form.dataset.vtThen === 'go') { go(form.dataset.vtGo.replace('{id}', r.detail && r.detail.runoff_event_id || r.detail)); return; }
				if (form.hasAttribute('data-vt-reset')) { form.reset(); $$('[data-vt-many]', form).forEach(function (m) { m.vtSet([]); }); dependents(form); }
				if (form.dataset.vtThen === 'reload') { try { sessionStorage.setItem('vt-toast', done || ''); } catch (e) {} reload(); return; }
				if (form.dataset.vtThen === 'show') { showBallot(form, r.detail); return; }
				return redraw().then(function () { if (done) toast(done); });
			}
			if (ASK[r.code] && !(extra && extra[ASK[r.code]])) {
				return confirmBox({ title: form.dataset.vtAsk || 'Are you sure?', text: r.error, yes: form.dataset.vtAskYes || 'Continue', danger: form.hasAttribute('data-vt-danger') }).then(function (yes) {
					if (yes) { var more = {}; more[ASK[r.code]] = '1'; submitForm(form, more); }
				});
			}
			showErrors(form, r);
		});
	}
	function showBallot(form, rows) {
		var out = $('[data-vt-show]', form.closest('dialog') || document);
		out.textContent = '';
		if (!rows || !rows.length) { out.appendChild(make('p', {}, 'This member has not voted.')); return; }
		rows.forEach(function (r) {
			out.appendChild(make('p', {}, r.race + ': ' + r.answers.join(', ')));
		});
	}

	document.addEventListener('submit', function (e) {
		var f = e.target.closest('form[data-vt-action]');
		if (f) { e.preventDefault(); submitForm(f); return; }
		if (e.target.closest('.vt')) leaving = true;
	});
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-vt-open]');
		if (b) { openDialog(b.dataset.vtOpen); return; }
		b = e.target.closest('[data-vt-close]');
		if (b) { b.closest('dialog').close(); return; }
		b = e.target.closest('[data-vt-tab]');
		if (b) { showTab(b.dataset.vtTab, true); return; }
		b = e.target.closest('[data-vt-more]');
		if (b) { addRow(b); return; }
		b = e.target.closest('[data-vt-copy]');
		if (b) {
			var done = function () { toast('Link copied.'); };
			if (navigator.clipboard) navigator.clipboard.writeText(b.dataset.vtCopy).then(done, function () { prompt('Copy this link:', b.dataset.vtCopy); });
			else prompt('Copy this link:', b.dataset.vtCopy);
			return;
		}
		b = e.target.closest('[data-vt-roster]');
		if (b) { loadRoster(b); }
	});
	function addRow(b) {
		var t = document.getElementById(b.dataset.vtMore), n = $$('.vt-office', b.parentNode).length;
		var box = make('div');
		box.innerHTML = t.innerHTML.replace(/__N__/g, n);
		var row = box.firstElementChild;
		b.parentNode.insertBefore(row, t);
		wire(row);
		$('input:not([type="hidden"])', row).focus();
	}
	// Moving the opening time moves the closing time with it, so voting stays as long as it was.
	document.addEventListener('focusin', function (e) { if (e.target.dataset && e.target.dataset.vtMoves) e.target.dataset.vtWas = e.target.dataset.vtWas || e.target.value; });
	document.addEventListener('focusout', function (e) {
		var el = e.target, to = el.dataset && el.dataset.vtMoves && document.getElementById(el.dataset.vtMoves);
		if (!to || !el.value || !to.value || el.value === el.dataset.vtWas) return;
		// Read as UTC: only the difference matters, and no clock change can shift it.
		var by = Date.parse(el.value + 'Z') - Date.parse(el.dataset.vtWas + 'Z');
		if (!isNaN(by)) to.value = new Date(Date.parse(to.value + 'Z') + by).toISOString().slice(0, 16);
		el.dataset.vtWas = el.value;
	});
	// Controls that show or hide a related part of a form.
	document.addEventListener('change', function (e) { if (e.target.closest('.vt') && e.target.matches('select, [type="radio"]')) dependents(e.target.closest('form') || root); });
	function dependents(scope) {
		$$('[data-vt-when]', scope).forEach(function (el) {
			var form = el.closest('form') || document;
			el.hidden = !el.dataset.vtWhen.split('&').every(function (rule) {
				var m = rule.split('='), i = $('[name="' + m[0] + '"]:checked', form) || $('select[name="' + m[0] + '"]', form) || $('input[type="hidden"][name="' + m[0] + '"]', form);
				return i ? m[1].split(',').indexOf(i.value) >= 0 : m[1].split(',').indexOf('') >= 0;
			});
			$$('input, select, textarea', el).forEach(function (i) { i.disabled = el.hidden; });
		});
	}

	function loadRoster(b) {
		var box = document.getElementById(b.dataset.vtRosterInto);
		openDialog(box.closest('dialog'));
		if (box.dataset.loaded) return;
		box.textContent = 'Loading…';
		get('eligibility_roster/' + b.dataset.vtRoster).then(function (r) {
			box.textContent = '';
			if (r.status) { box.appendChild(make('p', {}, r.error)); return; }
			box.dataset.loaded = '1';
			box.appendChild(make('p', {}, r.count + (r.count === 1 ? ' member' : ' members') + ' can vote today.'));
			var ul = box.appendChild(make('ul', { 'class': 'vt-list' }));
			r.players.forEach(function (p) {
				var li = ul.appendChild(make('li'));
				li.appendChild(make('span', {}, p.name));
				li.appendChild(make('span', { 'class': 'vt-muted' }, p.park));
			});
		});
	}

	// ── Tabs ──────────────────────────────────────────────────────────────
	function showTab(id, focus) {
		var tab = $('[data-vt-tab="' + id + '"]');
		if (!tab) return;
		$$('[data-vt-tab]').forEach(function (t) {
			var on = t === tab;
			t.setAttribute('aria-selected', on ? 'true' : 'false');
			t.tabIndex = on ? 0 : -1;
			document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
		});
		if (focus) { tab.focus(); history.replaceState(null, '', '#' + id); }
	}
	document.addEventListener('keydown', function (e) {
		var t = e.target.closest('[data-vt-tab]');
		if (!t) return;
		var all = $$('[data-vt-tab]'), i = all.indexOf(t);
		var to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: all.length - 1 }[e.key];
		if (to === undefined) return;
		e.preventDefault();
		showTab(all[(to + all.length) % all.length].dataset.vtTab, true);
	});

	// ── Player picker (a standard combobox: arrows, Enter, Escape) ─────────
	function wireSearch(box) {
		if (box.dataset.vtWired) return;
		box.dataset.vtWired = '1';
		var input = $('input[type="text"]', box), hidden = $('input[type="hidden"]', box);
		var list = box.appendChild(make('ul', { 'class': 'vt-search-list', role: 'listbox', id: input.id + '-list', 'aria-label': 'Players', hidden: '' }));
		input.setAttribute('role', 'combobox');
		input.setAttribute('aria-autocomplete', 'list');
		input.setAttribute('aria-expanded', 'false');
		input.setAttribute('aria-controls', list.id);
		input.autocomplete = 'off';
		var at = -1, timer, asked = 0;
		function close() { list.hidden = true; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); at = -1; }
		function mark(i) {
			var items = $$('[role="option"]', list);
			if (!items.length) return;
			at = (i + items.length) % items.length;
			items.forEach(function (li, n) { li.setAttribute('aria-selected', n === at ? 'true' : 'false'); });
			input.setAttribute('aria-activedescendant', items[at].id);
			items[at].scrollIntoView({ block: 'nearest' });
		}
		var many = box.hasAttribute('data-vt-many') && manyPeople(box, input, hidden);
		function pick(li) {
			if (many) { close(); many(li.dataset.id, li.dataset.name); return; }
			hidden.value = li.dataset.id;
			input.value = li.dataset.name;
			close();
			hidden.dispatchEvent(new CustomEvent('vt:picked', { bubbles: true, detail: { id: li.dataset.id, name: li.dataset.name } }));
		}
		input.addEventListener('input', function () {
			if (!many) hidden.value = '';
			clearTimeout(timer);
			var q = input.value.trim();
			if (q.length < 2) { close(); return; }
			timer = setTimeout(function () {
				var mine = ++asked;
				get(box.dataset.vtSearch, { q: q }).then(function (r) {
					if (mine !== asked || document.activeElement !== input) return;
					list.textContent = '';
					at = -1;
					(r.results || []).forEach(function (p, i) {
						var li = list.appendChild(make('li', { role: 'option', id: list.id + '-' + i, 'aria-selected': 'false', 'data-id': p.id, 'data-name': p.name }, p.name));
						li.appendChild(make('small', {}, p.about));
					});
					if (!list.children.length) list.appendChild(make('li', { 'class': 'vt-search-none' }, r.status ? r.error : 'No active player found with that name.'));
					list.hidden = false;
					input.setAttribute('aria-expanded', 'true');
					announce(r.status ? r.error : r.results.length + ' found. Use the arrow keys to choose.');
				});
			}, 220);
		});
		input.addEventListener('keydown', function (e) {
			if (list.hidden) return;
			if (e.key === 'ArrowDown') { e.preventDefault(); mark(at + 1); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); mark(at - 1); }
			else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
			else if (e.key === 'Enter') {
				var li = $$('[role="option"]', list)[at < 0 ? 0 : at];
				if (li) { e.preventDefault(); pick(li); }
			}
		});
		list.addEventListener('mousedown', function (e) {
			var li = e.target.closest('[role="option"]');
			e.preventDefault();
			if (li) pick(li);
		});
		input.addEventListener('blur', function () {
			// A full name typed out counts as choosing it, when only one player has it.
			var same = $$('[role="option"]', list).filter(function (li) { return li.dataset.name.toLowerCase() === input.value.trim().toLowerCase(); });
			if (!list.hidden && same.length === 1) pick(same[0]);
			setTimeout(close, 100);
		});
	}

	/** Several people in one picker: each becomes a chip above the box. Returns the function that adds one. */
	function manyPeople(box, input, hidden) {
		var people = [];
		var chips = box.insertBefore(make('ul', { 'class': 'vt-chips', 'aria-label': 'Candidates added', hidden: '' }), input);
		var note = box.appendChild(make('div', { 'class': 'vt-help', hidden: '' }));
		function draw(say) {
			hidden.value = people.map(function (p) { return p.id; }).join(',');
			chips.textContent = '';
			chips.hidden = note.hidden = !people.length;
			people.forEach(function (p) {
				var li = chips.appendChild(make('li', {}, p.name));
				li.appendChild(make('button', { type: 'button', 'aria-label': 'Remove ' + p.name }, '✕')).onclick = function () {
					people.splice(people.indexOf(p), 1);
					draw(p.name + ' removed.');
					markDirty(box);
					input.focus();
				};
			});
			note.textContent = people.length === 1 ? 'One candidate: members vote Yes or No.' : people.length + ' candidates: members choose between them.';
			if (say) announce(say + (people.length ? ' ' + note.textContent : ''));
		}
		box.vtSet = function (list) { people = list; draw(); };
		return function (id, name) {
			input.value = '';
			if (people.some(function (p) { return p.id === id; })) { announce(name + ' is already added.'); return; }
			people.push({ id: id, name: name });
			clearErrors(box.closest('.vt-field'));
			draw(name + ' added.');
			markDirty(box);
		};
	}

	// ── One race on a ballot ──────────────────────────────────────────────
	function rankedIds(race) { return $$('.vt-rank', race).map(function (li) { return li.dataset.id; }); }
	function drawRanks(race, ids, say, focusId) {
		var list = $('.vt-ranks', race), names = {};
		$$('.vt-add', race).forEach(function (b) {
			names[b.dataset.id] = b.dataset.name;
			b.hidden = ids.indexOf(b.dataset.id) >= 0;
		});
		list.textContent = '';
		ids.forEach(function (id, i) {
			var li = list.appendChild(make('li', { 'class': 'vt-rank', 'data-id': id }));
			li.appendChild(make('span', { 'class': 'vt-rank-num', 'aria-hidden': 'true' }, i + 1));
			li.appendChild(make('span', { 'class': 'vt-rank-name' }, names[id])).appendChild(make('span', { 'class': 'vt-sr' }, ', choice ' + (i + 1)));
			[['up', '↑', 'Move ' + names[id] + ' up', i === 0], ['down', '↓', 'Move ' + names[id] + ' down', i === ids.length - 1], ['off', '✕', 'Take ' + names[id] + ' out of your ranking', false]].forEach(function (b) {
				var el = li.appendChild(make('button', { type: 'button', 'data-vt-rank': b[0], 'aria-label': b[2] }, b[1]));
				el.disabled = b[3];
			});
		});
		var left = $$('.vt-add:not([hidden])', race).length;
		$('.vt-rank-hint', race).textContent = !ids.length ? 'Tap your first choice, then your second, and so on.'
			: left ? 'Tap your next choice, or stop here. You do not have to rank everyone.' : 'You have ranked everyone.';
		$$('.vt-add small', race).forEach(function (s) { s.textContent = 'Tap for choice ' + (ids.length + 1); });
		if (say) announce(say);
		if (focusId !== undefined) {
			var t = focusId && $('.vt-rank[data-id="' + focusId + '"] [data-vt-rank]:not([disabled])', race) || $('.vt-add:not([hidden])', race) || $('[data-vt-rank]:not([disabled])', race);
			if (t) t.focus();
		}
	}
	function wireRace(race) {
		if (race.dataset.vtWired) return;
		race.dataset.vtWired = '1';
		if (race.dataset.kind === 'ranked') {
			drawRanks(race, (race.dataset.ranked || '').split(',').filter(Boolean));
		}
		race.addEventListener('click', function (e) {
			var ids = rankedIds(race), add = e.target.closest('.vt-add'), move = e.target.closest('[data-vt-rank]');
			if (add) {
				ids.push(add.dataset.id);
				$$('input[data-vt-other]', race).forEach(function (i) { i.checked = false; });
				drawRanks(race, ids, add.dataset.name + ' is your choice ' + ids.length + '.', null);
			} else if (move) {
				var id = move.closest('.vt-rank').dataset.id, i = ids.indexOf(id), dir = move.dataset.vtRank, name = $('.vt-add[data-id="' + id + '"]', race).dataset.name;
				ids.splice(i, 1);
				if (dir === 'up') ids.splice(i - 1, 0, id);
				if (dir === 'down') ids.splice(i + 1, 0, id);
				drawRanks(race, ids, dir === 'off' ? name + ' is no longer ranked.' : name + ' is now choice ' + (ids.indexOf(id) + 1) + '.', dir === 'off' ? null : id);
			} else if (e.target.closest('[data-vt-clear]')) {
				$$('input', race).forEach(function (x) { x.checked = false; });
				if (race.dataset.kind === 'ranked') drawRanks(race, []);
				announce('Answer cleared.');
			} else {
				return;
			}
			markDirty(race);
			changed(race);
		});
		race.addEventListener('change', function (e) {
			// In a ranked race, "None of the above" and "Abstain" stand in place of a ranking.
			if (race.dataset.kind === 'ranked' && e.target.checked) {
				$$('input[data-vt-other]', race).forEach(function (i) { if (i !== e.target) i.checked = false; });
				drawRanks(race, []);
			}
			changed(race);
		});
		changed(race);
	}
	function readRace(race) {
		var out = { VotingRaceId: +race.dataset.race, ChoiceIds: [], IsAbstain: 0, IsNoneOfAbove: 0 };
		var on = $('input:checked', race);
		if (race.dataset.kind === 'ranked') out.ChoiceIds = rankedIds(race).map(Number);
		if (on && on.value === 'abstain') out.IsAbstain = 1;
		else if (on && on.value === 'nota') out.IsNoneOfAbove = 1;
		else if (on) out.ChoiceIds = [+on.value];
		return out;
	}
	function answered(v) { return v.ChoiceIds.length || v.IsAbstain || v.IsNoneOfAbove; }
	function changed(race) {
		var clear = $('[data-vt-clear]', race);
		if (clear) clear.hidden = !answered(readRace(race));
		var ballot = race.closest('[data-vt-ballot]'), status = ballot && $('[data-vt-progress]', ballot);
		if (status) {
			var races = $$('.vt-race', ballot), done = races.filter(function (r) { return answered(readRace(r)); }).length;
			status.textContent = done === races.length ? (races.length === 1 ? 'Answered' : 'All ' + races.length + ' answered') : done + ' of ' + races.length + ' answered';
		}
	}
	function describe(race) {
		var v = readRace(race);
		if (race.dataset.kind === 'ranked' && v.ChoiceIds.length) {
			return $$('.vt-rank', race).map(function (li, i) { return (i + 1) + '. ' + $('.vt-add[data-id="' + li.dataset.id + '"]', race).dataset.name; }).join('  ');
		}
		var on = $('input:checked', race);
		return on ? on.closest('label').textContent.trim() : 'Left blank';
	}
	function summary(ballot) {
		var dl = make('dl', { 'class': 'vt-recorded' });
		$$('.vt-race', ballot).forEach(function (race) {
			var row = dl.appendChild(make('div'));
			row.appendChild(make('dt', {}, race.dataset.title));
			row.appendChild(make('dd', {}, describe(race)));
		});
		return dl;
	}

	// ── Submitting a ballot: your own, or a paper one ──────────────────────
	function wireBallot(form) {
		if (form.dataset.vtWired) return;
		form.dataset.vtWired = '1';
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (form.dataset.vtBusy) return;
			clearErrors(form);
			var races = $$('.vt-race', form), votes = races.map(readRace);
			var blank = races.filter(function (r, i) { return !answered(votes[i]); });
			if (blank.length === races.length) {
				showErrors(form, { error: 'Nothing is chosen yet. Choose at least one answer before submitting.', fields: {} });
				return;
			}
			var paper = form.dataset.vtBallot === 'paper';
			var text = [summary(form)];
			if (blank.length) {
				text.unshift((blank.length === 1 ? '“' + blank[0].dataset.title + '” is blank.' : blank.length + ' races are blank.') + ' A blank race counts for nobody.');
			}
			confirmBox({ title: paper ? 'Is this what the paper says?' : 'Check your ballot', text: text, yes: paper ? 'Record paper ballot' : 'Submit my ballot', no: 'Go back' }).then(function (yes) { if (yes) cast(form, votes, {}); });
		});
	}
	function cast(form, votes, extra) {
		var paper = form.dataset.vtBallot === 'paper', button = $('button[type="submit"]', form), label = button.textContent;
		form.dataset.vtBusy = '1';
		button.setAttribute('aria-disabled', 'true');
		button.textContent = 'Sending…';
		var data = Object.assign(paper ? values(form) : {}, { Votes: JSON.stringify(votes), BallotVersion: form.dataset.version }, extra);
		post(paper ? 'external_ballot' : 'cast', form.dataset.vtId, data).then(function (r) {
			delete form.dataset.vtBusy;
			button.removeAttribute('aria-disabled');
			button.textContent = label;
			if (r.status === 0) {
				delete form.dataset.vtDirty;
				if (paper) { form.closest('dialog').close(); redraw().then(function () { toast('Paper ballot recorded.'); }); return; }
				try { sessionStorage.setItem('vt-receipt-' + form.dataset.vtId, JSON.stringify(r.detail)); } catch (e) {}
				go(location.href.split('#')[0]);
				return;
			}
			if (r.code === 'confirm_required') {
				return confirmBox({ title: 'Replace their online vote?', text: r.error, yes: 'Replace it', danger: true }).then(function (yes) {
					if (yes) cast(form, votes, Object.assign({}, extra, { OverwriteConfirm: '1' }));
				});
			}
			if (['ballot_changed', 'withdrawn', 'closed'].indexOf(r.code) >= 0 && !paper) {
				return confirmBox({ title: r.code === 'closed' ? 'Your ballot was not sent' : 'The ballot has changed', text: r.error, yes: 'Reload the ballot', no: 'Stay here' }).then(function (yes) { if (yes) reload(); });
			}
			showErrors(form, r);
		});
	}
	/** After a ballot is sent the page reloads to show what is on record; this puts the thank-you on top. */
	function receipt() {
		var box = $('#vt-receipt');
		if (!box) return;
		var key = 'vt-receipt-' + box.dataset.event, r;
		try { r = JSON.parse(sessionStorage.getItem(key)); sessionStorage.removeItem(key); } catch (e) {}
		if (!r) return;
		box.hidden = false;
		$('h2', box).textContent = r.replaced ? 'Your ballot was updated' : (r.is_provisional ? 'Your ballot was received' : 'Your vote is in');
		box.focus();
		announce($('h2', box).textContent);
	}

	// ── Paper ballot dialog ───────────────────────────────────────────────
	function wirePaper(d) {
		if (d.dataset.vtWired) return;
		d.dataset.vtWired = '1';
		var form = $('form', d), body = $('[data-vt-paper-body]', d), about = $('[data-vt-paper-about]', d), save = $('button[type="submit"]', d);
		function reset() { body.textContent = ''; about.hidden = true; save.hidden = true; $('[data-vt-paper-more]', d).hidden = true; }
		d.addEventListener('vt:picked', function (e) {
			reset();
			clearErrors(form);
			about.hidden = false;
			about.className = 'vt-note';
			about.textContent = 'Loading the ballot…';
			get('external_ballot_form/' + form.dataset.vtId, { VoterMundaneId: e.detail.id }).then(function (r) {
				if (r.status) { about.hidden = true; showErrors(form, r); return; }
				var a = r.about, lines = [], attest = $('[data-vt-attest]', d);
				if (a.voted === 'online') lines.push(e.detail.name + ' has already voted online. Recording this paper ballot replaces that vote, and they will be told.');
				if (a.voted === 'paper') lines.push('A paper ballot is already recorded for ' + e.detail.name + '. It is shown below so you can correct it.');
				attest.hidden = a.eligible || a.was_counted;
				$('input', attest).checked = false;
				if (!attest.hidden) {
					lines.push('The ORK shows this member cannot vote right now: ' + a.reason);
					if (a.can_hold) lines.push('Unless you confirm below that they are eligible, the ballot is held until their dues are recorded.');
				}
				if (!lines.length) lines.push(e.detail.name + ' can vote and has not voted yet.');
				about.className = 'vt-note' + (a.voted || !attest.hidden ? ' vt-note-warn' : '');
				about.textContent = '';
				lines.forEach(function (l) { about.appendChild(make('p', {}, l)); });
				body.innerHTML = r.html;
				form.dataset.version = r.version;
				$('[data-vt-paper-more]', d).hidden = false;
				save.hidden = false;
				wire(body);
				announce(lines.join(' '));
			});
		});
		d.addEventListener('close', function () { form.reset(); $('input[type="hidden"]', form).value = ''; reset(); clearErrors(form); delete form.dataset.vtDirty; });
		reset();
	}

	// ── Start ─────────────────────────────────────────────────────────────
	function wire(el) {
		localTimes(el);
		$$('[data-vt-search]', el).forEach(wireSearch);
		$$('.vt-race', el).forEach(wireRace);
		$$('form[data-vt-ballot]', el).forEach(wireBallot);
		$$('dialog[data-vt-paper]', el).forEach(wirePaper);
		$$('form', el).forEach(dependents);
	}
	wire(root);
	receipt();
	try {
		var waiting = sessionStorage.getItem('vt-toast');
		if (waiting) { sessionStorage.removeItem('vt-toast'); toast(waiting); }
	} catch (e) {}
	if ($('[data-vt-tab]')) {
		var wanted = location.hash.slice(1);
		if ($('[data-vt-tab="' + CSS.escape(wanted) + '"]')) showTab(wanted);
		// Straight from creating it: show the finished ballot, unless something is still missing.
		if (wanted === 'review') {
			history.replaceState(null, '', location.pathname + location.search);
			if ($('[data-vt-open="dlg-review"]')) openDialog('dlg-review');
		}
	}
	// The manager's page keeps itself current while voting is open, but not in a hidden tab.
	var every = +(root.dataset.vtPoll || 0) * 1000;
	if (every) {
		setInterval(function () { if (!document.hidden) redraw(true); }, every);
		document.addEventListener('visibilitychange', function () { if (!document.hidden) redraw(true); });
	}
}());
