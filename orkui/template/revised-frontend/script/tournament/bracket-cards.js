// Tournament page: Brackets tab: cards, seeding order, generating a draw. Also the bracket and standings pills.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// Make a bracket the one on the Run tab: its hidden select, its pill and its heading.
window.tnSelectRunBracket = function(bracketId) {
	var bid = parseInt(bracketId, 10) || 0;
	var sel = document.getElementById('tn-bv-bracket-select');
	if (sel) sel.value = bid;
	document.querySelectorAll('#tn-tab-bracketviz .tn-bk-pill').forEach(function(b) {
		b.classList.toggle('tn-bk-pill-active', parseInt(b.dataset.bid, 10) === bid);
	});
	document.querySelectorAll('#tn-tab-bracketviz .tn-run-title').forEach(function(h) {
		h.hidden = parseInt(h.dataset.bid, 10) !== bid;
	});
};

// A pill on the Run tab.
window.tnBracketPillClick = function(btn, bracketId) {
	tnSelectRunBracket(bracketId);
	tnRenderBracketViz(bracketId);
};

window.tnGoToBracket = function(bracketId) {
	tnActivateTab('bracketviz');
	tnSelectRunBracket(bracketId);
	tnRenderBracketViz(bracketId);
};

// Re-render one Brackets-tab card (status badge, actions, participant list, match
// table) in place from freshly server-rendered markup:
// the same PHP that builds them on page load — so in-place refreshes don't leave
// the card saying 'Setup' / 'No matches generated yet' with a stale Generate button.
// Accepts one bracket id or an array of them, fetched in one request (just those cards).
window.tnRefreshBracketCard = function(bracketIds) {
	var bids = (Array.isArray(bracketIds) ? bracketIds : [bracketIds])
		.map(function(b) { return parseInt(b, 10) || 0; })
		.filter(function(b, i, a) { return b && a.indexOf(b) === i; });
	if (!bids.length) return Promise.resolve();
	return fetch(TnConfig.uir + 'Tournament/profile/' + TnConfig.tournamentId + '&cards=' + bids.join(','), { credentials: 'same-origin' })
		.then(function(r) { return r.text(); })
		.then(function(html) {
			var doc = new DOMParser().parseFromString(html, 'text/html');
			bids.forEach(function(bid) {
				var fresh = doc.getElementById('tn-bracket-' + bid);
				var card  = document.getElementById('tn-bracket-' + bid);
				if (!fresh || !card) return;
				// Don't swap a card out from under someone scoring its points grid
				// (focused grid control or a save in flight): retry once they leave the card.
				// Buttons never defer — confirms return focus to the card button that opened them.
				var ae = document.activeElement;
				var editing = !!(ae && card.contains(ae) && ae.closest('.tn-points-grid-scroll, .tn-points-grid')
					&& (/^(INPUT|TEXTAREA|SELECT)$/.test(ae.tagName) || ae.classList.contains('tn-pip')));
				if (editing || card.querySelector('[data-tn-saving="1"]')) {
					if (editing) {
						if (!card._tnRefreshDeferred) {
							card._tnRefreshDeferred = true;
							card.addEventListener('focusout', function onOut() {
								card.removeEventListener('focusout', onOut);
								card._tnRefreshDeferred = false;
								window.tnAfterResultRecorded(bid);
							});
						}
					} else {
						window.tnAfterResultRecorded(bid);
					}
					return;
				}
				var node = document.importNode(fresh, true);
				if (card.classList.contains('tn-collapsed')) node.classList.add('tn-collapsed');
				card.querySelectorAll('table.tn-match-results-table').forEach(tnDestroyDataTable);
				// A button of this card that had focus keeps it on its twin in the new card.
				var focused = ae && card.contains(ae) ? ae.getAttribute('onclick') : null;
				card.parentNode.replaceChild(node, card);
				if (focused) {
					var twin = Array.prototype.filter.call(node.querySelectorAll('[onclick]'), function(b) { return b.getAttribute('onclick') === focused; })[0];
					if (twin) twin.focus({ preventScroll: true });
				}
				window.tnFillPointsCards(node);
				var dnd = node.querySelector('.tn-dnd-list');
				if (dnd) window.tnInitDnd(dnd, bid);
				// The swapped-in card is fresh markup, so re-apply the DataTables init
				// DOMContentLoaded gave the original (the old instance left with the old node).
				node.querySelectorAll('table.tn-match-results-table').forEach(function(t) {
					tnInitDataTable(t, { csvName: 'Match Results' });
				});
			});
		})
		.catch(function(err) { console.warn('[tn] bracket card refresh failed', err); });
};

