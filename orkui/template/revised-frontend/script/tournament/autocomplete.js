// Tournament page: Search dropdowns: the search box itself (tnSearchBox, tnPlayerSearch), and its
// placement and keyboard.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// A text box with a result list under it.
// o.input, o.list: the elements (.kn-ac-results for the list). o.search(term): a promise of the
// rows. o.html(row): the row's markup. o.pick(row): called with the chosen row; the list then
// closes. o.idEl: hidden input that holds the chosen id, set back to 0 as soon as the text is
// edited. o.onEdit: called on every edit. o.empty: what to say when nothing matches.
// Returns { close }.
function tnSearchBox(o) {
	var input = o.input, list = o.list, timer = null, asked = 0;
	if (!input || !list) return { close: function() {} };
	function close() {
		clearTimeout(timer);
		asked++;   // a reply still on its way must not open the list again
		list.classList.remove('kn-ac-open');
		list.innerHTML = '';
	}
	function show(rows) {
		list.innerHTML = rows.length ? '' : '<div class="kn-ac-item kn-ac-empty">' + tnEsc(o.empty) + '</div>';
		rows.forEach(function(row) {
			var item = document.createElement('div');
			item.className = 'kn-ac-item';
			item.tabIndex = -1;
			item.innerHTML = o.html(row);
			item.addEventListener('mousedown', function() { o.pick(row); close(); });
			list.appendChild(item);
		});
		tnFixedAcPosition(input, list);   // before it opens: see the observer there
		list.classList.add('kn-ac-open');
	}
	input.addEventListener('input', function() {
		var term = input.value.trim();
		if (o.idEl) o.idEl.value = '0';
		if (o.onEdit) o.onEdit();
		clearTimeout(timer);
		var mine = ++asked;
		if (term.length < 2) { close(); return; }
		timer = setTimeout(function() {
			o.search(term).then(function(rows) {
				if (mine === asked && document.activeElement === input) show(Array.isArray(rows) ? rows : []);
			}).catch(function(err) {
				console.warn('[tn] search failed', err);
				if (mine === asked) close();
			});
		}, 280);
	});
	// Pressing a row or the list's scrollbar must not blur the input: that would shut the list.
	list.addEventListener('mousedown', function(e) { e.preventDefault(); });
	input.addEventListener('blur', function() { setTimeout(function() { if (document.activeElement !== input) close(); }, 200); });
	// Closed before the click lands, so the click does not hit a row by accident.
	document.addEventListener('pointerdown', function(e) {
		if (list.classList.contains('kn-ac-open') && e.target !== input && !list.contains(e.target)) close();
	}, true);
	return { close: close };
}

// Search for an ORK player: this park first, then this kingdom, then everyone.
// o: as for tnSearchBox, but o.pick gets (mundaneId, persona); o.skip(mundaneId) leaves someone out.
window.tnFindPlayers = function(term) {
	if (!(TnConfig.searchKingdomId > 0)) return Promise.resolve([]);
	return tnGet('KingdomAjax/playersearch/' + TnConfig.searchKingdomId + '&scope=tiered'
		+ (TnConfig.parkId > 0 ? '&ParkId=' + TnConfig.parkId : '') + '&q=' + encodeURIComponent(term));
};
function tnPlayerSearch(o) {
	return tnSearchBox({
		input: o.input, list: o.list, idEl: o.idEl, onEdit: o.onEdit, empty: 'No players found',
		search: function(term) {
			return tnFindPlayers(term).then(function(rows) {
				return o.skip ? (rows || []).filter(function(p) { return p.MundaneId > 0 && !o.skip(p.MundaneId); }) : rows;
			});
		},
		html: function(p) {
			return tnEsc(p.Persona || '') + (p.KAbbr ? ' <span class="tn-muted" style="font-size:12px">(' + tnEsc(p.KAbbr) + (p.PAbbr ? ':' + tnEsc(p.PAbbr) : '') + ')</span>' : '');
		},
		pick: function(p) {
			if (o.idEl) { o.idEl.value = p.MundaneId || 0; o.input.value = p.Persona || ''; }
			o.pick(p.MundaneId || 0, p.Persona || '');
		}
	});
}

