// Tournament page: Search dropdowns: placement and keyboard.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// Helper: position an autocomplete dropdown with fixed coords (breaks out of modal)
// Re-place an open body-level dropdown under its input: its own placement
// (_tnAcPlace, e.g. flip above) when it has one, else straight below.
function tnPlaceFixedAc(inputEl, dropdownEl) {
	if (typeof dropdownEl._tnAcPlace === 'function') { dropdownEl._tnAcPlace(); return; }
	var r = inputEl.getBoundingClientRect();
	dropdownEl.style.left      = r.left + 'px';
	dropdownEl.style.width     = r.width + 'px';
	dropdownEl.style.top       = (r.bottom + 4) + 'px';
	dropdownEl.style.bottom    = 'auto';
	dropdownEl.style.maxHeight = '';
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
	var rect = inputEl.getBoundingClientRect();
	dropdownEl.style.position = 'fixed';
	dropdownEl.style.left     = rect.left + 'px';
	dropdownEl.style.width    = rect.width + 'px';
	dropdownEl.style.top      = (rect.bottom + 4) + 'px';
	dropdownEl.style.right    = 'auto';
	dropdownEl.style.bottom   = 'auto';
	dropdownEl.style.zIndex   = 'var(--z-modal-top)';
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