// Standings go stale after any result; refetch them the next time the Standings
// tab opens (see the tnActivateTab wrapper).
window.tnMarkStandingsDirty = function() { window._tnStandingsDirty = true; };

// Shared post-result hook for paths that refresh only the Run view (Record Result,
// quick win/bar, Next Up deck, ironman fast path): bring the Brackets-tab card and
// header stats in step and flag standings stale. Debounced so a rapid run of
// results (ironman streaks) costs one page fetch.
window.tnAfterResultRecorded = (function() {
	var pending = {}, timer = null;
	return function(bid) {
		window.tnMarkStandingsDirty();
		bid = parseInt(bid, 10) || 0;
		if (!bid) return;
		pending[bid] = true;
		clearTimeout(timer);
		timer = setTimeout(function() {
			var ids = Object.keys(pending);
			pending = {};
			window.tnRefreshBracketCard(ids);
		}, 600);
	};
})();

window.tnStandingsPillClick = function(btn, bracketId) {
	btn.closest('.tn-bk-pills').querySelectorAll('.tn-bk-pill').forEach(function(b) { b.classList.remove('tn-bk-pill-active'); });
	btn.classList.add('tn-bk-pill-active');
	tnShowStandings(bracketId);
};

window.tnShowStandings = function(bracketId) {
	var bid = String(bracketId);
	document.querySelectorAll('.tn-standings-section').forEach(function(s) {
		s.style.display = s.dataset.stbid === bid ? '' : 'none';
	});
	window.tnCenterActivePill(document.getElementById('tn-standings-pills'));
};
// Phone pill strips scroll sideways: keep the selected bracket in view.
window.tnCenterActivePill = function(strip) {
	if (!strip) return;
	requestAnimationFrame(function() {
		var act = strip.querySelector('.tn-bk-pill-active');
		if (!act || strip.scrollWidth <= strip.clientWidth + 2) return;
		var sr = strip.getBoundingClientRect(), ar = act.getBoundingClientRect();
		strip.scrollLeft += (ar.left - sr.left) - (strip.clientWidth - ar.width) / 2;
	});
};

// Jump to the Standings tab with a specific bracket pre-selected (used by the
// "View Standings" button on a completed ironman's timer row).
window.tnViewIronmanStandings = function(bracketId) {
	var panel = document.getElementById('tn-tab-standings');
	if (!panel) return; // no standings tab rendered (no standings data at load)
	tnActivateTab('standings');
	var pill = panel.querySelector('.tn-bk-pill[data-bid="' + bracketId + '"]');
	if (pill) tnStandingsPillClick(pill, bracketId);
	else tnShowStandings(bracketId);
};

// DataTables for the server-rendered read-only tables. Registered after the
// roster action-cell population (DOMContentLoaded listeners run in order), so
// every row is filled before paging detaches the off-page ones.
document.addEventListener('DOMContentLoaded', function() {
	tnInitRosterTable();
	tnInitTeamsTable();
	document.querySelectorAll('table.tn-match-results-table').forEach(function(t) {
		tnInitDataTable(t, { csvName: 'Match Results' });
	});
});

