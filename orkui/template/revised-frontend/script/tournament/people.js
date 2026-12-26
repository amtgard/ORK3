// Tournament page: Reeves, and award recommendations.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ============================================================
// Feature 2 — Reeves Panel (Add / Remove)
// ============================================================
(function() {
	if (!TnConfig.canManageReeves) return;

	var OVERLAY     = 'tn-addreeve-overlay';
	var addBtn      = document.getElementById('tn-reeve-add-btn');
	var listEl      = document.getElementById('tn-reeves-list');
	var playerInput = document.getElementById('tn-addreeve-player-text');
	var playerIdEl  = document.getElementById('tn-addreeve-player-id');
	var roleSel     = document.getElementById('tn-addreeve-role');
	var resultsEl   = document.getElementById('tn-addreeve-results');
	var submitBtn   = document.getElementById('tn-addreeve-submit');
	var searchTimer = null;

	var ROLE_LABELS = { organizer: 'Organizer', bracket_runner: 'Bracket Runner' };

	function acClose() {
		if (!resultsEl) return;
		resultsEl.classList.remove('kn-ac-open');
		resultsEl.innerHTML = '';
	}

	function syncSubmitState() {
		if (submitBtn) submitBtn.disabled = !(parseInt(playerIdEl.value) > 0);
	}

	// Keep the fixed dropdown off the modal footer so a Cancel/Add click can never
	// land on a result row: cap it above the footer, or flip it above the input
	// when there is too little room below.
	function acPlace() {
		tnFixedAcPosition(playerInput, resultsEl);
		var ov = document.getElementById(OVERLAY);
		var footer = ov ? ov.querySelector('.tn-modal-footer') : null;
		if (!footer) return;
		var r = playerInput.getBoundingClientRect();
		var below = footer.getBoundingClientRect().top - (r.bottom + 4) - 6;
		if (below >= 120) {
			resultsEl.style.maxHeight = Math.min(220, below) + 'px';
			return;
		}
		resultsEl.style.maxHeight = Math.max(80, Math.min(220, r.top - 12)) + 'px';
		resultsEl.style.top = Math.max(4, r.top - 4 - resultsEl.offsetHeight) + 'px';
	}
	// Let tnFixedAcPosition's scroll/resize re-anchor reuse this placement.
	if (resultsEl) resultsEl._tnAcPlace = acPlace;

	function acRender(players) {
		resultsEl.innerHTML = '';
		if (!players || !players.length) {
			resultsEl.innerHTML = '<div class="kn-ac-item kn-ac-empty">No players found</div>';
			resultsEl.classList.add('kn-ac-open');
			acPlace();
			return;
		}
		players.forEach(function(pl) {
			var item = document.createElement('div');
			item.className = 'kn-ac-item';
			item.tabIndex = -1;
			var label = tnEsc(pl.Persona || pl.Name || '');
			var sub   = pl.KAbbr ? (' <span class="tn-muted" style="font-size:12px">(' + tnEsc(pl.KAbbr) + (pl.PAbbr ? ':' + tnEsc(pl.PAbbr) : '') + ')</span>') : '';
			item.innerHTML = label + sub;
			item.addEventListener('mousedown', function(e) {
				e.preventDefault();
				playerInput.value = pl.Persona || pl.Name || '';
				playerIdEl.value  = pl.MundaneId || pl.mundane_id || 0;
				syncSubmitState();
				acClose();
			});
			resultsEl.appendChild(item);
		});
		resultsEl.classList.add('kn-ac-open');
		acPlace();
	}

	// Merge own + exclude scope, dedupe by MundaneId (project player-search rule)
	function search(term) {
		if (!(TnConfig.searchKingdomId > 0)) { acClose(); return; }
		var base = TnConfig.uir + 'KingdomAjax/playersearch/' + TnConfig.searchKingdomId;
		Promise.all([
			fetch(base + '&scope=own&q='     + encodeURIComponent(term)).then(function(r){ return r.json(); }).catch(function(){ return []; }),
			fetch(base + '&scope=exclude&q=' + encodeURIComponent(term)).then(function(r){ return r.json(); }).catch(function(){ return []; })
		]).then(function(res) {
			var seen = {}, merged = [];
			[].concat(res[0] || [], res[1] || []).forEach(function(pl) {
				var mid = pl.MundaneId || pl.mundane_id || 0;
				if (mid && !seen[mid]) { seen[mid] = true; merged.push(pl); }
			});
			acRender(merged);
		}).catch(function(err) { console.warn('[tn-reeve] search failed', err); acClose(); });
	}

	if (playerInput) {
		playerInput.addEventListener('input', function() {
			var term = this.value.trim();
			playerIdEl.value = '0';
			syncSubmitState();
			clearTimeout(searchTimer);
			if (term.length < 2) { acClose(); return; }
			searchTimer = setTimeout(function() { search(term); }, 280);
		});
		playerInput.addEventListener('blur', function() { setTimeout(acClose, 200); });
		playerInput.addEventListener('keydown', function(e) {
			if (e.key === 'Escape' && resultsEl && resultsEl.classList.contains('kn-ac-open')) {
				e.stopPropagation();
				acClose();
			}
		});
		// Close on any pointerdown outside the input/dropdown before the click lands.
		document.addEventListener('pointerdown', function(e) {
			if (!resultsEl || !resultsEl.classList.contains('kn-ac-open')) return;
			if (resultsEl.contains(e.target) || e.target === playerInput) return;
			acClose();
		}, true);
	}

	function resetForm() {
		if (playerInput) playerInput.value = '';
		if (playerIdEl)  playerIdEl.value = '0';
		if (roleSel)     roleSel.value = 'bracket_runner';
		tnHideFeedback('tn-addreeve-feedback');
		acClose();
		syncSubmitState();
	}

	if (addBtn) addBtn.addEventListener('click', function() {
		resetForm();
		tnOpenModal(OVERLAY);
		setTimeout(function() { if (playerInput) playerInput.focus(); }, 60);
	});
	['tn-addreeve-close','tn-addreeve-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});
	var ov = document.getElementById(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });

	function renderReeveRow(mid, persona, role) {
		var li = document.createElement('li');
		li.className = 'tn-reeve-row';
		li.dataset.mundaneId = mid;
		var roleLabel = ROLE_LABELS[role] || role;
		li.innerHTML =
			'<span class="tn-reeve-persona"><a href="' + TnConfig.uir + 'Player/profile/' + mid + '">' + tnEsc(persona || ('#' + mid)) + '</a></span>'
			+ '<span class="tn-reeve-badge tn-reeve-badge-' + role + '">' + tnEsc(roleLabel) + '</span>'
			+ '<button type="button" class="tn-reeve-remove" data-mundane-id="' + mid + '" data-persona="' + tnEsc(persona || '') + '" data-tip="Remove reeve" aria-label="' + tnEsc('Remove reeve ' + (persona || ('#' + mid))) + '"><i class="fas fa-times"></i></button>';
		return li;
	}

	function upsertReeve(mid, persona, role) {
		var empty = document.getElementById('tn-reeves-empty');
		if (empty) empty.remove();
		var existing = listEl.querySelector('.tn-reeve-row[data-mundane-id="' + mid + '"]');
		var row = renderReeveRow(mid, persona, role);
		if (existing) existing.replaceWith(row);
		else listEl.appendChild(row);
	}

	if (submitBtn) submitBtn.addEventListener('click', function() {
		var mid  = parseInt(playerIdEl.value) || 0;
		var role = roleSel ? roleSel.value : 'bracket_runner';
		var persona = playerInput ? playerInput.value.trim() : '';
		if (mid <= 0) { tnShowFeedback('tn-addreeve-feedback', 'Please select a player.', false); return; }
		submitBtn.disabled = true;
		var fd = new FormData();
		fd.append('MundaneId', mid);
		fd.append('Role', role);
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/addreeve', { method:'POST', body:fd })
			.then(function(r) { return r.json(); })
			.then(function(d) {
				submitBtn.disabled = false;
				if (d && d.status === 0) {
					upsertReeve(mid, persona, d.role || role);
					tnCloseModal(OVERLAY);
				} else {
					tnShowFeedback('tn-addreeve-feedback', (d && d.error) ? d.error : 'Could not add reeve.', false);
				}
			})
			.catch(function() { submitBtn.disabled = false; tnShowFeedback('tn-addreeve-feedback', window.tnLostText('the reeve may or may not have been added', { reload: true }), false); window.tnResync({ reload: true }); });
	});

	// Inline-confirm remove via event delegation on the list.
	if (listEl) listEl.addEventListener('click', function(e) {
		var btn = e.target.closest ? e.target.closest('.tn-reeve-remove') : null;
		if (!btn) return;
		var mid = parseInt(btn.dataset.mundaneId) || 0;
		if (!btn.classList.contains('tn-reeve-confirm')) {
			btn.classList.add('tn-reeve-confirm');
			btn.innerHTML = 'Remove?';
			var revert = setTimeout(function() {
				btn.classList.remove('tn-reeve-confirm');
				btn.innerHTML = '<i class="fas fa-times"></i>';
			}, 3000);
			btn._tnRevert = revert;
			return;
		}
		if (btn._tnRevert) clearTimeout(btn._tnRevert);
		btn.disabled = true;
		var fd = new FormData();
		fd.append('MundaneId', mid);
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/removereeve', { method:'POST', body:fd })
			.then(function(r) { return r.json(); })
			.then(function(d) {
				if (d && d.status === 0) {
					// Removed yourself: your manage rights may be gone, so reload to
					// drop the Edit / Add Bracket / Add Reeve controls.
					var selfId = parseInt(TnConfig.currentUserId, 10) || 0;
					if (selfId && mid === selfId) { window.location.reload(); return; }
					var row = btn.closest('.tn-reeve-row');
					if (row) row.remove();
					if (listEl && !listEl.querySelector('.tn-reeve-row')) {
						var li = document.createElement('li');
						li.className = 'tn-reeves-empty';
						li.id = 'tn-reeves-empty';
						li.textContent = 'No reeves assigned yet.';
						listEl.appendChild(li);
					}
				} else {
					btn.disabled = false;
					btn.classList.remove('tn-reeve-confirm');
					btn.innerHTML = '<i class="fas fa-times"></i>';
					window.tnToast((d && d.error) ? d.error : 'Could not remove reeve.');
				}
			})
			.catch(function() {
				btn.disabled = false;
				btn.classList.remove('tn-reeve-confirm');
				btn.innerHTML = '<i class="fas fa-times"></i>';
				window.tnLost('the reeve may or may not have been removed', { reload: true });
			});
	});
})();


