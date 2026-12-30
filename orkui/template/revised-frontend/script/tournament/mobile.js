// Tournament page: Phone view: mode switch, swipe, bottom sheets and the card deck (TnMobile), and the
// Individual | Team segmented control.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// A segmented control (.tn-seg): the value of its lit button.
function tnSegGet(id) {
	var el = document.getElementById(id); if (!el) return '';
	var a = el.querySelector('.tn-seg-btn.tn-seg-active');
	return a ? a.getAttribute('data-val') : '';
}
function tnSegSet(id, val) {
	var el = document.getElementById(id); if (!el) return;
	Array.prototype.forEach.call(el.querySelectorAll('.tn-seg-btn'), function(b) {
		b.classList.toggle('tn-seg-active', b.getAttribute('data-val') === val);
	});
}
(function() {
	['tn-addbracket-participants', 'tn-editbracket-participants'].forEach(function(id) {
		var seg = document.getElementById(id); if (!seg) return;
		// A .value, like a form field's: the phone's steps (radioStep) read and write it.
		Object.defineProperty(seg, 'value', {
			configurable: true,
			get: function() { return tnSegGet(id); },
			set: function(v) { tnSegSet(id, v); }
		});
		seg.addEventListener('click', function(e) {
			var b = e.target.closest('.tn-seg-btn');
			if (b && !b.disabled) tnSegSet(id, b.getAttribute('data-val'));
		});
	});
})();
document.title = 'ORK 3: ' + TnConfig.tournamentName;

// =============================================
// TnMobile: the phone view. viewMode decides whether it is on (a narrow screen, unless the
// person chose Desktop view: kept in sessionStorage as tnViewMode_<tournamentId>), puts the
// tn-mobile class on <body> and fires tn:viewmodechange on #tn-root. swipe, sheet and deck
// are below.
// =============================================
window.TnMobile = window.TnMobile || {};
TnMobile.isMobile = function() { return TnMobile.viewMode.isMobile(); };
(function() {
	var MQ_QUERY  = '(max-width:768px)';
	var STORE_KEY = 'tnViewMode_' + TnConfig.tournamentId;

	function stored()  { try { return sessionStorage.getItem(STORE_KEY); } catch (e) { return null; } }
	function persist(v) { try { sessionStorage.setItem(STORE_KEY, v); } catch (e) {} }

	var _mobile = false;   // current resolved state
	var _pill   = null;    // floating toggle pill element

	function applyClass(isMobile) {
		_mobile = !!isMobile;
		// Toggle on <body>, NOT #tn-root: the modal overlays/sheets are siblings of
		// #tn-root, so a class on #tn-root can't match `.tn-mobile .tn-overlay` rules.
		document.body.classList.toggle('tn-mobile', _mobile);
		var root = document.getElementById('tn-root');
		if (root) {
			root.dispatchEvent(new CustomEvent('tn:viewmodechange', {
				bubbles: true,
				detail: { mode: _mobile ? 'mobile' : 'desktop', isMobile: _mobile }
			}));
		}
		updatePill();
	}

	function updatePill() {
		if (!_pill) return;
		// Pill shows the mode you'd switch TO.
		var toDesktop = _mobile;
		var label = toDesktop ? 'Desktop view' : 'Mobile view';
		var icon  = toDesktop ? 'fa-desktop'   : 'fa-mobile-alt';
		_pill.innerHTML = '<i class="fas ' + icon + '"></i><span>' + label + '</span>';
		_pill.setAttribute('data-tip', label);
		_pill.setAttribute('aria-label', label);
	}

	function renderPill() {
		if (_pill) return;
		_pill = document.createElement('button');
		_pill.type = 'button';
		_pill.className = 'tn-mq-toggle';
		_pill.addEventListener('click', function() {
			TnMobile.viewMode.set(_mobile ? 'desktop' : 'mobile');
		});
		document.body.appendChild(_pill);
		updatePill();
	}

	TnMobile.viewMode = {
		init: function() {
			renderPill();
			// Desktop width always renders desktop; the view override (and the
			// toggle pill, hidden by CSS above 768px) only apply at mobile width.
			var mql = window.matchMedia(MQ_QUERY);
			function resolve() {
				if (!mql.matches) { applyClass(false); return; }   // desktop width -> desktop
				applyClass(stored() !== 'desktop');                // mobile width -> mobile unless user chose desktop
			}
			resolve();
			var onChange = function() { resolve(); };
			if (mql.addEventListener)    mql.addEventListener('change', onChange);
			else if (mql.addListener)    mql.addListener(onChange); // legacy Safari
		},
		set: function(mode) {
			var isMobile = (mode === 'mobile');
			persist(isMobile ? 'mobile' : 'desktop'); // manual override
			applyClass(isMobile); // applyClass dispatches tn:viewmodechange
		},
		isMobile: function() { return _mobile; }
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function() { TnMobile.viewMode.init(); });
	} else {
		TnMobile.viewMode.init();
	}
})();

