/* Email Designer editor (EmailDesigner_edit.tpl). `design` is what is on screen;
   the server checks and draws it, so the preview is the email players get. */
(function () {
	'use strict';
	const cfg = window.edConfig, email = cfg.email, opt = cfg.options;
	const $ = (id) => document.getElementById(id);
	const copy = (v) => JSON.parse(JSON.stringify(v));

	const BLOCKS = {
		banner: ['Banner', 'fa-flag', ''],
		text: ['Text', 'fa-align-left', ''],
		big: ['Big text', 'fa-heading', 'For a headline or a code.'],
		button: ['Button', 'fa-square', ''],
		image: ['Image', 'fa-image', 'Left out for players it has no picture for, such as a park without heraldry.'],
		columns: ['Columns', 'fa-columns', 'On a phone they stack.'],
		steps: ['Numbered steps', 'fa-list-ol', ''],
		list: ['List from the ORK', 'fa-database', 'One entry for each thing on the list. A line is left out when the ORK has none of its {{item...}} details.'],
		schedule: ['Park schedule', 'fa-calendar-alt', 'Filled in from the player\'s park: when it plays, where, add to calendar, directions and its links.'],
		officers: ['Park officers', 'fa-users', 'Followed by the park\'s officers and what each one does. Left out if the park has none.'],
		divider: ['Divider', 'fa-minus', ''],
		signoff: ['Closing line', 'fa-feather', ''],
	};
	const FIELDS = {
		heading: ['Heading', 'line'], title: ['Title', 'line'], text: ['Text', 'rich'], label: ['Button says', 'line'], url: ['Goes to', 'link'],
		label2: ['Second button says (optional)', 'line'], url2: ['Second button goes to', 'link'],
		alt: ['Description, for people who can\'t see it', 'line'], link: ['Clicking it goes to (optional)', 'link'],
		image: ['Image (optional)', 'image'], empty: ['When there is nothing to list (blank leaves the block out)', 'rich'],
	};
	const ITEM = {
		steps: ['Step', 'step', { title: ['Bold start', 'line'] }],
		columns: ['Column', 'column', { label: ['Link says (optional)', 'line'], url: ['Link goes to', 'link'] }],
	};
	const CHOICES = { logo: 'Picture at the top', back: 'Background', align: 'Alignment', size: 'Size', across: 'On a computer', look: 'Look' };
	const COLORS = { banner: 'Banner', accent: 'Accent lines', button: 'Buttons and links', shade: 'Shaded sections', page: 'Around the email' };
	const moment = () => opt.moments[design.trigger];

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
				menu.append(el('button', { type: 'button', onclick: () => { closeMenus(); pick(tag, label); } }, label, tag ? el('small', {}, tags[tag] ? '{{' + tag + '}}: ' + tags[tag] : '{{' + tag + '}}') : null));
			}
		}
		field.append(menu);
		menu.querySelector('button').focus();
	}

	/** item: the fields of the list this text is written for, or nothing. */
	function field(obj, key, label, kind, max, item) {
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
				el('button', { type: 'button', onclick: () => insert(input, '*', '*') }, 'Italic'),
				el('button', { type: 'button', onclick: () => tagMenu(wrap, [['Link the selected words to', Object.assign({ '': 'A web address' }, itemTags(item), moment().links)]], (tag, name) => {
					if (input.selectionStart === input.selectionEnd) {
						insert(input, '[' + (tag ? name : 'your words') + '](' + (tag ? '{{' + tag + '}}' : 'https://') + ')', '');
					} else {
						insert(input, '[', '](' + (tag ? '{{' + tag + '}}' : 'https://') + ')');
					}
				}) }, 'Link'));
		}
		tools.append(el('button', { type: 'button', onclick: () => {
			if (kind === 'link') {
				tagMenu(wrap, [['Links', moment().links]], (tag) => { input.value = '{{' + tag + '}}'; input.oninput(); input.focus(); });
			} else if (kind === 'image') {
				tagMenu(wrap, [['Pictures the ORK has', moment().images]], (tag) => { input.value = '{{' + tag + '}}'; input.oninput(); input.focus(); });
			} else {
				tagMenu(wrap, (item ? [['This entry', itemTags(item)]] : []).concat([['For this email', moment().tags]]), (tag) => insert(input, '{{' + tag + '}}', ''));
			}
		} }, { link: 'Pick a link', image: 'Use a tag' }[kind] || 'Add tag'));
		if (kind === 'image') {
			input.placeholder = 'https://';
			const file = el('input', { type: 'file', accept: 'image/png,image/jpeg,image/gif', hidden: true, 'aria-label': 'Image file' });
			file.onchange = () => run('Uploading...', async () => {
				const r = await post('image', { Image: file.files[0] });
				file.value = '';
				if (r.status !== 0) { say(r.error, true); return; }
				input.value = r.url;
				input.oninput();
				say('Image added.');
			});
			tools.prepend(el('button', { type: 'button', onclick: () => file.click() }, 'Upload'), file);
		}
		wrap.append(tools, el('label', { htmlFor: id }, label), input);
		return wrap;
	}

	function itemTags(item) {
		return Object.fromEntries(Object.entries(item || {}).map(([k, label]) => ['item.' + k, label]));
	}

	/** options: value => label, or [group title, those] pairs. */
	function select(label, options, value, onpick) {
		const id = 'ed-f' + (field.n = (field.n || 0) + 1);
		const list = (o) => Object.entries(o).map(([v, text]) => el('option', { value: v }, text));
		const input = el('select', { id });
		for (const o of Array.isArray(options) ? options : [['', options]]) {
			if (o[0]) { input.append(el('optgroup', { label: o[0] }, ...list(o[1]))); } else { input.append(...list(o[1])); }
		}
		input.value = value;
		input.onchange = () => { onpick(input.value); };
		return el('div', { className: 'ed-field' }, el('label', { htmlFor: id }, label), input);
	}
	const choice = (obj, key, label, options) => select(label, options, String(obj[key] ?? ''), (v) => { obj[key] = v; changed(); });

	/** When a block or step is shown: always, or when every rule holds. */
	function conditions(obj, label) {
		const box = el('div', { className: 'ed-when' });
		const draw = () => {
			const rules = obj.when || [];
			const set = (list) => {
				if (list.length) { obj.when = list; } else { delete obj.when; }
				draw();
				changed();
			};
			const m = moment();
			const known = Object.assign({}, opt.when, m.tags, m.links, m.images);
			const groups = (none) => [['', { '': none }], ['The player', opt.when], ['What the ORK has', Object.assign({}, m.tags, m.links, m.images)]];
			box.replaceChildren();
			for (let n = 0; n <= Math.min(rules.length, opt.max.when - 1); n++) {
				const rule = rules[n];
				const options = groups(n === 0 ? 'Always' : (rule ? 'Remove this condition' : 'No other condition'));
				if (rule && !known[rule.if]) { options.push(['Not in this email', { [rule.if]: rule.if }]); }
				const row = el('div', { className: 'ed-rule' }, select(n === 0 ? label : 'And when', options, rule ? rule.if : '', (v) => {
					const list = rules.slice();
					if (v) { list[n] = opt.when[v] ? { if: v } : { if: v, op: 'set' }; } else { list.splice(n, 1); }
					set(list);
				}));
				if (rule && !opt.when[rule.if]) {
					row.append(select('Compare', opt.compare, rule.op || 'set', (v) => {
						rule.op = v;
						if (v === 'is' || v === 'not') { rule.value = rule.value || ''; } else { delete rule.value; }
						set(rules);
					}));
					if ('value' in rule) {
						const f = field(rule, 'value', 'This', 'line', 150);
						f.querySelector('.ed-tools').remove();
						row.append(f);
					}
				}
				box.append(row);
			}
		};
		draw();
		return box;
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
		const two = el('div', { className: 'ed-two' });
		if (!email.builtin && email.published === null) {
			two.append(select('Sent', Object.fromEntries(Object.entries(opt.moments).filter(([, m]) => m.custom).map(([k, m]) => [k, m.label])), design.trigger, (v) => {
				design.trigger = v;
				drawSettings();
				drawBlocks();
				changed();
			}));
		}
		if (moment().days) {
			const days = el('input', { type: 'number', id: 'ed-days', min: opt.days[0], max: opt.days[1], value: design.days });
			days.oninput = () => { design.days = parseInt(days.value, 10) || opt.days[0]; changed(); };
			days.onchange = () => { design.days = days.value = Math.min(opt.days[1], Math.max(opt.days[0], design.days)); changed(); };
			two.append(el('div', { className: 'ed-field' }, el('label', { htmlFor: 'ed-days' }, moment().days), days));
		}
		if (two.children.length) { parts.push(two); }
		const need = moment().requires.map((set) => set.map((t) => '{{' + t + '}}').join(' or ')).join(' and ');
		parts.push(el('p', { className: 'ed-note' }, moment().who + (moment().mailing ? '' : ' ' + (need
			? 'It has to show ' + need + '. Players can\'t turn it off.'
			: (email.essential ? 'They can\'t turn it off, so keep it to getting started: no announcements or fundraising.' : 'They can turn it off.')))));
		if (Object.keys(moment().own).length) {
			parts.push(el('p', { className: 'ed-note' }, 'In previews and tests these are made up: ' + Object.values(moment().own).join(', ') + '.'));
		}
		parts.push(drawStyle());
		parts.push(el('ul', { className: 'ed-problems ed-error', 'data-block': -1 }));
		box.replaceChildren(...parts);
		markProblems();
	}

	/** Colors and font, folded away until wanted. */
	function drawStyle() {
		const grid = el('div', { className: 'ed-colors' });
		for (const [key, label] of Object.entries(COLORS)) {
			const input = el('input', { type: 'color', id: 'ed-c-' + key, value: design.style[key] });
			input.oninput = () => { design.style[key] = input.value; changed(); };
			grid.append(el('div', {}, input, el('label', { htmlFor: 'ed-c-' + key }, label)));
		}
		const box = el('details', { className: 'ed-style', open: drawStyle.open || false }, el('summary', {}, 'Colors and font'), grid,
			choice(design.style, 'font', 'Headings', { classic: 'Serif (Georgia)', plain: 'Same as the text' }),
			el('button', { type: 'button', className: 'ed-add-step', onclick: () => { design.style = copy(opt.style); drawSettings(); changed(); } }, 'Use the ORK\'s colors'),
			el('div', { className: 'ed-hint' }, 'Text on a color turns light or dark by itself, so it can be read.'));
		box.ontoggle = () => { drawStyle.open = box.open; };
		return box;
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
		const source = block.type === 'list' ? moment().lists[block.source] : null;
		if (block.type === 'list') {
			const lists = Object.fromEntries(Object.entries(moment().lists).map(([k, l]) => [k, l[0]]));
			const max = el('input', { type: 'number', id: 'ed-max' + i, min: 1, max: opt.rows, value: block.max });
			max.oninput = () => { block.max = Math.min(opt.rows, Math.max(1, parseInt(max.value, 10) || 1)); changed(); };
			max.onchange = () => { max.value = block.max; };
			card.append(el('div', { className: 'ed-two' },
				select('What to list', lists, block.source, (v) => {
					// Text written for one list means nothing for another.
					if (block.text === '' || block.text === entryText(block.source)) { block.text = entryText(v); }
					block.source = v;
					restructure(i, 'select');
				}),
				el('div', { className: 'ed-field' }, el('label', { htmlFor: 'ed-max' + i }, 'At most'), max)));
		}
		for (const key of Object.keys(limits)) {
			let [label, kind] = FIELDS[key];
			if (block.type === 'image' && key === 'url') { [label, kind] = ['Image', 'image']; }
			if (block.type === 'list' && key === 'text') { label = 'Each entry says'; }
			const f = field(block, key, label, kind, limits[key], key === 'text' && source ? source[1] : undefined);
			if (key === 'text' && block.type === 'text') {
				f.append(el('div', { className: 'ed-hint' }, 'A blank line starts a paragraph. Start a line with "## " for a heading, "- " for a bullet, "1. " for a number.'));
			}
			card.append(f);
		}
		if (block.items) { drawItems(card, block, i); }
		const looks = el('div', { className: 'ed-two' });
		for (const [key, options] of Object.entries(opt.choices[block.type])) { looks.append(choice(block, key, CHOICES[key], options)); }
		card.append(looks);
		if (note) { card.append(el('p', { className: 'ed-note' }, note)); }
		card.append(conditions(block, 'Show this'), el('ul', { className: 'ed-problems ed-error', 'data-block': i }));
		return card;
	}
	let drag = null;

	function drawItems(card, block, i) {
		const [name, small, labels] = ITEM[block.type];
		const limits = opt.items[block.type];
		block.items.forEach((item, s) => {
			const box = el('div', { className: 'ed-step' },
				el('div', { className: 'ed-step-head' }, el('span', {}, name + ' ' + (s + 1)),
					icon('fa-arrow-up', 'Move ' + small + ' up', () => { move(block.items, s, s - 1); restructure(); }, s === 0),
					icon('fa-arrow-down', 'Move ' + small + ' down', () => { move(block.items, s, s + 1); restructure(); }, s === block.items.length - 1),
					icon('fa-trash', 'Delete ' + small, () => { block.items.splice(s, 1); restructure(); undo(s, item, block); })));
			for (const key of Object.keys(limits)) {
				const [label, kind] = labels[key] || FIELDS[key];
				box.append(field(item, key, label, kind, limits[key]));
			}
			box.append(conditions(item, 'Show this ' + small));
			card.append(box);
		});
		card.append(el('button', { type: 'button', className: 'ed-add-step', disabled: block.items.length >= opt.max.items, onclick: () => {
			block.items.push(blank(limits));
			restructure(i, '.ed-step:last-of-type input');
		} }, 'Add a ' + small));
	}

	const blank = (limits) => Object.fromEntries(Object.keys(limits).map((k) => [k, '']));

	/** A first version of a list entry: every detail, the first in bold and linked if there is a page. */
	function entryText(source) {
		const list = moment().lists[source];
		if (!list) { return ''; }
		const isLink = (label) => label.endsWith('(link)');
		const fields = Object.entries(list[1]);
		const first = fields[0][0];
		return ['**' + (list[1].link ? '[{{item.' + first + '}}]({{item.link}})' : '{{item.' + first + '}}') + '**']
			.concat(fields.slice(1).filter(([k]) => k !== 'link').map(([k, label]) => (isLink(label) ? '[' + label.replace(' (link)', '') + ']({{item.' + k + '}})' : '{{item.' + k + '}}'))).join('\n');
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

	function stateText(unpublished) {
		if (email.live) { return unpublished ? 'Sending an earlier version' : 'Sending'; }
		if (moment().mailing) { return cfg.sent ? 'Sent before' : 'Draft'; }
		return email.published === null ? 'Draft' : 'Stopped';
	}

	function drawState() {
		const s = $('ed-state');
		const unpublished = email.published !== null && JSON.stringify(email.published) !== saved;
		s.textContent = stateText(unpublished);
		s.classList.toggle('ed-state-on', email.live);
		$('ed-title').textContent = design.name || 'Untitled';
		$('ed-save').disabled = busy || !dirty();
		$('ed-publish').disabled = busy || (email.live && !dirty() && !unpublished);
		$('ed-publish').textContent = moment().mailing ? 'Choose who gets it' : email.live || email.published === null ? 'Publish' : 'Start sending';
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
		if (moment().mailing) {
			run('Saving...', async () => {
				if (!dirty() || await save()) { location.href = cfg.uir + 'EmailDesigner/send/' + email.type; }
			});
			return;
		}
		window.orkConfirm(moment().who + (opt.account.includes(email.type) ? '' : ' Players whose kingdom has not turned it on won\'t get it.') + ' Email already sent does not change.', () => run('Publishing...', async () => {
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
			email.live = r.live;
			email.published = JSON.parse(saved);
			drawSettings();
			say(email.live ? 'Published.' : 'Published, but all email is turned off in the Email Console.', !email.live);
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
				'Nobody will get this email until you start it again.' + (moment().requires.length ? ' People who need it will have to ask an officer for help.' : ''),
				() => run('Stopping...', async () => {
					const r = await post('turn', { Type: email.type, On: 0 });
					if (r.status !== 0) { say(r.error, true); return; }
					email.live = false;
					say('Stopped.');
				}), { title: 'Stop sending?', okLabel: 'Stop sending' })));
		}
		if (!email.builtin && email.published === null && !cfg.sent) {
			items.push(item('Delete this draft', 'It was never sent', () => window.orkConfirm('This cannot be undone.', () => run('Deleting...', async () => {
				const r = await post('delete', { Type: email.type });
				if (r.status !== 0) { say(r.error, true); return; }
				saved = JSON.stringify(design);
				location.href = cfg.uir + 'EmailDesigner';
			}), { title: 'Delete this draft?', okLabel: 'Delete' })));
		}
		if (!items.length) { items.push(el('span', { className: 'ed-menu-title' }, 'Nothing here yet')); }
		menu.replaceChildren(...items);
		menu.hidden = false;
		$('ed-more').setAttribute('aria-expanded', 'true');
		(menu.querySelector('button') || $('ed-more')).focus();
	};

	$('ed-test').onclick = () => {
		const form = $('ed-test-form');
		form.hidden = !form.hidden;
		$('ed-test').setAttribute('aria-expanded', String(!form.hidden));
		$('ed-test-result').replaceChildren();
		if (!form.hidden) { $('ed-test-to').focus(); }
	};

	$('ed-test-form').onsubmit = (e) => {
		e.preventDefault();
		run('Sending the test...', async () => {
			const out = $('ed-test-result');
			out.replaceChildren();
			$('ed-test-send').disabled = true;
			const r = await post('test', { Type: email.type, Design: JSON.stringify(design), As: as(), To: $('ed-test-to').value });
			$('ed-test-send').disabled = false;
			say('');
			if (r.status !== 0) { out.append(el('p', { className: 'ed-error' }, r.error)); return; }
			if (r.sent.length) { out.append(el('p', {}, 'Sent to ' + r.sent.join(', ') + '. If it doesn\'t show up, check spam.')); }
			for (const [to, why] of Object.entries(r.failed)) { out.append(el('p', { className: 'ed-error' }, 'Not sent to ' + to + ': ' + why + '.')); }
		});
	};

	// ---- Who it is shown to ----

	$('ed-as').onchange = () => {
		$('ed-pick').hidden = $('ed-as').value !== 'pick';
		$('ed-test-who').hidden = $('ed-pick').hidden;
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
		const block = Object.assign({ type }, blank(opt.limits[type]));
		Object.assign(block, opt.first[type]);
		if (opt.items[type]) { block.items = [blank(opt.items[type])]; }
		if (type === 'columns') { block.items.push(blank(opt.items[type])); }
		if (type === 'list') {
			block.source = Object.keys(moment().lists)[0] || '';
			block.max = 5;
			block.text = entryText(block.source);
		}
		if (type === 'schedule') { block.heading = 'Next at {{park}}'; }
		if (type === 'officers') { block.text = '**People to know.** Ask them anything.'; }
		// Something with its own heading reads as a new section.
		if ('heading' in block && type !== 'banner') { block.back = 'white'; }
		design.blocks.push(block);
		restructure(design.blocks.length - 1);
	} }, name)));

	drawSettings();
	drawBlocks();
	drawState();
	preview();
}());