// ---- Drag-and-drop seed reorder ----
(function() {
	var dragSrc = null;

	// Renumber the seed circles to match the list's order.
	function renumberList(list) {
		list.querySelectorAll('li[data-pid]').forEach(function(item, idx) {
			var seedEl = item.querySelector('.tn-seed-enhanced') || item.querySelector('.tn-participant-seed');
			if (seedEl) seedEl.textContent = idx + 1;
		});
	}
	// Renumber and save the list as it now stands, after a mouse drop or a touch drop.
	// prevOrder: the rows as they were before the move, put back if the server refuses.
	function commitReorder(list, bracketId, prevOrder) {
		var newOrder = [];
		list.querySelectorAll('li[data-pid]').forEach(function(item) { newOrder.push(item.dataset.pid); });
		renumberList(list);
		function restoreOrder() {
			prevOrder.forEach(function(item) { list.appendChild(item); });
			renumberList(list);
			list.setAttribute('data-error', 'Reorder save failed — restored previous order');
			list.classList.add('tn-dnd-error');
			setTimeout(function() { list.classList.remove('tn-dnd-error'); list.removeAttribute('data-error'); }, 4000);
		}
		tnPost('bracket/' + bracketId + '/reorder', { Order: JSON.stringify(newOrder), TournamentId: TnConfig.tournamentId }).then(function(d) {
			if (!d || d.status !== 0) { console.warn('Reorder save failed', d); restoreOrder(); }
		}).catch(function(e) { console.warn('Reorder error', e); window.tnLost('the new order may or may not have saved', { reload: true }); });
	}

	var dndDocGuards = {}; // bracketId -> document-level touch guard (see initDnd)
	function initDnd(list, bracketId) {
		var items = list.querySelectorAll('li[data-pid]');
		items.forEach(function(li) {
			li.setAttribute('draggable', 'true');
			li.style.cursor = 'grab';

			li.addEventListener('dragstart', function(e) {
				dragSrc = li;
				e.dataTransfer.effectAllowed = 'move';
				li.style.opacity = '0.5';
			});
			li.addEventListener('dragend', function() {
				li.style.opacity = '';
				list.querySelectorAll('li[data-pid]').forEach(function(i) { i.classList.remove('tn-dnd-over'); });
			});
			li.addEventListener('dragover', function(e) {
				e.preventDefault();
				e.dataTransfer.dropEffect = 'move';
				if (li !== dragSrc) li.classList.add('tn-dnd-over');
			});
			li.addEventListener('dragleave', function() { li.classList.remove('tn-dnd-over'); });
			li.addEventListener('drop', function(e) {
				e.preventDefault();
				li.classList.remove('tn-dnd-over');
				if (!dragSrc || dragSrc === li) return;
				// Snapshot current order so we can revert if the save fails.
				var prevOrder = Array.prototype.slice.call(list.querySelectorAll('li[data-pid]'));
				// Insert dragSrc before this element
				var srcIdx = prevOrder.indexOf(dragSrc);
				var dstIdx = prevOrder.indexOf(li);
				if (srcIdx < dstIdx) list.insertBefore(dragSrc, li.nextSibling);
				else                 list.insertBefore(dragSrc, li);
				commitReorder(list, bracketId, prevOrder);
			});
		});

		initTouchDnd(list, bracketId);
	}

	// Touch: hold a row to lift it (HTML5 drag and drop does not fire on touch).
	// TnMobile.dragActive is true while a row is lifted, so TnMobile.swipe stands down.
	function initTouchDnd(list, bracketId) {
		var LONG_PRESS_MS = 320;   // hold before lifting
		var MOVE_CANCEL   = 10;    // px of finger travel that cancels a pending lift (= scroll)
		var EDGE_ZONE     = 60;    // px from container edge that triggers autoscroll
		var EDGE_SPEED    = 10;    // px per frame autoscroll

		var pressTimer = null;
		var lifted     = null;     // the <li> currently lifted
		var placeholder = null;    // gap element marking the drop slot
		var prevOrder  = null;     // snapshot for revert
		var startY = 0, startX = 0;
		var grabOffsetY = 0;       // touch.clientY - row top at lift
		var rowH = 0;
		var rafId = null, edgeDir = 0;
		var scroller = null;       // nearest scrollable ancestor (or null → window)
		var dragSiblings = null;   // cached non-lifted rows for this drag (avoids per-move querySelectorAll)

		function findScroller(el) {
			var n = el.parentElement;
			while (n && n !== document.body) {
				var oy = getComputedStyle(n).overflowY;
				if ((oy === 'auto' || oy === 'scroll') && n.scrollHeight > n.clientHeight) return n;
				n = n.parentElement;
			}
			return null;
		}

		function clearPress() {
			if (pressTimer) { clearTimeout(pressTimer); pressTimer = null; }
		}

		function stopAutoscroll() {
			edgeDir = 0;
			if (rafId) { cancelAnimationFrame(rafId); rafId = null; }
		}

		function autoscrollStep() {
			if (!edgeDir) { rafId = null; return; }
			if (scroller) scroller.scrollTop += edgeDir * EDGE_SPEED;
			else          window.scrollBy(0, edgeDir * EDGE_SPEED);
			rafId = requestAnimationFrame(autoscrollStep);
		}

		function startAutoscroll(dir) {
			if (edgeDir === dir) return;
			edgeDir = dir;
			if (dir && !rafId) rafId = requestAnimationFrame(autoscrollStep);
		}

		function liftRow(li, clientY) {
			prevOrder = Array.prototype.slice.call(list.querySelectorAll('li[data-pid]'));
			scroller = findScroller(list);
			var rect = li.getBoundingClientRect();
			rowH = rect.height;
			grabOffsetY = clientY - rect.top;
			// Placeholder gap holds the slot height so the list doesn't collapse.
			placeholder = document.createElement('li');
			placeholder.className = 'tn-dnd-placeholder';
			placeholder.style.height = rowH + 'px';
			li.parentNode.insertBefore(placeholder, li.nextSibling);
			li.classList.add('tn-dnd-lifted');
			li.style.width = rect.width + 'px';
			li.style.left = rect.left + 'px';
			li.style.top = rect.top + 'px';
			lifted = li;
			TnMobile.dragActive = true;
			// Cache the sibling set once (rebuilt when the placeholder moves) so
			// moveLifted doesn't re-query the DOM on every touchmove.
			refreshDragSiblings();
			// Non-passive list touchmove only exists while a drag is live (registered
			// here, removed in endLift) so idle scrolling stays smooth.
			list.addEventListener('touchmove', onListTouchMove, { passive: false });
			if (navigator.vibrate) { try { navigator.vibrate(15); } catch (e) {} }
			moveLifted(clientY);
		}

		// Rebuild the cached non-lifted sibling set (called at lift and whenever the
		// placeholder is repositioned, since that changes DOM order).
		function refreshDragSiblings() {
			dragSiblings = Array.prototype.slice.call(list.querySelectorAll('li[data-pid]:not(.tn-dnd-lifted)'));
		}

		function moveLifted(clientY) {
			// Position the fixed lifted row to follow the finger.
			lifted.style.top = (clientY - grabOffsetY) + 'px';
			// Find the sibling whose midpoint we've crossed and move the placeholder.
			// Uses the cached sibling set (refreshed only when the placeholder moves).
			var siblings = dragSiblings || [];
			var target = null;
			for (var i = 0; i < siblings.length; i++) {
				var r = siblings[i].getBoundingClientRect();
				if (clientY < r.top + r.height / 2) { target = siblings[i]; break; }
			}
			if (target) {
				if (placeholder.nextSibling !== target) { list.insertBefore(placeholder, target); refreshDragSiblings(); }
			} else {
				if (placeholder !== list.lastElementChild) { list.appendChild(placeholder); refreshDragSiblings(); }
			}
		}

		// End a lift: take away its listener, placeholder and styling. Returns the order from
		// before it.
		function endLift() {
			var snapshot = prevOrder;
			list.removeEventListener('touchmove', onListTouchMove, { passive: false });
			if (placeholder.parentNode) placeholder.parentNode.removeChild(placeholder);
			lifted.classList.remove('tn-dnd-lifted');
			lifted.style.width = ''; lifted.style.left = ''; lifted.style.top = '';
			lifted = null; placeholder = null; prevOrder = null; dragSiblings = null;
			stopAutoscroll();
			TnMobile.dragActive = false;
			return snapshot;
		}

		function dropRow() {
			if (!lifted) return;
			list.insertBefore(lifted, placeholder);
			commitReorder(list, bracketId, endLift());
		}

		function cancelLift() {
			if (!lifted) return;
			// The placeholder follows the finger, so it no longer marks the original slot.
			endLift().forEach(function(item) { list.appendChild(item); });
			renumberList(list);
		}

		// Named so it can be add/removed per-drag (registered in liftRow, removed in
		// endLift). Non-passive so it can preventDefault the page scroll.
		function onListTouchMove(e) {
			if (!lifted) return;
			var t = e.touches && e.touches[0];
			if (!t) return;
			e.preventDefault(); // only fires when a lift is engaged
			moveLifted(t.clientY);
			// Edge autoscroll vs the live scroll-container edges (cheap: this rect
			// read piggybacks on the layout moveLifted already forced this frame).
			var scEdge = scroller ? scroller.getBoundingClientRect() : { top: 0, bottom: window.innerHeight };
			if (t.clientY < scEdge.top + EDGE_ZONE)      startAutoscroll(-1);
			else if (t.clientY > scEdge.bottom - EDGE_ZONE) startAutoscroll(1);
			else                                          startAutoscroll(0);
		}

		list.querySelectorAll('li[data-pid]').forEach(function(li) {
			var handle = li.querySelector('.tn-dnd-handle') || li;

			handle.addEventListener('touchstart', function(e) {
				if (lifted) return;
				var t = e.touches && e.touches[0];
				if (!t) return;
				startX = t.clientX; startY = t.clientY;
				clearPress();
				pressTimer = setTimeout(function() {
					pressTimer = null;
					liftRow(li, startY);
				}, LONG_PRESS_MS);
			}, { passive: true });

			// touchmove BEFORE lift only watches for scroll-cancel (passive, no preventDefault).
			handle.addEventListener('touchmove', function(e) {
				if (lifted) return; // post-lift moves are handled on the list listener below
				var t = e.touches && e.touches[0];
				if (!t) return;
				if (pressTimer && (Math.abs(t.clientX - startX) > MOVE_CANCEL || Math.abs(t.clientY - startY) > MOVE_CANCEL)) {
					clearPress(); // finger moved → it's a scroll, abandon the pending lift
				}
			}, { passive: true });

			handle.addEventListener('touchend', clearPress, { passive: true });
			handle.addEventListener('touchcancel', clearPress, { passive: true });
		});

		list.addEventListener('touchend', function() { if (lifted) dropRow(); }, { passive: true });
		list.addEventListener('touchcancel', function() { if (lifted) cancelLift(); }, { passive: true });
		// Backstop: if `list` is detached mid-drag (bracket delete / re-render) its
		// own touchend/touchcancel never fire and TnMobile.dragActive would wedge
		// true, silently killing every swipe gesture until reload. Document-level
		// guards clean up; they no-op normally (this list's handler nulls `lifted`
		// first; other lists' `lifted` is already null).
		// One guard pair per bracket: a card re-render re-binds, so drop the previous
		// list's pair (cleaning up first, in case it was swapped out mid-drag).
		var prevGuard = dndDocGuards[bracketId];
		if (prevGuard) {
			prevGuard();
			document.removeEventListener('touchend',    prevGuard, { passive: true });
			document.removeEventListener('touchcancel', prevGuard, { passive: true });
		}
		var docGuard = function() { if (lifted) cancelLift(); };
		dndDocGuards[bracketId] = docGuard;
		document.addEventListener('touchend',    docGuard, { passive: true });
		document.addEventListener('touchcancel', docGuard, { passive: true });
	}

	document.addEventListener('DOMContentLoaded', function() {
		document.querySelectorAll('.tn-dnd-list').forEach(function(list) {
			var bracketId = parseInt(list.dataset.bracketId);
			initDnd(list, bracketId);
		});
	});
	// Re-bind a seed list swapped in by tnRefreshBracketCard.
	window.tnInitDnd = initDnd;
})();

