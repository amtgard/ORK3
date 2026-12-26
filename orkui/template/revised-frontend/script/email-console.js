/* Email Console (EmailConsole_index.tpl): the switches and the player lookup.
   Email Settings of a kingdom (EmailSettings_kingdom.tpl) has only the switches and data-bulk buttons, and sets `turn` and `warn` in ecConfig. */
(function () {
	'use strict';
	const cfg = window.ecConfig;
	const $ = (id) => document.getElementById(id);
	/** What to say before turning off something people rely on. */
	const WARN = cfg.warn || {
		password_reset: 'Players who forget their password won\'t be able to reset it themselves. They will be told to ask an officer at their park.',
		sign_in_code: 'Players won\'t be able to link their ORK record to Amtgard Sign-In.',
		welcome: 'New players will get no email when they register.',
		'*': 'Everything stops except password resets and verification codes. That includes the welcome email and any newsletter going out now.',
		newsletter: 'Any newsletter going out now stops partway.',
		announcement: 'Any announcement going out now stops partway.',
	};
	const STATE = { queued: 'Waiting', sending: 'Being sent', sent: 'Sent', skipped: 'Not sent', failed: 'Failed' };

	async function post(action, data) {
		const url = action === 'turn' && cfg.turn ? cfg.turn : cfg.uir + 'EmailDesignerAjax/' + action;
		const body = new FormData();
		for (const [k, v] of Object.entries(data)) { body.append(k, v); }
		try {
			return await (await fetch(url, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json();
		} catch (e) {
			return { status: 1, error: 'The ORK could not be reached. Try again.' };
		}
	}

	function el(tag, props, ...children) {
		const n = Object.assign(document.createElement(tag), props);
		n.append(...children);
		return n;
	}

	// ---- Switches ----

	async function turn(box, on) {
		box.disabled = true;
		const r = await post('turn', { Type: box.dataset.type, On: on ? 1 : 0 });
		box.disabled = false;
		$('ec-error').hidden = r.status === 0;
		$('ec-error').textContent = r.error || '';
		if (r.status !== 0) { return; }
		box.checked = on;
		const by = document.querySelector('[data-by="' + box.dataset.type + '"]');
		if (by) { by.textContent = 'Turned ' + (on ? 'on' : 'off') + ' by you, just now.'; }
		// It has been reviewed now.
		box.closest('.ec-row').querySelector('.ork-review-dot')?.remove();
		if ($('ec-review') && !document.querySelector('.ec-row .ork-review-dot')) { $('ec-review').hidden = true; }
		if (box.dataset.type === '*') { $('ec-list').classList.toggle('ec-off', !on); }
	}

	document.querySelectorAll('.ec-switch').forEach((box) => {
		box.onchange = () => {
			const on = box.checked;
			// It moves once the server has saved it.
			box.checked = !on;
			if (on || !WARN[box.dataset.type]) { turn(box, on); return; }
			window.orkConfirm(WARN[box.dataset.type], () => turn(box, false), { title: 'Turn off "' + box.dataset.name + '"?', okLabel: 'Turn off' });
		};
	});

	document.querySelectorAll('[data-bulk]').forEach((button) => {
		const send = async () => {
			button.disabled = true;
			const r = await post('turn', { Type: '*', On: button.dataset.bulk === 'on' ? 1 : 0, Unreviewed: button.dataset.bulk === 'rest' ? 1 : 0 });
			if (r.status === 0) { location.reload(); return; }
			button.disabled = false;
			$('ec-error').hidden = false;
			$('ec-error').textContent = r.error;
		};
		button.onclick = () => button.dataset.bulk === 'off'
			? window.orkConfirm(WARN.off, send, { title: 'Turn all of these off?', okLabel: 'Turn off' }) : send();
	});

	// ---- A player ----

	if (!$('ec-q')) { return; }

	const day = (at) => new Date(at.replace(' ', 'T')).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
	const cap = (s) => s.charAt(0).toUpperCase() + s.slice(1);

	async function show(id) {
		$('ec-player').textContent = 'Looking...';
		const r = await post('player', { Player: id });
		if (r.status !== 0) { $('ec-player').textContent = r.error; return; }
		const p = r.player, off = p.would.filter((w) => w.why);
		$('ec-player').replaceChildren(
			el('h3', { className: 'ec-sub' }, el('a', { href: cfg.uir + 'Player/profile/' + id }, p.persona || 'Player ' + id)),
			el('p', { className: 'ed-note' }, (p.email || 'No email address') + '. ' + (p.problem || (off.length ? '' : 'They can get everything.'))),
			...(off.length ? [el('p', { className: 'ed-note' }, 'They would not get:'), el('ul', { className: 'ed-problems' }, ...off.map((w) => el('li', {}, w.name + ': ' + w.why)))] : []),
			...(p.had.length ? p.had.map((h) => el('div', { className: 'es-row' },
				el('span', { className: 'ed-row-main' }, el('strong', {}, h.subject), h.name + (h.why ? '. ' + cap(h.why) : '')),
				el('span', { className: 'ed-row-side' }, el('span', { className: 'ed-row-when' }, day(h.at)),
					el('span', { className: 'ed-state' + (h.state === 'sent' ? ' ed-state-on' : (h.state === 'failed' ? ' ed-state-draft' : '')) }, STATE[h.state]))))
				: [el('p', { className: 'ed-note' }, 'Nothing was queued for them in the last 90 days. Password resets and verification codes are not listed here.')]));
	}

	let searching = 0;
	$('ec-q').oninput = () => {
		clearTimeout(searching);
		const q = $('ec-q').value.trim(), menu = $('ec-menu');
		if (q.length < 2) { menu.hidden = true; return; }
		searching = setTimeout(async () => {
			let found = [];
			try { found = await (await fetch(cfg.uir + 'AdminAjax/global/playersearch&q=' + encodeURIComponent(q))).json(); } catch (e) { /* shown as no players */ }
			if (q !== $('ec-q').value.trim()) { return; }
			found = Array.isArray(found) ? found : [];
			menu.replaceChildren(...(found.length ? found.map((p) => el('button', { type: 'button', onclick: () => {
				$('ec-q').value = p.Persona;
				menu.hidden = true;
				show(p.MundaneId);
			} }, p.Persona || '(no persona)', el('small', {}, [p.ParkName, p.KingdomName].filter(Boolean).join(', '))))
				: [el('span', { className: 'ed-menu-title' }, 'No players found')]));
			menu.hidden = false;
		}, 250);
	};
	document.addEventListener('click', (e) => { if (!e.target.closest('#ec-menu,#ec-q')) { $('ec-menu').hidden = true; } });
	document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { $('ec-menu').hidden = true; } });
}());