// =============================================
// TnMobile.swipe(el, { onLeft, onRight, onDown, threshold }) -> destroy()
//   All optional. threshold: the least travel that counts, in px (40).
//
// The axis is locked once the finger has moved START_DELTA, so a scroll is never taken for a
// sideways swipe. A swipe does nothing when it starts on or in [data-tn-no-swipe] (drag
// handles, sliders), or while TnMobile.dragActive is true (a seed row is being dragged, see
// bracket-cards.js). The listeners are passive: scrolling is never blocked.
// =============================================
(function() {
	TnMobile.swipe = function(el, opts) {
		if (!el) return function() {};
		opts = opts || {};
		var threshold = (typeof opts.threshold === 'number') ? opts.threshold : 40;
		var START_DELTA = 10; // px before we commit to an axis
		var RESTRAINT = 60;   // px of drift allowed across the swipe's axis

		var startX = 0, startY = 0;
		var axis = null;        // null | 'x' | 'y' — locked once set
		var tracking = false;   // false when the gesture is suppressed
		var PASSIVE = { passive: true };

		function suppressed(target) {
			// (b) a live touch-DnD drag wins over any swipe.
			if (TnMobile.dragActive) return true;
			// (a) gesture starting on / inside an opt-out element.
			if (target && target.closest && target.closest('[data-tn-no-swipe]')) return true;
			return false;
		}

		function onStart(e) {
			var t = e.touches && e.touches[0];
			if (!t) { tracking = false; return; }
			if (suppressed(e.target)) { tracking = false; return; }
			tracking = true;
			axis = null;
			startX = t.clientX;
			startY = t.clientY;
		}

		function onMove(e) {
			if (!tracking) return;
			// dragActive can flip mid-gesture; respect it immediately.
			if (TnMobile.dragActive) { tracking = false; return; }
			var t = e.touches && e.touches[0];
			if (!t) return;
			if (axis) return; // already locked
			var dx = Math.abs(t.clientX - startX);
			var dy = Math.abs(t.clientY - startY);
			if (dx > START_DELTA || dy > START_DELTA) {
				axis = (dx >= dy) ? 'x' : 'y';
			}
		}

		function onEnd(e) {
			if (!tracking) return;
			tracking = false;
			if (TnMobile.dragActive) return;
			var t = (e.changedTouches && e.changedTouches[0]);
			if (!t) return;
			var dx = t.clientX - startX;
			var dy = t.clientY - startY;
			if (axis === 'x') {
				if (Math.abs(dx) >= threshold && Math.abs(dy) <= RESTRAINT) {
					if (dx < 0) { if (opts.onLeft)  opts.onLeft(e);  }
					else        { if (opts.onRight) opts.onRight(e); }
				}
			} else if (axis === 'y') {
				if (Math.abs(dy) >= threshold && Math.abs(dx) <= RESTRAINT) {
					if (dy > 0 && opts.onDown) opts.onDown(e);
				}
			}
		}

		function onCancel() { tracking = false; axis = null; }

		el.addEventListener('touchstart',  onStart,  PASSIVE);
		el.addEventListener('touchmove',   onMove,   PASSIVE);
		el.addEventListener('touchend',    onEnd,    PASSIVE);
		el.addEventListener('touchcancel', onCancel, PASSIVE);

		return function destroy() {
			el.removeEventListener('touchstart',  onStart,  PASSIVE);
			el.removeEventListener('touchmove',   onMove,   PASSIVE);
			el.removeEventListener('touchend',    onEnd,    PASSIVE);
			el.removeEventListener('touchcancel', onCancel, PASSIVE);
		};
	};
})();