// Place an open list under its input. In a dialog it stops above the footer, so it never covers
// the buttons, or opens above the input when there is too little room below. A list with its own
// placement (_tnAcPlace: the Quick Bracket seat editor) uses that.
function tnPlaceFixedAc(inputEl, dropdownEl) {
	if (typeof dropdownEl._tnAcPlace === 'function') { dropdownEl._tnAcPlace(); return; }
	var r = inputEl.getBoundingClientRect(), st = dropdownEl.style;
	st.left = r.left + 'px';
	st.width = r.width + 'px';
	st.boxSizing = 'border-box';
	st.margin = '0';
	st.top = (r.bottom + 4) + 'px';
	st.bottom = 'auto';
	st.maxHeight = '';
	var dialog = inputEl.closest('.tn-overlay'), footer = dialog && dialog.querySelector('.tn-modal-footer');
	if (!footer) return;
	var cap = parseFloat(getComputedStyle(dropdownEl).maxHeight) || 220;
	var below = footer.getBoundingClientRect().top - r.bottom - 10;
	if (below >= 120) { st.maxHeight = Math.min(cap, below) + 'px'; return; }
	st.maxHeight = Math.max(80, Math.min(cap, r.top - 12)) + 'px';
	st.top = Math.max(4, r.top - 4 - dropdownEl.offsetHeight) + 'px';
}
// Keyboard for those dropdowns: Up/Down move through the results, Enter picks the marked one
// (rows are picked on mousedown), Escape closes the list and leaves the dialog open. The
// Quick Bracket seat editor has its own.
var _tnAcSeq = 0;
document.addEventListener('keydown', function(e) {
	var input = e.target, list = input && input._tnAcList;
	if (!list || list.classList.contains('tn-qb-ac')) return;
	if (!list.classList.contains('kn-ac-open')) { input.setAttribute('aria-expanded', 'false'); return; }
	var cur = list.querySelector('.tn-ac-hi');
	if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
		var items = Array.prototype.slice.call(list.querySelectorAll('.kn-ac-item:not(.kn-ac-empty)'));
		if (!items.length) return;
		e.preventDefault();
		var i = items.indexOf(cur), n = items.length;
		var next = items[e.key === 'ArrowDown' ? (i + 1) % n : (i <= 0 ? n - 1 : i - 1)];
		if (cur) { cur.classList.remove('tn-ac-hi'); cur.removeAttribute('aria-selected'); }
		items.forEach(function(it, k) { it.id = list.id + '-' + k; it.setAttribute('role', 'option'); });
		next.classList.add('tn-ac-hi');
		next.setAttribute('aria-selected', 'true');
		input.setAttribute('aria-activedescendant', next.id);
		next.scrollIntoView({ block: 'nearest' });
	} else if (e.key === 'Enter' && cur) {
		e.preventDefault(); e.stopPropagation();
		cur.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
		input.setAttribute('aria-expanded', 'false');
		input.removeAttribute('aria-activedescendant');
	} else if (e.key === 'Escape') {
		e.preventDefault(); e.stopPropagation();
		list.classList.remove('kn-ac-open');
		input.setAttribute('aria-expanded', 'false');
		input.removeAttribute('aria-activedescendant');
	}
}, true);
function tnFixedAcPosition(inputEl, dropdownEl) {
	// Move the dropdown to <body> so position:fixed resolves against the
	// viewport. Inside the modals, .tn-modal-box has a transform, which makes
	// it the containing block for fixed descendants (and .tn-modal-body clips
	// via overflow); appending to body escapes both.
	if (dropdownEl.parentNode !== document.body) {
		document.body.appendChild(dropdownEl);
	}
	dropdownEl.style.position = 'fixed';
	dropdownEl.style.right    = 'auto';
	dropdownEl.style.zIndex   = 'var(--z-modal-top)';
	tnPlaceFixedAc(inputEl, dropdownEl);
	dropdownEl._tnAcInput = inputEl;
	inputEl._tnAcList = dropdownEl;
	if (!dropdownEl.id) dropdownEl.id = 'tn-ac-' + (++_tnAcSeq);
	dropdownEl.setAttribute('role', 'listbox');
	inputEl.setAttribute('role', 'combobox');
	inputEl.setAttribute('aria-autocomplete', 'list');
	inputEl.setAttribute('aria-controls', dropdownEl.id);
	inputEl.setAttribute('aria-expanded', 'true');
	inputEl.removeAttribute('aria-activedescendant');

	// revised.js re-anchors every open .kn-ac-results to the nearest text input
	// in its parent (a class-change observer plus scroll/resize). Once the
	// dropdown lives on <body> that is the wrong input, so it opened at the top
	// left of the screen. This observer is created after revised.js's, so on the
	// same class change it runs second and puts the dropdown back under its input.
	if (!dropdownEl._tnAcGuard && window.MutationObserver) {
		dropdownEl._tnAcGuard = new MutationObserver(function() {
			if (dropdownEl.classList.contains('kn-ac-open') && dropdownEl._tnAcInput) tnPlaceFixedAc(dropdownEl._tnAcInput, dropdownEl);
		});
		dropdownEl._tnAcGuard.observe(dropdownEl, { attributes: true, attributeFilter: ['class'] });
	}

	// --- Re-anchor while open (PHASE C0 Task 3) ---------------------------
	// The snapshot above is correct at call time, but inside a bottom sheet the
	// body scrolls and the soft keyboard resizes the viewport, so the fixed
	// dropdown drifts from its input. While the dropdown is OPEN, listen for
	// scroll (capture: catches the sheet body's inner scroll too) and
	// visualViewport/window resize, and re-snapshot. Listeners are attached
	// once per dropdown and torn down automatically the moment the dropdown is
	// no longer open (class removed) or detached from the DOM — so no leak and
	// DESKTOP is unaffected: on desktop the dropdown closes the same way and
	// the listeners self-remove; while open, a re-snapshot is a harmless no-op
	// (the input doesn't move on a non-scrolling desktop modal).
	if (!dropdownEl._tnAcReanchor) {
		var vv = window.visualViewport || null;
		var reposition = function(e) {
			// Stop + clean up once the dropdown is closed or removed.
			var open = dropdownEl.parentNode &&
				dropdownEl.classList.contains('kn-ac-open');
			if (!open) { teardown(); return; }
			// Scrolling the result list itself never moves the input.
			if (e && e.type === 'scroll' && e.target === dropdownEl) return;
			// A dropdown with its own placement (e.g. flip above the input)
			// supplies it as _tnAcPlace; defer to it so re-anchoring keeps it.
			tnPlaceFixedAc(dropdownEl._tnAcInput || inputEl, dropdownEl);
		};
		var teardown = function() {
			window.removeEventListener('scroll', reposition, true);
			window.removeEventListener('resize', reposition);
			if (vv) {
				vv.removeEventListener('resize', reposition);
				vv.removeEventListener('scroll', reposition);
			}
			dropdownEl._tnAcReanchor = null;
		};
		window.addEventListener('scroll', reposition, true); // capture: inner scrollers too
		window.addEventListener('resize', reposition);
		if (vv) {
			vv.addEventListener('resize', reposition);
			vv.addEventListener('scroll', reposition);
		}
		dropdownEl._tnAcReanchor = teardown;
	}
}
