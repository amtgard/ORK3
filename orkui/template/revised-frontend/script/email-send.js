/* Choosing who gets a newsletter or announcement (EmailDesigner_send.tpl). The
   server counts, and checks everything again when it is sent. */
(function () {
	'use strict';
	const cfg = window.edConfig;
	const $ = (id) => document.getElementById(id);
	const num = (n) => n.toLocaleString();
	const WHY = {
		kingdom: 'are in a kingdom that hasn\'t turned this kind of email on',
		off: 'turned this kind of email off',
		held: 'have an address that bounces or marked us as spam',
		had: 'already got this email',
		none: 'have no usable email address',
		shared: 'share an address with someone who gets it',
	};
	/** Sent an hour, roughly: 250 messages every other minute. */
	const PER_HOUR = 7500;

	let chosen = [];
	let count = null;
	let asked = 0;
	let busy = false;

	async function post(action, data) {
		const body = new FormData();
		for (const [k, v] of Object.entries(Object.assign({ Type: cfg.type }, data))) { body.append(k, v); }
		try {
			return await (await fetch(cfg.uir + 'EmailDesignerAjax/' + action, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json();
		} catch (e) {
			return { status: 1, error: 'The ORK could not be reached. Try again.' };
		}
	}

	function el(tag, props, ...children) {
		const n = Object.assign(document.createElement(tag), props);
		n.append(...children);
		return n;
	}

	// ---- The audience ----

	const everywhere = () => document.querySelector('[name=where]:checked').value === 'all';
	const again = () => ($('es-again') && $('es-again').checked ? '1' : '0');
	const ids = (kind) => chosen.filter((p) => p.kind === kind).map((p) => p.id);
	const audience = () => JSON.stringify({
		everywhere: everywhere(), kingdoms: ids('kingdoms'), parks: ids('parks'),
		role: $('es-role').value, within: Number($('es-within').value), away: Number($('es-away').value),
	});
	const sending = () => cfg.history.some((m) => m.status === 'sending');

	function drawPlaces() {
		$('es-places').hidden = everywhere();
		$('es-chips').replaceChildren(...chosen.map((p) => {
			const b = el('button', { type: 'button', onclick: () => { chosen = chosen.filter((o) => o !== p); drawPlaces(); recount(); $('es-q').focus(); } }, '\u00d7');
			b.setAttribute('aria-label', 'Remove ' + p.name);
			return el('span', { className: 'es-chip' }, p.kind === 'kingdoms' ? p.name + ' (all parks)' : p.name, b);
		}));
	}

	function search() {
		const q = $('es-q').value.trim().toLowerCase(), menu = $('es-menu');
		if (q === '') { menu.hidden = true; return; }
		const found = cfg.places.filter((p) => !chosen.includes(p) && p.name.toLowerCase().includes(q));
		// Names that start with what was typed come first.
		found.sort((a, b) => b.name.toLowerCase().startsWith(q) - a.name.toLowerCase().startsWith(q));
		menu.replaceChildren(...(found.length ? found.slice(0, 30).map((p) => el('button', { type: 'button', onclick: () => {
			chosen.push(p);
			$('es-q').value = '';
			menu.hidden = true;
			drawPlaces();
			recount();
			$('es-q').focus();
		} }, p.name, el('small', {}, p.kind === 'kingdoms' ? 'Kingdom: every park in it' : 'Park in ' + p.in))) : [el('span', { className: 'ed-menu-title' }, 'Nothing by that name')]));
		menu.hidden = false;
	}

	// ---- The count ----

	function show(problem) {
		const to = count ? count.to : 0;
		$('es-to').textContent = num(to);
		$('es-to-label').textContent = to === 1 ? 'person will get it' : 'people will get it';
		$('es-note').textContent = problem || (count ? 'Out of ' + num(count.players) + ' who match.' : 'Counting...');
		const why = count ? Object.entries(WHY).filter(([k]) => count[k] > 0) : [];
		$('es-why').replaceChildren(...why.map(([k, label]) => el('div', {}, el('dt', {}, num(count[k])), el('dd', {}, label))));
		$('es-send').disabled = busy || !cfg.ready || to === 0 || sending();
		$('es-send').textContent = sending() ? 'Being sent now' : (to ? 'Send to ' + num(to) + '...' : 'Send');
	}

	function recount() {
		const within = Number($('es-within').value);
		$('es-old').hidden = within > 0 && within <= 24;
		$('es-role-hint').hidden = $('es-role').value === '';
		$('es-error').hidden = true;
		count = null;
		show(!everywhere() && !chosen.length ? 'Add a kingdom or park, or choose all of Amtgard.' : '');
		clearTimeout(recount.timer);
		const mine = ++asked;
		if (!everywhere() && !chosen.length) { return; }
		recount.timer = setTimeout(async () => {
			const r = await post('audience', { Audience: audience(), Again: again() });
			if (mine !== asked) { return; }
			count = r.status === 0 ? r.count : null;
			show(r.status === 0 ? '' : r.error);
		}, 300);
	}

	function words() {
		const where = everywhere() ? 'all of Amtgard' : chosen.length > 3 ? chosen.length + ' places' : chosen.map((p) => p.name).join(', ');
		return $('es-role').selectedOptions[0].text + ' in ' + where;
	}

	$('es-send').onclick = () => {
		const to = count.to, hours = Math.ceil(to / PER_HOUR);
		window.orkConfirm('"' + cfg.name + '" goes to ' + num(to) + (to === 1 ? ' person' : ' people') + ': ' + words() + '. It takes about '
			+ (hours > 1 ? hours + ' hours' : 'an hour or less') + '. You can stop it partway, but email already sent can\'t be taken back.', async () => {
			busy = true;
			show('');
			const r = await post('send', { Revision: cfg.revision, Audience: audience(), Again: again() });
			busy = false;
			if (r.status === 0) { location.reload(); return; }
			show('');
			$('es-error').textContent = r.error;
			$('es-error').hidden = false;
		}, { title: 'Send to ' + num(to) + (to === 1 ? ' person?' : ' people?'), okLabel: 'Send it', danger: false });
	};

	// ---- What has been sent ----

	function drawHistory() {
		const STATE = { sending: 'Going out now', done: 'Sent', stopped: 'Stopped partway' };
		$('es-history').hidden = !cfg.history.length;
		$('es-rows').replaceChildren(...cfg.history.map((m) => {
			const more = [m.skipped ? num(m.skipped) + ' skipped' : '', m.failed ? num(m.failed) + ' failed' : ''].filter(Boolean).join(', ');
			const row = el('div', { className: 'es-row' },
				el('span', { className: 'ed-row-main' }, el('strong', {}, m.to),
					new Date(m.at.replace(' ', 'T')).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) + ', by ' + m.by + (m.note ? '. Stopped by itself: ' + m.note : '')),
				el('span', { className: 'ed-row-side' },
					el('span', { className: 'ed-row-when' }, num(m.sent) + ' of ' + num(m.expected) + ' sent' + (more ? ', ' + more : '')),
					el('span', { className: 'ed-state' + (m.status === 'stopped' ? ' ed-state-draft' : ' ed-state-on') }, STATE[m.status])));
			if (m.status === 'sending') {
				row.lastChild.append(el('button', { type: 'button', className: 'pn-btn pn-btn-secondary pn-btn-sm', onclick: () => window.orkConfirm(
					'The rest will not get it. You can send it to them later.', async () => {
						const r = await post('halt', { Mailing: m.id });
						if (r.status !== 0) { $('es-error').textContent = r.error; $('es-error').hidden = false; }
						refresh();
					}, { title: 'Stop sending?', okLabel: 'Stop sending' }) }, 'Stop'));
			}
			return row;
		}));
	}

	async function refresh() {
		clearTimeout(refresh.timer);
		const before = sending(), r = await post('mailings', {});
		if (r.status === 0) { cfg.history = r.history; drawHistory(); }
		if (before && !sending()) { recount(); }
		if (sending()) { refresh.timer = setTimeout(refresh, 20000); }
	}

	$('es-form').onsubmit = (e) => e.preventDefault();
	document.querySelectorAll('[name=where]').forEach((r) => { r.onchange = () => { drawPlaces(); recount(); }; });
	['es-role', 'es-within', 'es-away', 'es-again'].forEach((id) => { if ($(id)) { $(id).onchange = recount; } });
	$('es-q').oninput = search;
	$('es-q').onkeydown = (e) => {
		if (e.key === 'Enter') { e.preventDefault(); const first = $('es-menu').querySelector('button'); if (first && !$('es-menu').hidden) { first.click(); } }
	};
	document.addEventListener('click', (e) => { if (!e.target.closest('#es-menu,#es-q')) { $('es-menu').hidden = true; } });
	document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { $('es-menu').hidden = true; } });

	drawPlaces();
	drawHistory();
	recount();
	if (sending()) { refresh.timer = setTimeout(refresh, 20000); }
}());