// =============================================
// TnMobile.sheet: bottom sheets.
//   open(el, { variant, onDismiss })   close(el)
//   actionSheet([{ label, danger, onTap }, ...]) -> element
//
// open() presents an existing .tn-overlay: it adds the same .tn-open class as tnOpenModal, and
// the .tn-mobile CSS makes that markup a sheet (on a desktop it stays a centered overlay). On a
// phone it adds: tap the backdrop or swipe down to close, and a height that follows the soft
// keyboard. actionSheet() is the only one that builds its own markup, removed on close.
//
// While a sheet is open, --tn-vvh on #tn-root is the visible height in px, so the footer stays
// above the keyboard. Without window.visualViewport the CSS falls back to dvh/vh.
// =============================================
(function() {
	// --- visualViewport height tracking (shared by all open sheets) ---
	var _vvCount = 0;          // number of currently-open sheets needing the var
	function applyVvh() {
		var root = document.getElementById('tn-root');
		if (!root) return;
		var vv = window.visualViewport;
		if (vv) root.style.setProperty('--tn-vvh', vv.height + 'px');
		// No fallback assignment: CSS handles the undefined case via dvh/vh.
	}
	function onVvResize() { if (_vvCount > 0) applyVvh(); }
	if (window.visualViewport) {
		window.visualViewport.addEventListener('resize', onVvResize);
		window.visualViewport.addEventListener('scroll', onVvResize);
	}
	function startVvTracking() {
		_vvCount++;
		applyVvh();
	}
	function stopVvTracking() {
		_vvCount = Math.max(0, _vvCount - 1);
		if (_vvCount === 0) {
			var root = document.getElementById('tn-root');
			if (root) root.style.removeProperty('--tn-vvh');
		}
	}

	var FOCUSABLE = 'a[href],area[href],input:not([disabled]),select:not([disabled]),' +
		'textarea:not([disabled]),button:not([disabled]),[tabindex]:not([tabindex="-1"])';

	TnMobile.sheet = {
		// open(el, opts): present an existing .tn-overlay element as a sheet
		// (mobile) or centered overlay (desktop). opts.variant === 'action'
		// applies the auto-height action-sheet style. opts.onDismiss runs on
		// backdrop-tap / swipe-down / Esc dismissal. Esc and Tab are handled in core.js, which
		// acts on the topmost overlay only.
		open: function(el, opts) {
			if (!el) return;
			if (el._tnSheet) return el; // already open — avoid duplicate listeners / _vvCount drift
			opts = opts || {};
			var box = el.querySelector('.tn-modal-box');

			if (opts.variant === 'action') el.classList.add('tn-sheet--action');

			// Reuse the existing overlay open transition.
			el.classList.add('tn-open');

			// Everything below is the mobile sheet layer. On desktop the element
			// is just a normal centered overlay — skip the sheet-only bindings so
			// desktop behavior is identical to tnOpenModal.
			if (!TnMobile.isMobile()) {
				el._tnSheet = { opts: opts, mobile: false };
				return el;
			}

			startVvTracking();

			// Backdrop-tap to dismiss (tap on the overlay itself, not the box).
			var onBackdrop = function(ev) {
				if (ev.target === el) TnMobile.sheet.close(el);
			};
			el.addEventListener('click', onBackdrop);

			// Swipe-down on the box dismisses.
			var destroySwipe = box
				? TnMobile.swipe(box, { onDown: function() { TnMobile.sheet.close(el); }, threshold: 50 })
				: function() {};

			el._tnSheet = {
				opts: opts,
				mobile: true,
				onBackdrop: onBackdrop,
				destroySwipe: destroySwipe
			};

			// Move focus into the sheet (first focusable, else the box).
			if (box) {
				var f = box.querySelector(FOCUSABLE);
				if (f) { try { f.focus(); } catch (e) {} }
			}
			return el;
		},

		// close(el): reverse the open animation and fire onDismiss. Tears down
		// every listener/tracker open() attached so there is no leak.
		close: function(el) {
			if (!el) return;
			var st = el._tnSheet || null;
			el.classList.remove('tn-open');

			if (st && st.mobile) {
				el.removeEventListener('click', st.onBackdrop);
				if (st.destroySwipe) st.destroySwipe();
				stopVvTracking();
			}

			// Close any autocomplete dropdowns this sheet opened (they live on
			// <body>; their re-anchor listeners self-tear-down on close).
			document.querySelectorAll('.kn-ac-results.kn-ac-open')
				.forEach(function(d) { d.classList.remove('kn-ac-open'); });

			var onDismiss = st && st.opts && st.opts.onDismiss;

			// Action sheets are freshly built; remove from DOM after the
			// transition so they don't accumulate. Match the .2s overlay anim.
			if (el.classList.contains('tn-sheet--action')) {
				setTimeout(function() {
					if (el.parentNode) el.parentNode.removeChild(el);
				}, 250);
			}
			el._tnSheet = null;
			if (el._tnOnClose) setTimeout(el._tnOnClose, 0);
			if (typeof onDismiss === 'function') onDismiss();
		},

		// actionSheet(items): build + open a content-sized action menu.
		// items: [{ label, danger?, onTap }]. Returns the overlay element.
		actionSheet: function(items) {
			items = items || [];
			var el = document.createElement('div');
			el.className = 'tn-overlay';
			var box = document.createElement('div');
			box.className = 'tn-modal-box';
			box.style.width = '100%';
			var list = document.createElement('div');
			list.className = 'tn-sheet-action-list';

			items.forEach(function(it) {
				var b = document.createElement('button');
				b.type = 'button';
				b.className = 'tn-sheet-action-item' + (it.danger ? ' tn-sheet-action--danger' : '');
				b.textContent = it.label || '';
				b.addEventListener('click', function() {
					TnMobile.sheet.close(el);
					if (typeof it.onTap === 'function') it.onTap();
				});
				list.appendChild(b);
			});

			// Always offer a cancel row.
			var cancel = document.createElement('button');
			cancel.type = 'button';
			cancel.className = 'tn-sheet-action-item tn-sheet-action-cancel';
			cancel.textContent = 'Cancel';
			cancel.addEventListener('click', function() { TnMobile.sheet.close(el); });
			list.appendChild(cancel);

			box.appendChild(list);
			el.appendChild(box);
			document.body.appendChild(el);

			// Force reflow so the slide-up transition runs from the closed state.
			void el.offsetWidth;
			TnMobile.sheet.open(el, { variant: 'action' });
			return el;
		}
	};

	// On switch to DESKTOP, any open sheet reverts to centered-overlay behavior:
	// drop the sheet-only listeners/trackers and the action variant marker, but
	// keep the overlay OPEN (it's still a valid centered modal on desktop). The
	// CSS sheet rules are gated on `.tn-mobile`, so removing that class (done by
	// viewMode) is what visually reverts it; here we just clean up the JS layer.
	(function bindViewModeRevert() {
		var root = document.getElementById('tn-root');
		if (!root) {
			document.addEventListener('DOMContentLoaded', bindViewModeRevert);
			return;
		}
		root.addEventListener('tn:viewmodechange', function(ev) {
			if (ev.detail && ev.detail.isMobile) return; // only on -> desktop
			document.querySelectorAll('.tn-overlay.tn-open').forEach(function(el) {
				var st = el._tnSheet;
				if (!st || !st.mobile) return;
				el.removeEventListener('click', st.onBackdrop);
				if (st.destroySwipe) st.destroySwipe();
				stopVvTracking();
				// Freshly-built action sheets have no desktop home — close them.
				if (el.classList.contains('tn-sheet--action')) {
					TnMobile.sheet.close(el);
				} else {
					// Existing overlay: keep open as a centered modal.
					st.mobile = false;
				}
			});
		});
	})();
})();