// ============================================================
// Bracket Generation
// ============================================================
// What a draw would hold, from the server (Tournament::GetDrawPlan): who is drawn and
// left out, byes, rounds and what the organizer should know before generating.
// Resolves null (after a toast) when it cannot be loaded.
window.tnDrawPlan = function(bracketId) {
	return tnGet('bracket/' + bracketId + '/drawplan')
		.then(function(d) {
			if (!d || d.status !== 0 || !d.plan) { window.tnToast((d && d.error) || 'Could not load the draw details.'); return null; }
			var p = d.plan;
			// The server would refuse this draw: say why now rather than after Generate.
			if (p.Refusal) { window.tnToast(p.Refusal, 6000); return null; }
			var out = { active: p.Fighters, byes: p.Byes, rounds: p.Rounds, warnings: [],
				leftOut: (p.LeftOut || []).map(function(f) { return f.Name + ' (' + f.Status + ')'; }) };
			if (p.LosersRounds) out.rounds = p.Rounds + ' WR + ' + p.LosersRounds + ' LR + GF';
			if (p.Rematches) out.warnings.push(p.Rounds + ' Swiss rounds for ' + p.Fighters + ' fighters: there are more rounds than opponents, so some fighters will have to meet twice. Fewer rounds avoids rematches.');
			return out;
		})
		.catch(function() { window.tnToast('Could not load the draw details.'); return null; });
};
window.tnGenerateMatches = function(bracketId, tournamentId, skipConfirm) {
	if (!TnConfig.canManage) return;
	// Quick Bracket drafts start through quickstart so long-way (seed 0) entrants take the lowest
	// empty seats instead of sorting ahead of seed 1 (spec 2026-10-02).
	if (window.TnQuickBracket && TnQuickBracket.isDraftBracket(bracketId)) { TnQuickBracket.start(bracketId); return; }

	// Build pre-generate stats from TnConfig data
	var bd = TnConfig.bracketData[bracketId];
	if (!bd) { window.tnToast('Bracket data not found.'); return; }
	var bracket = bd.Bracket;
	var method  = bracket.Method || 'single';
	var methodLabel = TnConfig.methodLabels[method] || method;
	var styleLabel  = tnBracketLabel(bracket) || 'Bracket';
	var status  = bracket.Status || 'setup';
	var hasMatches = (bd.Matches || []).length > 0;

	// Build confirmation body (HTML, rendered in the tnConfirm modal).
	var showConfirm = function(_gn) {
		// Withdrawn / disqualified fighters stay out of the draw: count only who is drawn.
		var pCount = _gn.active, byes = _gn.byes, rounds = _gn.rounds;
		if (_gn.leftOut.length && pCount < 2) {
			window.tnToast('Need at least 2 active fighters to draw. Left out: ' + _gn.leftOut.join(', ') + '. Set a fighter back to Active or add fighters.', 6000);
			return;
		}
		var body = '<p style="margin:0 0 10px;font-weight:600">' + tnEsc(styleLabel) + ' \u2014 ' + methodLabel + '</p>';
		body += '<ul style="margin:0;padding-left:18px">';
		body += '<li>Participants: ' + pCount + '</li>';
		if (_gn.leftOut.length) body += '<li>Left out of the draw: ' + tnEsc(_gn.leftOut.join(', ')) + '</li>';
		if (byes > 0) body += '<li>First-round byes: ' + byes + '</li>';
		if (rounds) body += '<li>' + (method === 'swiss' ? 'Swiss rounds' : 'Rounds') + ': ' + rounds + '</li>';
		// Points brackets have no matches: starting one just opens the scoring grid.
		var isPoints = (method === 'points');
		if (isPoints && parseInt(bracket.PointRounds) > 0) body += '<li>Scoring rounds: ' + parseInt(bracket.PointRounds) + '</li>';
		if (method === 'ironman' && parseInt(bracket.Rings) > 1) body += '<li>Concurrent rings: ' + bracket.Rings + '</li>';
		body += '</ul>';
		if (isPoints) body += '<p style="margin:10px 0 0">Participants are locked once scoring starts.</p>';
		var isRegen = (status === 'active' && hasMatches);
		_gn.warnings.forEach(function(w) { body += '<p class="tn-confirm-warn"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> ' + tnEsc(w) + '</p>'; });
		if (isRegen) {
			var _gmc = tnMatchCounts(bd.Matches || []);
			body += '<p class="tn-confirm-warn"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> This bracket is running. Re-generating deletes all ' + _gmc.total + (method === 'ironman' ? ' recorded fight' + (_gmc.total === 1 ? '' : 's') : ' match' + (_gmc.total === 1 ? '' : 'es')) + ((_gmc.done && method !== 'ironman') ? ', including ' + _gmc.done + ' recorded result' + (_gmc.done === 1 ? '' : 's') : '') + '.</p>';
		}
		tnConfirm({
			title: isRegen ? 'Regenerate matches?' : (isPoints ? 'Start scoring?' : 'Generate matches?'),
			body: body,
			confirmLabel: isRegen ? 'Regenerate' : (isPoints ? 'Start Scoring' : 'Generate'),
			danger: isRegen,
			onConfirm: function() {
				// An active bracket must be cleared first; the server refuses to generate over it.
				if (isRegen) window.tnRegenCommit(bracketId);
				else tnGenerateMatches(bracketId, tournamentId, true);
			}
		});
	};
	if (!skipConfirm) {
		window.tnDrawPlan(bracketId).then(function(plan) { if (plan) showConfirm(plan); });
		return;
	}

	tnPost('tournament/generate', { BracketId: bracketId }, { tag: true })
		.then(function(d) {
			if (d && d.status === 0) {
				// Refresh in place so the Run view stays on the bracket we just
				// generated (a blanket reload re-seeds #tn-bv-bracket-select to
				// array_key_first($bracketData), snapping back to the first bracket).
				tnSelectRunBracket(bracketId);
				window.tnRefreshAndRender(bracketId);
			} else {
				window.tnToast((d && d.error) ? d.error : 'Failed to generate matches.');
			}
		})
		.catch(function() { window.tnLost('the matches may or may not have been generated', { bids: bracketId }); });
};

