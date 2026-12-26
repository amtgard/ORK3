// Tournament page: Phone view: mode switch, swipe, bottom sheets and the card deck (TnMobile), and the
// Individual | Team segmented control.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// Issue 2: Individual/Team segmented-control helpers (mirrors tn-...-firstround).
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
		// Make the .tn-seg behave like a form control with a .value, so the mobile
		// wizard (radioStep) and the desktop toggle share one source of truth.
		try {
			Object.defineProperty(seg, 'value', {
				configurable: true,
				get: function() { return tnSegGet(id); },
				set: function(v) { tnSegSet(id, v); }
			});
		} catch (e) { /* already defined */ }
		seg.addEventListener('click', function(e) {
			var b = e.target.closest('.tn-seg-btn'); if (!b || b.disabled) return;
			Array.prototype.forEach.call(seg.querySelectorAll('.tn-seg-btn'), function(x) { x.classList.remove('tn-seg-active'); });
			b.classList.add('tn-seg-active');
		});
	});
})();
document.title = 'ORK 3: ' + TnConfig.tournamentName;

// =============================================
// Mobile foundation (PHASE C0) — TnMobile namespace.
// Created with the `|| {}` idiom so sibling foundation tasks (swipe, sheet,
// deck) can extend it without clobbering. Other tasks depend on the EXACT
// names below: TnMobile.viewMode.init()/.set('mobile'|'desktop')/.isMobile(),
// the `tn:viewmodechange` event, the `tn-mobile` class on #tn-root, and the
// sessionStorage key `tnViewMode_<tournamentId>`.
// =============================================
window.TnMobile = window.TnMobile || {};
// Shared helpers (de-duped): single source for #tn-root lookup and the
// mobile-view predicate. Local wrappers across the IIFEs delegate here.
TnMobile._rootEl = function() { return document.getElementById('tn-root'); };
TnMobile.isMobile = function() { return !!(TnMobile.viewMode && TnMobile.viewMode.isMobile && TnMobile.viewMode.isMobile()); };
(function() {
	var MQ_QUERY  = '(max-width:768px)';
	var STORE_KEY = 'tnViewMode_' + TnConfig.tournamentId;

	function rootEl()  { return TnMobile._rootEl(); }
	function stored()  { try { return sessionStorage.getItem(STORE_KEY); } catch (e) { return null; } }
	function persist(v) { try { sessionStorage.setItem(STORE_KEY, v); } catch (e) {} }

	var _mobile = false;   // current resolved state
	var _pill   = null;    // floating toggle pill element

	function applyClass(isMobile) {
		_mobile = !!isMobile;
		// Toggle on <body>, NOT #tn-root: the modal overlays/sheets are siblings of
		// #tn-root, so a class on #tn-root can't match `.tn-mobile .tn-overlay` rules.
		document.body.classList.toggle('tn-mobile', _mobile);
		var root = rootEl();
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
// Swipe utility (PHASE C0 Task 2) — TnMobile.swipe.
//
//   var destroy = TnMobile.swipe(el, {
//       onLeft, onRight, onUp, onDown,   // all optional
//       threshold: 40,                   // min primary-axis distance to fire
//       restraint: 60                    // max cross-axis drift allowed
//   });
//   destroy();                           // detach listeners (re-mount-safe)
//
// Behavior:
//   - touchstart records the origin (x, y, time).
//   - touchmove axis-LOCKS to the dominant axis once |dx| OR |dy| first
//     exceeds START_DELTA (10px); once locked it stays that axis for the
//     whole gesture, so vertical scroll never masquerades as a horizontal
//     swipe (and vice-versa).
//   - touchend fires the matching callback ONLY when the primary-axis travel
//     is >= threshold AND the cross-axis drift is <= restraint.
//
// GESTURE-ARBITRATION CONTRACT (critical — C1 consumers rely on this):
// the swipe is fully SUPPRESSED (no callback, no interference with native
// scroll) when EITHER:
//   (a) the touchstart target is, or is inside, an element matching
//       [data-tn-no-swipe] (drag handles, sliders, etc.), OR
//   (b) TnMobile.dragActive === true (set by the touch-DnD reorder while a
//       drag is live). NOTE: dragActive is intentionally only READ here; a
//       later task owns setting it. An undefined property reads falsy, which
//       is the correct default.
//
// Listeners are registered {passive:true} — this utility NEVER calls
// preventDefault, so it stays scroll-friendly and lets the browser optimize.
// =============================================
(function() {
	TnMobile.swipe = function(el, opts) {
		if (!el) return function() {};
		opts = opts || {};
		var threshold = (typeof opts.threshold === 'number') ? opts.threshold : 40;
		var restraint = (typeof opts.restraint === 'number') ? opts.restraint : 60;
		var START_DELTA = 10; // px before we commit to an axis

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
				if (Math.abs(dx) >= threshold && Math.abs(dy) <= restraint) {
					if (dx < 0) { if (opts.onLeft)  opts.onLeft(e);  }
					else        { if (opts.onRight) opts.onRight(e); }
				}
			} else if (axis === 'y') {
				if (Math.abs(dy) >= threshold && Math.abs(dx) <= restraint) {
					if (dy < 0) { if (opts.onUp)   opts.onUp(e);   }
					else        { if (opts.onDown) opts.onDown(e); }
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
// Bottom-sheet + action-sheet primitive (PHASE C0 Task 3) — TnMobile.sheet.
//
// API (C1 tracks depend on these EXACT names):
//   TnMobile.sheet.open(el, { variant, onDismiss })
//   TnMobile.sheet.close(el)
//   TnMobile.sheet.actionSheet([{ label, danger, onTap }, ...])  -> element
//
// NO DOM DUPLICATION CONTRACT:
//   A sheet is a `.tn-mobile`-only PRESENTATION of an EXISTING `.tn-overlay`
//   element. `open(el)`/`close(el)` simply add/remove the same `.tn-open`
//   class the existing tnOpenModal/tnCloseModal use, so the existing
//   open/close transitions and DESKTOP centered-overlay behavior are
//   untouched. Under `.tn-mobile`, CSS re-styles that same markup into a
//   bottom sheet; on desktop it stays a centered overlay. The only extra
//   behavior `open` layers on is: backdrop-tap dismiss + swipe-down dismiss +
//   keyboard-safe height tracking — all of which are harmless on desktop
//   (swipe is touch-only; backdrop-tap matches the existing overlay UX).
//
//   `actionSheet(items)` is the ONE case that builds fresh DOM (there is no
//   existing markup for a generic option menu); it builds a `.tn-overlay`
//   styled with the `tn-sheet--action` auto-height variant and opens it via
//   the same `open()` path, then removes itself from the DOM on close.
//
// KEYBOARD-SAFE HEIGHT: while a sheet is open we set `--tn-vvh` on #tn-root to
// the visualViewport height (px) so the sheet's `max-height` (and thus its
// sticky footer) tracks the area above the soft keyboard. When
// `window.visualViewport` is undefined the var is left unset and the CSS falls
// back to its `92dvh`/`92vh` declarations.
// =============================================
(function() {
	function rootEl() { return TnMobile._rootEl(); }
	function isMobile() { return TnMobile.isMobile(); }

	// --- visualViewport height tracking (shared by all open sheets) ---
	var _vvCount = 0;          // number of currently-open sheets needing the var
	function applyVvh() {
		var root = rootEl();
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
			var root = rootEl();
			if (root) root.style.removeProperty('--tn-vvh');
		}
	}

	// --- Focus trap (lightweight) ---
	var FOCUSABLE = 'a[href],area[href],input:not([disabled]),select:not([disabled]),' +
		'textarea:not([disabled]),button:not([disabled]),[tabindex]:not([tabindex="-1"])';
	function trapFocus(box, e) {
		if (e.key !== 'Tab') return;
		var nodes = box.querySelectorAll(FOCUSABLE);
		if (!nodes.length) return;
		var first = nodes[0], last = nodes[nodes.length - 1];
		if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
		else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
	}

	TnMobile.sheet = {
		// open(el, opts): present an existing .tn-overlay element as a sheet
		// (mobile) or centered overlay (desktop). opts.variant === 'action'
		// applies the auto-height action-sheet style. opts.onDismiss runs on
		// backdrop-tap / swipe-down / Esc dismissal.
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
			if (!isMobile()) {
				el._tnSheet = { opts: opts, mobile: false };
				return el;
			}

			startVvTracking();

			// Backdrop-tap to dismiss (tap on the overlay itself, not the box).
			var onBackdrop = function(ev) {
				if (ev.target === el) TnMobile.sheet.close(el);
			};
			el.addEventListener('click', onBackdrop);

			// Swipe-down on the box dismisses (per the foundation swipe util).
			var destroySwipe = box
				? TnMobile.swipe(box, { onDown: function() { TnMobile.sheet.close(el); }, threshold: 50 })
				: function() {};

			// Esc to dismiss + focus trap.
			var onKey = function(ev) {
				if (ev.key === 'Escape') { ev.preventDefault(); TnMobile.sheet.close(el); return; }
				if (box) trapFocus(box, ev);
			};
			document.addEventListener('keydown', onKey);

			el._tnSheet = {
				opts: opts,
				mobile: true,
				onBackdrop: onBackdrop,
				destroySwipe: destroySwipe,
				onKey: onKey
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
				document.removeEventListener('keydown', st.onKey);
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
		var root = rootEl();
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
				document.removeEventListener('keydown', st.onKey);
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
// Card-deck primitive (PHASE C0 Task 4) — TnMobile.deck.
//
// API (Track R depends on these EXACT names):
//   var handle = TnMobile.deck.mount(container, {
//       items,           // array of objects, each with a stable `id` (string|number)
//       renderFull,      // fn(item) -> HTML STRING for the lead (full) card body
//       renderCompact,   // fn(item) -> HTML STRING for a compact on-deck card body
//       onLeadChange     // fn(leadId) — optional; fired whenever the lead changes
//   });
//   handle.setLead(id)   // jump: make item with `id` the full lead (Bout-List contract)
//   handle.update(items) // re-render with a new array, preserving current lead by id
//   handle.getLeadId()   // current lead id (convenience)
//   handle.destroy()     // tear down swipe + clear container
//
// RENDER CONTRACT: renderFull/renderCompact return HTML STRINGS (matching this
//   file's templating conventions). The primitive wraps each in the
//   `.tn-deck-card--full` / `.tn-deck-card--compact` chrome.
//
// WINDOWING: the primitive renders the lead FULL + the REST compact for whatever
//   array it is given. It does NOT slice/window internally — the CONSUMER passes a
//   pre-sliced array (e.g. Track R passes current + next 2 = 3 items). This keeps
//   the "current + next N" policy out of the primitive.
//
// GESTURES: swipe-left = advance lead (next item), swipe-right = previous item,
//   clamped to [0, items.length-1]; tapping a compact card promotes it to lead.
//   Uses TnMobile.swipe, so it honors [data-tn-no-swipe] + TnMobile.dragActive.
//
// onLeadChange fires only when the lead id ACTUALLY changes (no redundant calls).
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
				setLead:   setLead,
				update:    update,
				getLeadId: currentLeadId,
				destroy:   destroy
			};
		}
	};
})();