// =============================================
// TnMobile.deck: one full "lead" card with the others compact below it (next-up.js).
//   var handle = TnMobile.deck.mount(container, {
//       items,           // objects with a stable id (string|number)
//       renderFull,      // fn(item) -> HTML string for the lead card's body
//       renderCompact,   // fn(item) -> HTML string for a compact card's body
//       onLeadChange     // fn(leadId), optional: only when the lead really changes
//   });
//   handle.setLead(id)   // make that item the lead
//   handle.update(items) // re-render, keeping the lead when it is still there
//   handle.destroy()
//
// Every item given is shown: the caller passes only the few it wants. Swipe left for the next
// item, right for the previous; tapping a compact card makes it the lead.
// =============================================
(function() {
	function idOf(item) { return (item && item.id != null) ? item.id : null; }

	// Find the array index of a given id; -1 if absent. Loose-ish compare so a
	// numeric id and its string form match (HTML data attrs round-trip as strings).
	function indexOfId(items, id) {
		if (id == null) return -1;
		for (var i = 0; i < items.length; i++) {
			var iid = idOf(items[i]);
			if (iid === id || String(iid) === String(id)) return i;
		}
		return -1;
	}

	function clamp(n, lo, hi) { return n < lo ? lo : (n > hi ? hi : n); }

	TnMobile.deck = {
		mount: function(container, opts) {
			if (!container) return null;
			opts = opts || {};
			var items        = Array.isArray(opts.items) ? opts.items.slice() : [];
			var renderFull   = opts.renderFull   || function() { return ''; };
			var renderCompact= opts.renderCompact || function() { return ''; };
			var onLeadChange = opts.onLeadChange || null;

			var leadIndex = 0;        // index into `items` that is the FULL lead
			var lastLeadId = undefined; // last id we announced via onLeadChange
			var destroySwipe = null;

			function currentLeadId() {
				return items.length ? idOf(items[leadIndex]) : null;
			}

			// Announce a lead change, but only if the id actually moved.
			function announce() {
				var id = currentLeadId();
				if (id === lastLeadId) return;
				lastLeadId = id;
				if (onLeadChange) onLeadChange(id);
			}

			function render() {
				// Build fresh DOM; full re-render is fine for these small lists.
				container.classList.add('tn-deck');
				container.innerHTML = '';
				leadIndex = clamp(leadIndex, 0, Math.max(0, items.length - 1));

				items.forEach(function(item, i) {
					var card = document.createElement('div');
					if (i === leadIndex) {
						card.className = 'tn-deck-card tn-deck-card--full';
						card.innerHTML = renderFull(item);
					} else {
						card.className = 'tn-deck-card tn-deck-card--compact';
						card.setAttribute('data-tn-deck-id', String(idOf(item)));
						card.innerHTML = renderCompact(item);
						// Tap-to-promote. (closure binds the item's id at render time)
						(function(promoteId) {
							card.addEventListener('click', function() { setLead(promoteId); });
						})(idOf(item));
					}
					container.appendChild(card);
				});
			}

			// --- Lead movement helpers (all funnel through here) ---
			function setLeadIndex(nextIndex) {
				if (!items.length) return;
				var clamped = clamp(nextIndex, 0, items.length - 1);
				if (clamped === leadIndex) return; // no-op: lead unchanged
				leadIndex = clamped;
				render();
				announce();
			}

			function setLead(id) {
				var idx = indexOfId(items, id);
				if (idx === -1) return;            // unknown id -> no-op
				setLeadIndex(idx);
			}

			function advance()  { setLeadIndex(leadIndex + 1); }
			function previous() { setLeadIndex(leadIndex - 1); }

			// --- Re-render with a new array, preserving the current lead by id ---
			function update(nextItems) {
				var prevLeadId = currentLeadId();
				items = Array.isArray(nextItems) ? nextItems.slice() : [];
				var keep = indexOfId(items, prevLeadId);
				leadIndex = (keep !== -1) ? keep : 0; // fall back to index 0 if gone
				render();
				announce();
			}

			function destroy() {
				if (destroySwipe) { destroySwipe(); destroySwipe = null; }
				container.innerHTML = '';
				container.classList.remove('tn-deck');
			}

			// Initial paint + swipe binding. Bind swipe ONCE on the container; it
			// reads the live `advance`/`previous` closures, so re-renders (which
			// replace child nodes) never leak listeners.
			render();
			destroySwipe = TnMobile.swipe(container, {
				onLeft:  function() { advance();  },
				onRight: function() { previous(); }
			});
			// Seed lastLeadId so the first real change announces (don't fire on mount).
			lastLeadId = currentLeadId();

			return {
				setLead: setLead,
				update:  update,
				destroy: destroy
			};
		}
	};
})();
