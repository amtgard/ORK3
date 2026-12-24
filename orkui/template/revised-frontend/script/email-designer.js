/* Email Designer editor (EmailDesigner_edit.tpl). `design` is what is on screen;
   the server checks and draws it, so the preview is the email players get. */
(function () {
	'use strict';
	const cfg = window.edConfig, email = cfg.email, opt = cfg.options;
	const $ = (id) => document.getElementById(id);
	const copy = (v) => JSON.parse(JSON.stringify(v));

	const BLOCKS = {
		banner: ['Banner', 'fa-flag', 'The dark top of the email, with the Amtgard logo.'],
		text: ['Text', 'fa-align-left', ''],
		schedule: ['Park schedule', 'fa-calendar-alt', 'Filled in from the player\'s park: when it plays, where, add to calendar, directions and its links.'],
		steps: ['Numbered steps', 'fa-list-ol', ''],
		officers: ['Park officers', 'fa-users', 'Followed by the park\'s officers and what each one does. Left out if the park has none.'],
		button: ['Button', 'fa-square', ''],
		image: ['Image', 'fa-image', ''],
		signoff: ['Closing line', 'fa-feather', ''],
	};
	const FIELDS = {
		heading: ['Heading', 'line'], text: ['Text', 'rich'], label: ['Button says', 'line'],
		url: ['Goes to', 'link'], alt: ['Description, for people who can\'t see it', 'line'],
	};

	let design = copy(email.draft);
	let saved = JSON.stringify(design);
	let tags = {};
	let problems = [];
	let busy = false;

	// ---- Small helpers ----

	function el(tag, props, ...children) {
		const n = document.createElement(tag);
		for (const [k, v] of Object.entries(props || {})) {
			if (k in n) { n[k] = v; } else { n.setAttribute(k, v); }
		}
		n.append(...children.filter((c) => c !== null));
		return n;
	}
	const icon = (name, label, onclick, disabled) => el('button', { type: 'button', className: 'ed-icon', title: label, 'aria-label': label, onclick, disabled: !!disabled },
		el('i', { className: 'fas ' + name }));

	async function post(action, data) {
		const body = new FormData();
		for (const [k, v] of Object.entries(data)) { body.append(k, v); }
		try {
			const r = await fetch(cfg.uir + 'EmailDesignerAjax/' + action, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
			return await r.json();
		} catch (e) {
			return { status: 1, error: 'The ORK could not be reached. Your changes are still on this page.' };
		}
	}

	function say(text, bad) {
		$('ed-status').textContent = text;
		$('ed-status').classList.toggle('ed-error', !!bad);
	}

	// ---- Fields ----

	function insert(input, before, after) {
		const a = input.selectionStart, b = input.selectionEnd, v = input.value;
		input.value = v.slice(0, a) + before + v.slice(a, b) + after + v.slice(b);
		input.focus();
		const at = a === b && after === '' ? a + before.length : a + before.length + (b - a);
		input.setSelectionRange(a === b ? at : a + before.length, at);
		input.dispatchEvent(new Event('input', { bubbles: true }));
	}

	function closeMenus() {
		document.querySelectorAll('.ed-field > .ed-menu').forEach((m) => m.remove());
		$('ed-more-menu').hidden = true;
		$('ed-more').setAttribute('aria-expanded', 'false');
	}

	/** The list of tags. pick(tag) gets the chosen one. */
	function tagMenu(field, groups, pick) {
		const open = field.querySelector('.ed-menu');
		closeMenus();
		if (open) { return; }
		const menu = el('div', { className: 'ed-menu' });
		for (const [title, list] of groups) {
			menu.append(el('span', { className: 'ed-menu-title' }, title));
			for (const [tag, label] of Object.entries(list)) {
				menu.append(el('button', { type: 'button', onclick: () => { closeMenus(); pick(tag, label); } }, label, el('small', {}, tags[tag] ? '{{' + tag + '}}: ' + tags[tag] : '{{' + tag + '}}')));
			}
		}
		field.append(menu);
		menu.querySelector('button').focus();
	}

	function field(obj, key, label, kind, max) {
		const id = 'ed-f' + (field.n = (field.n || 0) + 1);
		const input = kind === 'rich'
			? el('textarea', { id, maxLength: max, rows: Math.min(12, Math.max(3, Math.ceil((obj[key] || '').length / 60) + 1)) })
			: el('input', { id, type: 'text', maxLength: max });
		input.value = obj[key] || '';
		input.oninput = () => { obj[key] = input.value; changed(); };
		const wrap = el('div', { className: 'ed-field' });
		const tools = el('span', { className: 'ed-tools' });
		if (kind === 'rich') {
			tools.append(
				el('button', { type: 'button', onclick: () => insert(input, '**', '**') }, 'Bold'),
				el('button', { type: 'button', onclick: () => tagMenu(wrap, [['Link the selected words to', Object.assign({ '': 'A web address' }, opt.links)]], (tag, name) => {
					if (input.selectionStart === input.selectionEnd) {
						insert(input, '[' + (tag ? name : 'your words') + '](' + (tag ? '{{' + tag + '}}' : 'https://') + ')', '');
					} else {
						insert(input, '[', '](' + (tag ? '{{' + tag + '}}' : 'https://') + ')');
					}
				}) }, 'Link'));
		}
		tools.append(el('button', { type: 'button', onclick: () => {
			if (kind === 'link') {
				tagMenu(wrap, [['Links', opt.links]], (tag) => { input.value = '{{' + tag + '}}'; input.oninput(); input.focus(); });
			} else {
				tagMenu(wrap, [['Player and park', opt.tags]], (tag) => insert(input, '{{' + tag + '}}', ''));
			}
		} }, kind === 'link' ? 'Pick a link' : 'Add tag'));
		wrap.append(tools, el('label', { htmlFor: id }, label), input);
		return wrap;
	}

	function choice(obj, key, label, options) {
		const id = 'ed-f' + (field.n = (field.n || 0) + 1);
		const select = el('select', { id, onchange: () => { if (select.value) { obj[key] = select.value; } else { delete obj[key]; } changed(); } });
		for (const [v, text] of Object.entries(options)) { select.append(el('option', { value: v }, text)); }
		select.value = obj[key] || '';
		return el('div', { className: 'ed-field' }, el('label', { htmlFor: id }, label), select);
	}

	// ---- Drawing the editor ----

	function drawSettings() {
		const box = $('ed-settings');
		const parts = [el('h2', {}, 'Subject and timing')];
		if (!email.builtin) {
			const name = field(design, 'name', 'Name, as players see it in Email Preferences', 'line', 80);
			name.querySelector('.ed-tools').remove();
			parts.push(name);
		}
		parts.push(field(design, 'subject', 'Subject', 'line', 200), field(design, 'preview', 'Preview line, shown after the subject in an inbox', 'line', 200));
		if (email.type !== 'welcome') {
			const two = el('div', { className: 'ed-two' });
			if (!email.builtin && email.published === null) {
				const t = choice(design, 'trigger', 'Sent', opt.triggers);
				t.querySelector('select').addEventListener('change', drawSettings);
				two.append(t);
			}
			if (design.trigger === 'lapsed') {
				const days = el('input', { type: 'number', id: 'ed-days', min: opt.days[0], max: opt.days[1], value: design.days });
				days.oninput = () => { design.days = parseInt(days.value, 10) || opt.days[0]; changed(); };
				days.onchange = () => { design.days = days.value = Math.min(opt.days[1], Math.max(opt.days[0], design.days)); changed(); };
				two.append(el('div', { className: 'ed-field' }, el('label', { htmlFor: 'ed-days' }, 'Days without a park sign-in'), days));
			}
			parts.push(two);
		}
		parts.push(el('p', { className: 'ed-note' }, email.essential
			? 'Sent once, when a player registers. Players can\'t turn this one off, so keep it to getting started: no announcements or fundraising.'
			: (design.trigger === 'registered' ? 'Sent once, when a player registers.' : 'Each new player gets it once ever. Players who registered before this was released never get it.')
				+ ' Players can turn it off.'));
		parts.push(el('ul', { className: 'ed-problems ed-error', 'data-block': -1 }));
		box.replaceChildren(...parts);
		markProblems();
	}

	function drawBlocks() {
		$('ed-blocks').replaceChildren(...design.blocks.map(drawBlock));
		markProblems();
	}

	function move(list, from, to) {
		list.splice(to, 0, list.splice(from, 1)[0]);
	}

	function restructure(focusBlock, selector) {
		drawBlocks();
		changed();
		if (focusBlock !== undefined) {
			const card = $('ed-blocks').children[focusBlock];
			const target = card && (card.querySelector(selector || 'input,textarea,select'));
			if (target) { target.focus(); }
		}
	}

	function drawBlock(block, i) {
		const [name, ico, note] = BLOCKS[block.type];
		const limits = opt.limits[block.type];
		const n = design.blocks.length;
		const grip = el('i', { className: 'fas fa-grip-vertical ed-grip', draggable: true, title: 'Drag to move' });
		const card = el('section', { className: 'ed-card', 'aria-label': name },
			el('div', { className: 'ed-block-head' }, grip,
				el('h2', {}, el('i', { className: 'fas ' + ico, 'aria-hidden': 'true' }), ' ' + name),
				icon('fa-arrow-up', 'Move up', () => { move(design.blocks, i, i - 1); restructure(i - 1, '[title="Move up"]:enabled,[title="Move down"]'); }, i === 0),
				icon('fa-arrow-down', 'Move down', () => { move(design.blocks, i, i + 1); restructure(i + 1, '[title="Move down"]:enabled,[title="Move up"]'); }, i === n - 1),
				icon('fa-copy', 'Duplicate', () => { design.blocks.splice(i + 1, 0, copy(block)); restructure(i + 1); }),
				icon('fa-trash', 'Delete', () => {
					design.blocks.splice(i, 1);
					restructure();
					undo(i, block);
				})));
		grip.ondragstart = (e) => { e.dataTransfer.setData('text/plain', ''); e.dataTransfer.setDragImage(card, 20, 20); drag = i; card.classList.add('ed-dragging'); };
		grip.ondragend = () => { drag = null; document.querySelectorAll('.ed-dragging,.ed-drop,.ed-drop-after').forEach((c) => c.classList.remove('ed-dragging', 'ed-drop', 'ed-drop-after')); };
		card.ondragover = (e) => {
			if (drag === null) { return; }
			e.preventDefault();
			const r = card.getBoundingClientRect(), after = e.clientY > r.top + r.height / 2;
			document.querySelectorAll('.ed-drop,.ed-drop-after').forEach((c) => c.classList.remove('ed-drop', 'ed-drop-after'));
			card.classList.add(after ? 'ed-drop-after' : 'ed-drop');
		};
		card.ondrop = (e) => {
			if (drag === null) { return; }
			e.preventDefault();
			const r = card.getBoundingClientRect();
			let to = i + (e.clientY > r.top + r.height / 2 ? 1 : 0);
			if (drag < to) { to--; }
			move(design.blocks, drag, to);
			drag = null;
			restructure();
		};
		for (const key of Object.keys(limits)) {
			let [label, kind] = FIELDS[key];
			if (block.type === 'image' && key === 'url') { label = 'Image address, starting with https://'; }
			const f = field(block, key, label, kind, limits[key]);
			if (block.type === 'image' && key === 'url') { f.querySelector('.ed-tools').remove(); }
			if (key === 'text' && (block.type === 'text' || block.type === 'banner')) {
				f.append(el('div', { className: 'ed-hint' }, 'Leave a blank line to start a new paragraph.'));
			}
			card.append(f);
		}
		if (block.type === 'steps') { drawSteps(card, block, i); }
		if (block.type === 'text') {
			const box = el('input', { type: 'checkbox', checked: !!block.shade });
			box.onchange = () => { block.shade = box.checked; changed(); };
			card.append(el('label', { className: 'ed-field ed-check' }, box, 'Shaded background'));
		}
		if (note) { card.append(el('p', { className: 'ed-note' }, note)); }
		card.append(choice(block, 'when', 'Show this', opt.when), el('ul', { className: 'ed-problems ed-error', 'data-block': i }));
		return card;
	}
	let drag = null;

	function drawSteps(card, block, i) {
		block.items = block.items || [];
		block.items.forEach((item, s) => {
			card.append(el('div', { className: 'ed-step' },
				el('div', { className: 'ed-step-head' }, el('span', {}, 'Step ' + (s + 1)),
					icon('fa-arrow-up', 'Move step up', () => { move(block.items, s, s - 1); restructure(); }, s === 0),
					icon('fa-arrow-down', 'Move step down', () => { move(block.items, s, s + 1); restructure(); }, s === block.items.length - 1),
					icon('fa-trash', 'Delete step', () => { block.items.splice(s, 1); restructure(); undo(s, item, block); })),
				field(item, 'title', 'Bold start', 'line', 150), field(item, 'text', 'Text', 'rich', 1000), choice(item, 'when', 'Show this step', opt.when)));
		});
		card.append(el('button', { type: 'button', className: 'ed-add-step', disabled: block.items.length >= 12, onclick: () => {
			block.items.push({ title: '', text: '' });
			restructure(i, '.ed-step:last-of-type input');
		} }, 'Add a step'));
	}

	/** Offer to put back what was just deleted. */
	function undo(at, thing, block) {
		say('Deleted. ');
		$('ed-status').append(el('button', { type: 'button', className: 'pn-btn pn-btn-secondary pn-btn-sm', onclick: () => {
			(block ? block.items : design.blocks).splice(at, 0, thing);
			restructure();
			say('');
		} }, 'Undo'));
	}

	function markProblems() {
		document.querySelectorAll('.ed-problems').forEach((ul) => {
			const mine = problems.filter((p) => p.block === Number(ul.dataset.block));
			ul.replaceChildren(...mine.map((p) => el('li', {}, p.text)));
			ul.closest('.ed-card').classList.toggle('ed-bad', mine.length > 0);
		});
	}

	// ---- Preview ----

	let timer = 0, asked = 0;
	function changed() {
		drawState();
		clearTimeout(timer);
		timer = setTimeout(preview, 400);
	}

	function as() {
		return $('ed-as').value === 'pick' ? $('ed-pick').dataset.id || 'self' : $('ed-as').value;
	}

	async function preview() {
		const mine = ++asked;
		const r = await post('preview', { Type: email.type, Design: JSON.stringify(design), As: as() });
		if (mine !== asked) { return; }
		if (r.status !== 0) {
			say(r.error, true);
			return;
		}
		tags = r.tags;
		problems = r.problems;
		markProblems();
		$('ed-p-subject').textContent = r.subject || '(no subject)';
		$('ed-p-preview').textContent = r.preview;
		$('ed-text').textContent = r.text;
		const frame = $('ed-iframe');
		const y = frame.contentWindow ? frame.contentWindow.scrollY : 0;
		frame.onload = () => frame.contentWindow.scrollTo(0, y);
		frame.srcdoc = r.html.replace('<head>', '<head><base target="_blank">');
	}

	// ---- Saving and publishing ----

	const dirty = () => JSON.stringify(design) !== saved;

	function drawState() {
		const s = $('ed-state');
		const unpublished = email.published !== null && JSON.stringify(email.published) !== saved;
		s.textContent = email.live ? (unpublished ? 'Sending an earlier version' : 'Sending') : (email.published === null ? 'Draft' : 'Stopped');
		s.classList.toggle('ed-state-on', email.live);
		$('ed-title').textContent = design.name || 'Untitled';
		$('ed-save').disabled = busy || !dirty();
		$('ed-publish').disabled = busy || (email.live && !dirty() && !unpublished);
		$('ed-publish').textContent = email.live || email.published === null ? 'Publish' : 'Start sending';
	}

	async function run(label, work) {
		if (busy) { return; }
		busy = true;
		drawState();
		say(label);
		await work();
		busy = false;
		drawState();
	}

	async function save() {
		const sent = JSON.stringify(design);
		const r = await post('save', { Type: email.type, Revision: email.revision, Design: sent });
		if (r.status !== 0) {
			say(r.error, true);
			return false;
		}
		email.revision = r.revision;
		saved = sent;
		return true;
	}

	$('ed-save').onclick = () => run('Saving...', async () => { if (await save()) { say('Draft saved.'); } });

	$('ed-publish').onclick = () => {
		const who = design.trigger === 'registered'
			? 'Every player who registers from now on will get this.'
			: 'From the next daily run, new players who have gone ' + design.days + ' days without a park sign-in will get this, once each.';
		window.orkConfirm(who + ' Email already sent does not change.', () => run('Publishing...', async () => {
			if ((dirty() || email.revision === 0) && !(await save())) { return; }
			const r = await post('publish', { Type: email.type, Revision: email.revision });
			if (r.status !== 0) {
				say(r.error, true);
				if (r.problems) {
					problems = r.problems;
					markProblems();
					document.querySelector('.ed-bad').scrollIntoView({ block: 'center' });
				}
				return;
			}
			email.revision = r.revision;
			email.live = true;
			email.published = JSON.parse(saved);
			drawSettings();
			say('Published.');
		}), { title: 'Publish this email?', okLabel: 'Publish', danger: false });
	};

	function load(from, message) {
		design = copy(from);
		drawSettings();
		drawBlocks();
		changed();
		say(message);
	}

	$('ed-more').onclick = () => {
		const menu = $('ed-more-menu'), open = !menu.hidden;
		closeMenus();
		if (open) { return; }
		const item = (label, detail, onclick) => el('button', { type: 'button', onclick: () => { closeMenus(); onclick(); } }, label, el('small', {}, detail));
		const items = [];
		if (email.published !== null) {
			items.push(item('Go back to the published version', 'Replaces what is on this page', () => load(email.published, 'This is the published version. Save to keep it as the draft.')));
		}
		if (email.original !== null) {
			items.push(item('Restore the original', 'The one that came with the ORK', () => load(email.original, 'This is the original. Publish to send it again.')));
		}
		if (email.live) {
			items.push(item('Stop sending', 'You can start again later', () => window.orkConfirm(
				email.essential ? 'New players will get no welcome email until you start it again.' : 'Nobody will get this email until you start it again.',
				() => run('Stopping...', async () => {
					const r = await post('stop', { Type: email.type, Revision: email.revision });
					if (r.status !== 0) { say(r.error, true); return; }
					email.revision = r.revision;
					email.live = false;
					say('Stopped.');
				}), { title: 'Stop sending?', okLabel: 'Stop sending' })));
		}
		if (!email.builtin && email.published === null) {
			items.push(item('Delete this draft', 'It was never sent', () => window.orkConfirm('This cannot be undone.', () => run('Deleting...', async () => {
				const r = await post('delete', { Type: email.type });
				if (r.status !== 0) { say(r.error, true); return; }
				saved = JSON.stringify(design);
				location.href = cfg.uir + 'EmailDesigner';
			}), { title: 'Delete this draft?', okLabel: 'Delete' })));
		}
		menu.replaceChildren(...items);
		menu.hidden = false;
		$('ed-more').setAttribute('aria-expanded', 'true');
		menu.querySelector('button').focus();
	};

	$('ed-test').onclick = () => run('Sending the test...', async () => {
		const r = await post('test', { Type: email.type, Design: JSON.stringify(design), As: as() });
		say(r.status === 0 ? 'Test sent to your own email address.' : r.error, r.status !== 0);
	});

	// ---- Who it is shown to ----

	$('ed-as').onchange = () => {
		$('ed-pick').hidden = $('ed-as').value !== 'pick';
		if ($('ed-as').value === 'pick') { $('ed-pick-q').focus(); } else { preview(); }
	};
	let searching = 0;
	$('ed-pick-q').oninput = () => {
		clearTimeout(searching);
		const q = $('ed-pick-q').value.trim();
		if (q.length < 2) { $('ed-pick-menu').hidden = true; return; }
		searching = setTimeout(async () => {
			let found = [];
			try { found = await (await fetch(cfg.uir + 'AdminAjax/global/playersearch&q=' + encodeURIComponent(q))).json(); } catch (e) { /* shown as no players */ }
			if (q !== $('ed-pick-q').value.trim()) { return; }
			found = Array.isArray(found) ? found : [];
			$('ed-pick-menu').replaceChildren(...(found.length ? found.map((p) => el('button', { type: 'button', onclick: () => {
				$('ed-pick').dataset.id = p.MundaneId;
				$('ed-pick-q').value = p.Persona;
				$('ed-pick-menu').hidden = true;
				preview();
			} }, p.Persona || '(no persona)', el('small', {}, [p.ParkName, p.KingdomName].filter(Boolean).join(', '))))
				: [el('span', { className: 'ed-menu-title' }, 'No players found')]));
			$('ed-pick-menu').hidden = false;
		}, 250);
	};

	function segment(selector, target, key) {
		document.querySelectorAll(selector).forEach((b) => {
			b.onclick = () => {
				document.querySelectorAll(selector).forEach((o) => o.setAttribute('aria-pressed', String(o === b)));
				target.dataset[key] = b.dataset[key];
			};
		});
	}
	segment('.ed-seg button', $('ed-frame'), 'view');
	segment('.ed-tabs button', $('ed-layout'), 'pane');

	document.addEventListener('click', (e) => { if (!e.target.closest('.ed-menu,.ed-tools,#ed-more')) { closeMenus(); $('ed-pick-menu').hidden = true; } });
	document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { closeMenus(); $('ed-pick-menu').hidden = true; } });
	window.addEventListener('beforeunload', (e) => { if (dirty()) { e.preventDefault(); } });

	$('ed-add').append('Add', ...Object.entries(BLOCKS).map(([type, [name]]) => el('button', { type: 'button', onclick: () => {
		const block = { type };
		Object.keys(opt.limits[type]).forEach((k) => { block[k] = ''; });
		if (type === 'steps') { block.items = [{ title: '', text: '' }]; }
		if (type === 'text') { block.shade = false; }
		if (type === 'schedule') { block.heading = 'Next at {{park}}'; }
		if (type === 'officers') { block.text = '**People to know.** Ask them anything.'; }
		design.blocks.push(block);
		restructure(design.blocks.length - 1);
	} }, name)));

	drawSettings();
	drawBlocks();
	drawState();
	preview();
}());