// A phone's "More" sheet on a bracket card: the actions the desktop card shows as buttons.
window.tnMobileBracketMore = function(bracketId, tournamentId, isTeam, editData) {
	if (!TnConfig.canManage || !TnMobile.isMobile()) return;
	var items = [];
	items.push({ label: 'Edit bracket', onTap: function() { tnOpenEditBracketModal(bracketId, editData); } });
	items.push({ label: 'Duplicate bracket', onTap: function() { tnCopyBracket(bracketId); } });
	// Roster adds only while the bracket is in setup (the server refuses otherwise).
	var _bd = TnConfig.bracketData && TnConfig.bracketData[bracketId];
	var _card = document.getElementById('tn-bracket-' + bracketId);
	var _st = (_bd && _bd.Bracket && _bd.Bracket.Status) || (_card && _card.getAttribute('data-status')) || 'setup';
	if (_st === 'setup') {
		if (isTeam) {
			items.push({ label: 'Add team', onTap: function() { tnOpenAddTeamModal(bracketId, tournamentId); } });
			items.push({ label: 'Add teams from the roster', onTap: function() { tnOpenAssignTeamsModal(bracketId); } });
		} else {
			items.push({ label: 'Add participant', onTap: function() { tnOpenAddParticipantModal(bracketId, tournamentId); } });
			items.push({ label: 'Add from the roster', onTap: function() { tnOpenAssignParticipantsModal(bracketId); } });
			items.push({ label: 'Paste a list of names', onTap: function() { tnOpenBulkAddModal(bracketId, tournamentId); } });
		}
	} else if (_st === 'active') {
		// Late entrants: a running Points or Swiss bracket takes a new fighter (or team).
		var _meth = (_bd && _bd.Bracket && _bd.Bracket.Method) || (_card && _card.getAttribute('data-method')) || '';
		if (_meth === 'points' || _meth === 'swiss') {
			items.push({ label: isTeam ? 'Add late team' : 'Add late entrant', onTap: function() { (isTeam ? tnOpenAddTeamModal : tnOpenAddParticipantModal)(bracketId, tournamentId); } });
		}
	}
	// Re-generate lives in this sheet (not on the card), labelled with its consequence.
	var _rgb = _card ? _card.querySelector('.tn-regen-btn') : null;
	var _mc = _rgb ? (parseInt(_rgb.getAttribute('data-match-count'), 10) || 0) : 0;
	if (_st === 'active' && _rgb) {
		var _mcU = _rgb.getAttribute('data-match-unit') === 'fight' ? (_mc === 1 ? 'fight' : 'fights') : (_mc === 1 ? 'match' : 'matches');
		items.push({ label: 'Re-generate draw (throws away all ' + _mc + ' ' + _mcU + ')', danger: true, onTap: function() {
			// The second sheet is the confirmation.
			var clears = (_bd && _bd.Bracket && _bd.Bracket.Method === 'ironman')
				? _mc + ' recorded fight' + (_mc === 1 ? '' : 's')
				: _mc + ' match' + (_mc === 1 ? '' : 'es') + ' & results';
			TnMobile.sheet.actionSheet([{ label: 'Regenerate — clears ' + clears, danger: true, onTap: function() { tnRegenCommit(bracketId); } }]);
		} });
	}
	if (_st === 'complete' || _st === 'finalized') {
		items.push({ label: 'Reopen bracket (to correct a result or a status)', onTap: function() { window.tnReopenBracket(bracketId); } });
	} else if (_st === 'active' && _card && _card.querySelector('.tn-finish-item')) {
		items.push({ label: 'Finish bracket', onTap: function() { window.tnFinishBracket(bracketId); } });
	}
	if (_st === 'active' && _card && _card.querySelector('.tn-endswiss-item')) {
		items.push({ label: 'End after this round (removes the rounds after it)', onTap: function() { window.tnEndSwissEarly(bracketId); } });
	}
	items.push({ label: 'Delete bracket (removes every result)', danger: true, onTap: function() { tnDeleteBracket(bracketId); } });
	TnMobile.sheet.actionSheet(items);
};