// ============================================================
// Feature 3 — Standings "Recommend for…" modal
// ============================================================
(function() {
	if (!TnConfig.canRecommend) return;

	var OVERLAY  = 'tn-rec-overlay';
	var AWARD_NAMES = { 27: 'Order of the Warrior', 33: 'Order of the Griffin' };
	var MAX_RANK = 10;
	var form        = document.getElementById('tn-rec-form');
	var personaEl   = document.getElementById('tn-rec-persona');
	var awardNameEl = document.getElementById('tn-rec-award-name');
	var awardIdEl   = document.getElementById('tn-rec-award-id');
	var rankPills   = document.getElementById('tn-rec-rank-pills');
	var rankVal     = document.getElementById('tn-rec-rank-val');
	var reasonEl    = document.getElementById('tn-rec-reason');
	var charCount   = document.getElementById('tn-rec-char-count');
	var submitBtn   = document.getElementById('tn-rec-submit');
	var standingEl  = document.getElementById('tn-rec-standing');
	var recMundaneId = 0;
	var recOpenSeq   = 0;
	// Last ladder-standing lookup, so the helper text can follow the selected pill.
	var recStanding  = null;

	function standingText(rank) {
		if (!recStanding) return '';
		return recStanding.current > 0
			? ('Currently rank ' + recStanding.current + ' of ' + recStanding.maxRank + ' \u2014 recommending for rank ' + rank + '.')
			: ('No rank held yet \u2014 recommending for rank ' + rank + '.');
	}

	function buildRankPills(maxRank, selectRank) {
		if (!rankPills) return;
		maxRank = parseInt(maxRank) || MAX_RANK;
		rankPills.innerHTML = '';
		rankVal.value = '';
		for (var r = 1; r <= maxRank; r++) {
			// Real buttons: focusable, and Enter/Space fire the click handler natively.
			var pill = document.createElement('button');
			pill.type = 'button';
			pill.className = 'tn-rank-pill';
			pill.textContent = r;
			pill.dataset.rank = r;
			pill.setAttribute('aria-label', 'Rank ' + r);
			pill.setAttribute('aria-pressed', 'false');
			if (selectRank && r === selectRank) {
				pill.classList.add('tn-rank-selected');
				pill.setAttribute('aria-pressed', 'true');
				rankVal.value = r;
			}
			rankPills.appendChild(pill);
		}
	}

	if (rankPills) rankPills.addEventListener('click', function(e) {
		var p = e.target.closest ? e.target.closest('.tn-rank-pill') : null;
		if (!p) return;
		rankPills.querySelectorAll('.tn-rank-pill').forEach(function(x) { x.classList.remove('tn-rank-selected'); x.setAttribute('aria-pressed', 'false'); });
		p.classList.add('tn-rank-selected');
		p.setAttribute('aria-pressed', 'true');
		rankVal.value = p.dataset.rank;
		if (standingEl && recStanding) standingEl.textContent = standingText(p.dataset.rank);
	});

	if (reasonEl && charCount) reasonEl.addEventListener('input', function() {
		var remaining = 400 - this.value.length;
		charCount.textContent = remaining + ' character' + (remaining !== 1 ? 's' : '') + ' remaining';
		charCount.classList.toggle('tn-char-warn', remaining < 50);
	});

	// Global entry point used by server-rendered standings rows + delegated triggers.
	window.tnOpenRecModal = function(mundaneId, persona, awardId) {
		mundaneId = parseInt(mundaneId) || 0;
		awardId   = parseInt(awardId) || 0;
		if (mundaneId <= 0 || !awardId) return;
		tnHideFeedback('tn-rec-feedback');
		recMundaneId = mundaneId;
		recStanding  = null;
		recOpenSeq++;
		if (awardIdEl)   awardIdEl.value = awardId;
		if (personaEl)   personaEl.textContent = persona || ('Player #' + mundaneId);
		if (awardNameEl) awardNameEl.textContent = AWARD_NAMES[awardId] || ('Award #' + awardId);
		if (reasonEl)  reasonEl.value = '';
		if (charCount) { charCount.textContent = '400 characters remaining'; charCount.classList.remove('tn-char-warn'); }
		if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Submit Recommendation'; }
		// Default pills until the standing lookup returns; none preselected yet.
		buildRankPills(MAX_RANK, 0);
		if (standingEl) { standingEl.textContent = 'Checking current standing\u2026'; standingEl.className = 'tn-rec-standing'; }
		tnOpenModal(OVERLAY);
		setTimeout(function() { if (reasonEl) reasonEl.focus(); }, 60);

		// Look up the recipient's current ladder rank and pre-select the nearest one up.
		var who = persona || ('Player #' + mundaneId);
		var openSeq = recOpenSeq;
		fetch(TnConfig.uir + 'PlayerAjax/ladderstanding&MundaneId=' + mundaneId + '&AwardId=' + awardId, { credentials: 'same-origin' })
			.then(function(r) { return r.json(); })
			.then(function(d) {
				if (openSeq !== recOpenSeq) return; // modal reopened for someone else
				if (!d || d.status !== 0) { if (standingEl) standingEl.textContent = ''; return; }
				var maxRank = parseInt(d.MaxRank) || MAX_RANK;
				var current = parseInt(d.CurrentRank) || 0;
				var next    = parseInt(d.NextRank) || 1;
				if (d.ToppedOut) {
					buildRankPills(maxRank, 0);
					if (standingEl) {
						standingEl.textContent = who + ' has already reached the top of ' + (d.LadderName || 'this ladder') + '.';
						standingEl.className = 'tn-rec-standing tn-rec-standing-topped';
					}
					if (submitBtn) submitBtn.disabled = true;
					return;
				}
				buildRankPills(maxRank, next);
				recStanding = { current: current, maxRank: maxRank };
				if (standingEl) {
					standingEl.textContent = standingText(next);
					standingEl.className = 'tn-rec-standing';
				}
			})
			.catch(function() { if (openSeq === recOpenSeq && standingEl) standingEl.textContent = ''; });
	};

	['tn-rec-close','tn-rec-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});
	var ov = document.getElementById(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });

	function resetSubmitBtn() {
		if (!submitBtn) return;
		submitBtn.disabled = false;
		submitBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Submit Recommendation';
	}

	// POST to the shared AJAX add-recommendation action (same endpoint the Kingdom
	// profile uses) so the organizer stays on Standings. The kingdom segment only
	// scopes the route; the award resolves against the recipient's own kingdom.
	function submitRec() {
		if (!submitBtn || submitBtn.disabled) return;
		var reason = reasonEl ? reasonEl.value.trim() : '';
		if (!reason) { tnShowFeedback('tn-rec-feedback', 'Please provide a reason.', false); return; }
		var kid = parseInt(TnConfig.searchKingdomId || TnConfig.kingdomId) || 0;
		if (!recMundaneId || !kid) { tnShowFeedback('tn-rec-feedback', 'Could not determine the kingdom for this recommendation.', false); return; }
		tnHideFeedback('tn-rec-feedback');
		var fd = new FormData();
		fd.append('MundaneId', recMundaneId);
		fd.append('AwardId',   awardIdEl ? awardIdEl.value : '');
		fd.append('Reason',    reason);
		if (rankVal && rankVal.value) fd.append('Rank', rankVal.value);
		var seq = recOpenSeq;
		submitBtn.disabled = true;
		submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting…';
		fetch(TnConfig.uir + 'KingdomAjax/kingdom/' + kid + '/addrecommendation', { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function(r) { return r.json(); })
			.then(function(d) {
				if (d && d.status === 0) {
					tnShowFeedback('tn-rec-feedback', 'Recommendation submitted!', true);
					setTimeout(function() {
						if (seq !== recOpenSeq) return;
						var ovNow = document.getElementById(OVERLAY);
						if (ovNow && ovNow.classList.contains('tn-open')) tnCloseModal(OVERLAY);
						resetSubmitBtn();
					}, 1200);
				} else {
					tnShowFeedback('tn-rec-feedback', (d && d.error) ? d.error : 'Could not submit the recommendation.', false);
					resetSubmitBtn();
				}
			})
			.catch(function() {
				tnShowFeedback('tn-rec-feedback', 'No reply from the server: the recommendation may or may not have been submitted. Check the player\u2019s recommendations before sending it again.', false);
				resetSubmitBtn();
			});
	}

	if (submitBtn) submitBtn.addEventListener('click', submitRec);
	// Enter in the single Reason input would natively submit the form — route it through fetch.
	if (form) form.addEventListener('submit', function(e) { e.preventDefault(); submitRec(); });

	// Delegated trigger for JS-rendered leaderboard buttons.
	document.addEventListener('click', function(e) {
		var btn = e.target.closest ? e.target.closest('.tn-rec-trigger') : null;
		if (!btn) return;
		tnOpenRecModal(btn.dataset.mundaneId, btn.dataset.persona, btn.dataset.award);
	});
})();
