// Tournament page: The Record Result dialog.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ============================================================
// Record Result Modal
// ============================================================
(function() {
	var OVERLAY = 'tn-recordresult-overlay';
	var bouts = [null, null, null, null, null, null, null, null, null]; // null | '1' | '2' per bout (up to best-of-9)
	var p1Name = '—', p2Name = '—';
	// Cached pip elements — populated lazily on first renderPips() call.
	var _pipCache1 = null, _pipCache2 = null;
	function ensurePipCache() {
		if (_pipCache1 && _pipCache1.length === 9) return;
		_pipCache1 = []; _pipCache2 = [];
		var c1 = document.getElementById('tn-rr-pips-1');
		var c2 = document.getElementById('tn-rr-pips-2');
		if (!c1 || !c2) { _pipCache1 = null; _pipCache2 = null; return; }
		for (var i = 0; i < 9; i++) {
			_pipCache1.push(c1.querySelector('[data-idx="' + i + '"]'));
			_pipCache2.push(c2.querySelector('[data-idx="' + i + '"]'));
		}
	}

	// ---- Pip rendering ----
	function renderPips() {
		ensurePipCache();
		if (!_pipCache1) return;
		for (var i = 0; i < 9; i++) {
			var pip1 = _pipCache1[i], pip2 = _pipCache2[i];
			if (!pip1 || !pip2) continue;
			pip1.className = 'tn-bout-pip';
			pip2.className = 'tn-bout-pip';
			if (bouts[i] === '1') { pip1.classList.add('tn-pip-win'); pip2.classList.add('tn-pip-loss'); }
			else if (bouts[i] === '2') { pip2.classList.add('tn-pip-win'); pip1.classList.add('tn-pip-loss'); }
			tnLabelBoutPip(pip1, i, p1Name, bouts[i] === '1');
			tnLabelBoutPip(pip2, i, p2Name, bouts[i] === '2');
		}
		updateScoreDisplay();
		updateResultFromBouts();
		syncWinPick();
	}

	// ---- Winner buttons ----
	// Two large "who won" buttons drive the result select; forfeit, DQ and (where the
	// format allows one) Tie stay in the select behind a secondary disclosure.
	function syncWinPick() {
		var sel = document.getElementById('tn-rr-result');
		if (!sel) return;
		document.querySelectorAll('#' + OVERLAY + ' .tn-win').forEach(function(b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-val') === sel.value ? 'true' : 'false');
		});
		var more = document.getElementById('tn-rr-more');
		if (more && sel.value && sel.value !== '1-wins' && sel.value !== '2-wins') more.open = true;
		else if (more && (sel.value === '1-wins' || sel.value === '2-wins')) more.open = false;
		// A pick answers the "choose who won" prompt; don't leave it showing.
		var fb = document.getElementById('tn-recordresult-feedback');
		if (fb && sel.value && fb.getAttribute('data-tn-pick-prompt') === '1') { fb.style.display = 'none'; fb.textContent = ''; fb.removeAttribute('data-tn-pick-prompt'); }
	}
	(function() {
		var sel = document.getElementById('tn-rr-result');
		if (!sel) return;
		document.querySelectorAll('#' + OVERLAY + ' .tn-win').forEach(function(b) {
			b.addEventListener('click', function() { sel.value = b.getAttribute('data-val'); syncWinPick(); });
		});
		sel.addEventListener('change', syncWinPick);
	})();

	// ---- Score display ----
	function updateScoreDisplay() {
		var p1 = bouts.filter(function(b) { return b === '1'; }).length;
		var p2 = bouts.filter(function(b) { return b === '2'; }).length;
		var el = document.getElementById('tn-rr-bout-score');
		if (el) el.textContent = (p1 + p2 > 0) ? (p1 + ' – ' + p2) : '';
	}

	// ---- Auto-populate result dropdown from pip state ----
	function updateResultFromBouts() {
		var p1 = bouts.filter(function(b) { return b === '1'; }).length;
		var p2 = bouts.filter(function(b) { return b === '2'; }).length;
		var sel = document.getElementById('tn-rr-result');
		if (!sel || p1 + p2 === 0) return;
		if (p1 > p2)      sel.value = '1-wins';
		else if (p2 > p1) sel.value = '2-wins';
		else {
			// Even pips: only offer a tie in formats that can carry one. In an
			// elimination bracket a tie strands the match, so force a decider (#13).
			var _ov = document.getElementById(OVERLAY);
			var _m  = _ov ? _ov.getAttribute('data-method') : '';
			var _allowTie = window.tnMethodAllowsTie ? window.tnMethodAllowsTie(_m) : (_m === 'round-robin' || _m === 'swiss' || _m === 'points');
			sel.value = _allowTie ? 'tie' : '';
		}
	}

	// ---- Pip click handler ----
	['tn-rr-pips-1','tn-rr-pips-2'].forEach(function(containerId) {
		var container = document.getElementById(containerId);
		if (!container) return;
		container.addEventListener('click', function(e) {
			var pip = e.target.closest('.tn-bout-pip');
			if (!pip) return;
			var side = pip.dataset.side; // '1' or '2'
			var idx  = parseInt(pip.dataset.idx, 10);
			bouts[idx] = (bouts[idx] === side) ? null : side; // toggle or set
			renderPips();
		});
	});

	// ---- Open modal ----
	window.tnOpenRecordResult = function(match, p1, p2) {
		if (!TnConfig.canRecordResult) return;
		// A void match is never fought: no winner buttons for it, from any surface.
		if (match && match.Voided && match.Voided !== '0' && parseInt(match.Voided, 10) !== 0) {
			window.tnToast('This match does not count (it was voided), so there is no result to record.', 5000);
			return;
		}
		if (window.tnHideTooltip) window.tnHideTooltip();   // the mobile sheet path bypasses tnOpenModal
		bouts = [null, null, null, null, null, null, null, null, null];
		// #53: editing an already-recorded match — preload the stored bouts and the
		// recorded result instead of opening a blank form that invites an overwrite.
		var _isEdit = !!(match && match.Result && match.Result !== '');
		if (_isEdit && match.Bouts) {
			try {
				var _stored = JSON.parse(match.Bouts);
				if (Array.isArray(_stored)) {
					for (var _si = 0; _si < _stored.length && _si < 9; _si++) {
						bouts[_si] = (_stored[_si] === '1' || _stored[_si] === '2') ? _stored[_si] : null;
					}
				}
			} catch (e) {}
		}
		p1Name = p1 ? (p1.Alias || p1.Persona || '—') : '—';
		p2Name = p2 ? (p2.Alias || p2.Persona || '—') : '—';
		document.getElementById('tn-recordresult-match-id').value = match.MatchId;
		var _ovIds = document.getElementById(OVERLAY);
		if (_ovIds) { _ovIds.setAttribute('data-p1', parseInt(match.Participant1Id, 10) || 0); _ovIds.setAttribute('data-p2', parseInt(match.Participant2Id, 10) || 0); _ovIds.setAttribute('data-bid', parseInt(match.BracketId, 10) || 0); }
		document.getElementById('tn-rr-p1-name').textContent = p1Name;
		document.getElementById('tn-rr-p2-name').textContent = p2Name;
		var opt1 = document.getElementById('tn-rr-opt-p1wins');
		var opt2 = document.getElementById('tn-rr-opt-p2wins');
		if (opt1) opt1.textContent = p1Name + ' wins';
		if (opt2) opt2.textContent = p2Name + ' wins';
		// Directional forfeit / DQ options — either participant can be the
		// forfeiting / disqualified side (values consumed by the result resolver).
		var _setOpt = function(id, txt) { var e = document.getElementById(id); if (e) e.textContent = txt; };
		_setOpt('tn-rr-opt-p1ff', p1Name + ' forfeits (' + p2Name + ' wins)');
		_setOpt('tn-rr-opt-p2ff', p2Name + ' forfeits (' + p1Name + ' wins)');
		_setOpt('tn-rr-opt-p1dq', p1Name + ' disqualified (' + p2Name + ' wins)');
		_setOpt('tn-rr-opt-p2dq', p2Name + ' disqualified (' + p1Name + ' wins)');
		var _bid = match.BracketId, _bdata = TnConfig.bracketData[_bid], _method = _bdata && _bdata.Bracket ? _bdata.Bracket.Method : '';
		var _bestOf = parseInt((_bdata && _bdata.Bracket && _bdata.Bracket.BestOf) || 1, 10);
		if ([1,3,5,7,9].indexOf(_bestOf) === -1) _bestOf = 1;
		// Show only the first _bestOf pip buttons on each side; the rest are hidden.
		['1','2'].forEach(function(side){
			for (var i = 0; i < 9; i++){
				var pip = document.querySelector('#tn-rr-pips-' + side + ' [data-idx="' + i + '"]');
				if (pip) pip.style.display = (i < _bestOf) ? '' : 'none';
			}
			// A single bout has one pip a side, which just repeats "Who won?": hide them.
			var _pipRow = document.getElementById('tn-rr-pips-' + side);
			if (_pipRow) _pipRow.style.display = _bestOf > 1 ? '' : 'none';
		});
		// Stash the effective best-of on the overlay so the auto-commit
		// layer (task 13) can read it for its remaining-pips math.
		var _ov = document.getElementById(OVERLAY);
		if (_ov) _ov.setAttribute('data-best-of', String(_bestOf));
		// #13: stash the bracket method so the pip/result logic can suppress ties in
		// elimination formats, and hide the Tie option unless the format allows one.
		if (_ov) _ov.setAttribute('data-method', _method || '');
		var _allowTie = window.tnMethodAllowsTie ? window.tnMethodAllowsTie(_method) : (_method === 'round-robin' || _method === 'swiss' || _method === 'points');
		var _tieOpt = document.getElementById('tn-rr-opt-tie');
		// display:none alone is ignored by iOS Safari's native picker and by keyboard
		// type-ahead, so also disable the option where ties aren't allowed.
		if (_tieOpt) { _tieOpt.style.display = _allowTie ? '' : 'none'; _tieOpt.disabled = !_allowTie; }
		var _w1 = document.getElementById('tn-win1-name'), _w2 = document.getElementById('tn-win2-name');
		if (_w1) _w1.textContent = p1Name + ' won';
		if (_w2) _w2.textContent = p2Name + ' won';
		var _tieLbl = document.getElementById('tn-rr-tie-lbl');
		if (_tieLbl) _tieLbl.style.display = _allowTie ? '' : 'none';
		var _more = document.getElementById('tn-rr-more');
		if (_more) _more.open = false;
		document.getElementById('tn-rr-round-info').textContent = (_method === 'ironman'
			? 'Fight #' + (match.Match || '')
			: tnRoundName(_bid, match.BracketSide || 'winners', match.Round) + ', Match ' + (match.Match || ''))
			+ (_bestOf > 1 ? ' · Best of ' + _bestOf + ': tap a pip for each bout' : '')
			+ (_isEdit ? ' · Editing recorded result' : '');
		// #53: preload the recorded result for an edit (renderPips re-derives it from
		// the loaded pips for pip-based results; forfeit/DQ results have no pips so the
		// preset value survives).
		document.getElementById('tn-rr-result').value = _isEdit ? (match.Result || '') : '';
		// A recorded result cannot be overwritten: offer to reset it here (then record the
		// correct one), or say why it cannot be reset yet. Save stays hidden until then.
		var _note = document.getElementById('tn-rr-edit-note'), _sv = document.getElementById('tn-recordresult-submit');
		var _rsBtn = document.getElementById('tn-rr-edit-reset');
		if (_note) _note.hidden = !_isEdit;
		if (_sv) _sv.style.display = _isEdit ? 'none' : '';
		if (_isEdit && _rsBtn) {
			var _why = (TnConfig.canManage && window.tnMatchResetBlock) ? window.tnMatchResetBlock(match) : (TnConfig.canManage ? '' : 'Only an organizer can reset a recorded result.');
			_rsBtn.style.display = _why ? 'none' : '';
			_rsBtn.disabled = false;
			document.getElementById('tn-rr-edit-text').textContent = _why
				? 'This match already has a result. ' + _why
				: 'This match already has a result. To change it, reset it' + (match.ResetAlso ? ' (this ' + String(match.ResetAlso) + ')' : '') + ', then record the correct result.';
			_rsBtn.onclick = function() {
				_rsBtn.disabled = true;
				var rfd = new FormData();
				if (window.tnTagAction) window.tnTagAction(rfd);
				fetch(TnConfig.uir + 'TournamentAjax/match/' + match.MatchId + '/' + TnConfig.tournamentId + '/reset', { method: 'POST', body: rfd })
					.then(function(r) { return r.json(); })
					.then(function(d) {
						if (!d || d.status !== 0) { _rsBtn.disabled = false; tnShowFeedback('tn-recordresult-feedback', (d && d.error) ? d.error : 'Reset failed.', false); return; }
						if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
						// Now an open match: clear the old result and let the reeve record the right one.
						bouts = [null, null, null, null, null, null, null, null, null];
						document.getElementById('tn-rr-result').value = '';
						if (_note) _note.hidden = true;
						if (_sv) _sv.style.display = '';
						document.getElementById('tn-rr-round-info').textContent = document.getElementById('tn-rr-round-info').textContent.replace(' \u00b7 Editing recorded result', '');
						renderPips();
						tnShowFeedback('tn-recordresult-feedback', 'Result cleared' + (d.redrawnRounds && d.redrawnRounds.length ? ' (round ' + d.redrawnRounds.join(', ') + ' pairings will be redrawn)' : '') + '. Record the correct result.', true);
						if (typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(match.BracketId);
					})
					.catch(function() { _rsBtn.disabled = false; tnShowFeedback('tn-recordresult-feedback', window.tnLostText('the result may or may not have been cleared', { bids: match.BracketId }), false); window.tnResync({ bids: match.BracketId }); });
			};
		}
		document.getElementById('tn-rr-bout-score').textContent = '';
		renderPips();
		tnHideFeedback('tn-recordresult-feedback');
		// Present as a true bottom sheet on mobile (swipe-down dismiss, focus trap,
		// keyboard-safe footer via visualViewport). On desktop fall through to the
		// legacy centered-overlay open so behavior is byte-identical to before.
		// tnCloseModal already routes _tnSheet overlays through TnMobile.sheet.close,
		// so the submit-success + cancel/close paths tear down cleanly either way.
		tnOpenAsSheet(OVERLAY, {});
	};

	['tn-recordresult-close','tn-recordresult-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});

	var ov = document.getElementById(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });

	var submitBtn = document.getElementById('tn-recordresult-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn    = this;
			var matchId = document.getElementById('tn-recordresult-match-id').value;
			var tid     = document.getElementById('tn-recordresult-tournament-id').value;
			var result  = document.getElementById('tn-rr-result').value;
			var p1w     = bouts.filter(function(b) { return b === '1'; }).length;
			var p2w     = bouts.filter(function(b) { return b === '2'; }).length;
			var winnerW = (tnWinnerSide(result) === 2) ? p2w : p1w;
			var loserW  = (tnWinnerSide(result) === 2) ? p1w : p2w;
			var score   = (p1w + p2w > 0) ? (winnerW + '-' + loserW) : '';

			if (!result) { tnShowFeedback('tn-recordresult-feedback', 'Choose who won before saving.', false); var _fb = document.getElementById('tn-recordresult-feedback'); if (_fb) _fb.setAttribute('data-tn-pick-prompt', '1'); return; }
			// The result must agree with the bouts entered (the server refuses it otherwise):
			// a win needs the winner ahead, within the best-of; a tie needs level bouts.
			var _bwMsg = '';
			var _isWin = (result === '1-wins' || result === '2-wins');
			var _ovBo = parseInt((document.getElementById(OVERLAY) || { getAttribute: function() { return '1'; } }).getAttribute('data-best-of') || '1', 10) || 1;
			if ((result === '1-wins' && p2w > p1w) || (result === '2-wins' && p1w > p2w)) {
				var _bw = p2w > p1w ? p2Name : p1Name;
				_bwMsg = 'The bouts entered show ' + _bw + ' winning ' + Math.max(p1w, p2w) + '-' + Math.min(p1w, p2w) + '. Clear the bouts or pick ' + _bw + '.';
			} else if (_isWin && p1w + p2w > 0 && p1w === p2w) {
				_bwMsg = 'The bouts entered are level (' + p1w + '-' + p2w + '), so they do not show a winner. Add the deciding bout, or clear the bouts to record the winner without them.';
			} else if (_isWin && winnerW > Math.floor(_ovBo / 2) + 1) {
				_bwMsg = 'Best of ' + _ovBo + ' is won with ' + (Math.floor(_ovBo / 2) + 1) + ' bouts, but the bouts entered give the winner ' + winnerW + '. Check the bouts, or clear them.';
			} else if (result === 'tie' && p1w !== p2w) {
				_bwMsg = 'The bouts entered show ' + (p1w > p2w ? p1Name : p2Name) + ' winning ' + Math.max(p1w, p2w) + '-' + Math.min(p1w, p2w) + ', not a tie. Pick the winner, or clear the bouts to record a tie.';
			}
			if (_bwMsg) { tnShowFeedback('tn-recordresult-feedback', _bwMsg, false); return; }

			var url = TnConfig.uir + 'TournamentAjax/match/' + matchId + '/' + tid;
			btn.disabled = true;
			var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
			if (window.tnRegisterAction) window.tnRegisterAction(actionId);
			if (window.tnCollabNudge) window.tnCollabNudge();
			var fd = new FormData();
			fd.append('Result', result);
			fd.append('Score',  score);
			fd.append('Bouts',  JSON.stringify(bouts.filter(function(b) { return b !== null; })));
			fd.append('ActionId', actionId);
			var _ovP = document.getElementById(OVERLAY);
			if (_ovP && _ovP.hasAttribute('data-p1')) { fd.append('Participant1Id', _ovP.getAttribute('data-p1')); fd.append('Participant2Id', _ovP.getAttribute('data-p2')); }

			fetch(url, { method:'POST', body:fd })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					btn.disabled = false;
					if (d && d.status === 0) {
						if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
						// settled: a fighter here had withdrawn; the server settled the match itself.
						if (d.settled) window.tnToast(d.settled, 8000);
						tnShowFeedback('tn-recordresult-feedback', d.settled ? 'Settled automatically (see the message).' : 'Result saved!', true);
						setTimeout(function() {
							tnCloseModal(OVERLAY);
							var sel = document.getElementById('tn-bv-bracket-select');
							var bid = sel ? parseInt(sel.value) : 0;
							if (bid && TnConfig.bracketData[bid]) {
								var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bid) : 0;
								Promise.all([
									fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches').then(function(r) { return r.json(); }),
									fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/brackets').then(function(r) { return r.json(); })
								]).then(function(res2) {
									var md = res2[0], bd2 = res2[1];
									var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bid, _rt); // a newer fetch of this bracket writes + paints
									if (_rtCur && md && md.status === 0) TnConfig.bracketData[bid].Matches = md.matches;
									if (_rtCur && bd2 && bd2.status === 0 && bd2.brackets && TnConfig.bracketData[bid]) {
										var br = bd2.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bid); });
										if (br) TnConfig.bracketData[bid].Bracket = br;
									}
									if (_rtCur) tnRenderBracketViz(bid);
									// #35: offer a tap-to-undo now that downstream state is fresh.
									if (window.tnResultRecordedToast) window.tnResultRecordedToast(matchId, bid);
								}).catch(function(err) { console.warn('[tn] refresh failed', err); if (window.tnShowStaleWarning) tnShowStaleWarning(); });
							}
						}, 400);
					} else {
						if (window.tnUnregisterAction) window.tnUnregisterAction(actionId);
						if (window.tnHandleStaleResult(d, _ovP ? _ovP.getAttribute('data-bid') : 0)) return;
						tnShowFeedback('tn-recordresult-feedback', (d && d.error) ? d.error : 'Failed to save result.', false);
					}
				})
				.catch(function() {
					btn.disabled = false;
					// #28: the write may have committed server-side before we timed out/failed.
					// Drop our own-action registration so the echo is treated as new and the
					// collab loop refetches, keeping the initiator's screen in sync.
					if (window.tnUnregisterAction) window.tnUnregisterAction(actionId);
					var _lb = _ovP ? _ovP.getAttribute('data-bid') : 0;
					tnShowFeedback('tn-recordresult-feedback', window.tnLostText('the result may or may not have saved', { bids: _lb }), false); window.tnResync({ bids: _lb });
				});
		});
	}


window.tnToggleParticipantMenu = function(btn) {
	var menu = btn.parentNode.querySelector('.tn-status-menu');
	if (!menu) return;
	// G2: on mobile, replace the absolute dropdown with a bottom action sheet.
	// Reuse the SAME per-row menu items + remove button so the existing
	// tnSetParticipantStatus / tnRemoveParticipant logic (and its DOM updates)
	// run unchanged.
	if (window.TnMobile && TnMobile.sheet && TnMobile.viewMode
		&& TnMobile.viewMode.isMobile && TnMobile.viewMode.isMobile()) {
		var li = btn.closest('li');
		if (!li) return;
		var statusOf = function(s) { return menu.querySelector('.tn-status-menu-item .tn-sm-dot-' + s); };
		var itemFor = function(s) { var d = statusOf(s); return d ? d.parentNode : null; };
		var removeBtn = li.querySelector('.tn-remove-participant');
		var items = [];
		[['active','Active'], ['withdrawn','Withdrawn'], ['disqualified','Disqualified']].forEach(function(pair) {
			var menuItem = itemFor(pair[0]);
			if (!menuItem) return;
			var onclick = menuItem.getAttribute('onclick') || '';
			// Pull pid + bid out of the existing inline handler so we reuse the
			// exact same arguments the desktop dropdown uses; pass the real menu
			// item element as the 4th arg (menuItemEl) — tnSetParticipantStatus
			// needs it for .closest('li') / menu-state updates.
			var m = onclick.match(/(tnSetParticipantStatus|tnWithdrawIntent)\(\s*(\d+)\s*,\s*'([a-z]+)'\s*,\s*(\d+)/);
			items.push({
				label: pair[1] + (menuItem.classList.contains('tn-sm-active') ? '  \u2713' : ''),
				onTap: function() {
					if (m) {
						window[m[1]](parseInt(m[2], 10), m[3], parseInt(m[4], 10), menuItem);
					}
				}
			});
		});
		if (removeBtn && !removeBtn.disabled) {
			items.push({ label: 'Remove from bracket', danger: true, onTap: function() { tnRemoveParticipant(removeBtn); } });
		}
		TnMobile.sheet.actionSheet(items);
		return;
	}
	// Desktop: absolute dropdown (ARIA menu button). Close all other open menus first.
	document.querySelectorAll('.tn-status-menu.tn-status-open').forEach(function(m) {
		if (m !== menu) window.tnCloseStatusMenu(m, false);
	});
	if (menu.classList.contains('tn-status-open')) { window.tnCloseStatusMenu(menu, true); return; }
	menu.classList.add('tn-status-open');
	btn.setAttribute('aria-expanded', 'true');
	var first = menu.querySelector('[role="menuitem"].tn-sm-active') || menu.querySelector('[role="menuitem"]');
	if (first) first.focus();
};

// Closes a participant status menu, syncs aria-expanded, and optionally returns focus to its trigger.
window.tnCloseStatusMenu = function(menu, returnFocus) {
	if (!menu) return;
	var wasOpen = menu.classList.contains('tn-status-open');
	menu.classList.remove('tn-status-open');
	var trig = menu.parentNode ? menu.parentNode.querySelector('.tn-status-btn') : null;
	if (trig) {
		trig.setAttribute('aria-expanded', 'false');
		// Only reclaim focus if it is still inside the menu (don't steal it from a modal or another control).
		if (returnFocus && wasOpen && menu.contains(document.activeElement)) trig.focus();
	}
};

// Keyboard handling for participant status menus: arrows/Home/End move, Esc/Tab close.
document.addEventListener('keydown', function(e) {
	var menu = e.target && e.target.closest ? e.target.closest('.tn-status-menu.tn-status-open') : null;
	if (!menu) return;
	var items = Array.prototype.slice.call(menu.querySelectorAll('[role="menuitem"]'));
	var i = items.indexOf(e.target);
	var next = null;
	if (e.key === 'ArrowDown') next = items[(i + 1) % items.length];
	else if (e.key === 'ArrowUp') next = items[(i - 1 + items.length) % items.length];
	else if (e.key === 'Home') next = items[0];
	else if (e.key === 'End') next = items[items.length - 1];
	else if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); e.stopPropagation(); window.tnCloseStatusMenu(menu, true); return; }
	else if (e.key === 'Tab') { window.tnCloseStatusMenu(menu, false); return; }
	else return;
	e.preventDefault();
	if (next) next.focus();
});

window.tnEditAlias = function(btn){
			var host = btn.closest('li, tr'); if (!host) return;
			var span = host.querySelector('.tn-alias-text'); if (!span || span.dataset.editing === '1') return;
			var pid = btn.getAttribute('data-pid'), bid = btn.getAttribute('data-bid');
			var current = span.getAttribute('data-alias') || span.textContent.trim();
			var originalHTML = span.innerHTML;
			span.dataset.editing = '1';
			var input = document.createElement('input');
			input.type = 'text'; input.className = 'tn-alias-input'; input.maxLength = 100; input.value = current;
			span.innerHTML = ''; span.appendChild(input);
			input.focus(); input.select();
			var done = false;
			function finish(save){
				if (done) return; done = true;
				var val = input.value.trim();
				if (!save || !val || val === current){ span.innerHTML = originalHTML; delete span.dataset.editing; return; }
				var fd = new FormData();
				fd.append('ParticipantId', pid); fd.append('TournamentId', TnConfig.tournamentId); fd.append('Alias', val);
				// #30: tag the rename so its echo is recognized as this tab's own change.
				var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
				if (window.tnRegisterAction) window.tnRegisterAction(actionId);
				fd.append('ActionId', actionId);
				fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/updatealias', {method:'POST', body:fd})
					.then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
					.then(function(d){
						span.innerHTML = originalHTML; delete span.dataset.editing;
						if (d && d.status === 0){
							var nm = d.alias || val; var link = span.querySelector('a');
							if (link) link.textContent = nm; else span.textContent = nm;
							span.setAttribute('data-alias', nm);
							// Patch the cached bracket data so the Run view / Match Results
							// don't keep showing the old name, then refetch + re-render.
							var bd = TnConfig.bracketData && TnConfig.bracketData[bid];
							if (bd) {
								(bd.Participants || []).forEach(function(p){ if (String(p.ParticipantId) === String(pid)) p.Alias = nm; });
								(bd.Matches || []).forEach(function(m){
									if (String(m.Participant1Id) === String(pid)) m.Participant1Alias = nm;
									if (String(m.Participant2Id) === String(pid)) m.Participant2Alias = nm;
								});
							}
							// Re-render the Run view only when it is showing this bracket;
							// otherwise it would swap in bid's content under another bracket's pill.
							var runSel = document.getElementById('tn-bv-bracket-select');
							if (runSel && String(runSel.value) === String(bid) && typeof window.tnRefreshAndRender === 'function') {
								window.tnRefreshAndRender(bid);
							} else {
								if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(bid);
								if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
							}
						} else { window.tnToast((d && d.error) ? d.error : 'Failed to update name.'); }
					})
					.catch(function(){ span.innerHTML = originalHTML; delete span.dataset.editing; window.tnLost('the new name may or may not have saved', { bids: bid }); });
			}
			input.addEventListener('keydown', function(e){
				if (e.key === 'Enter'){ e.preventDefault(); finish(true); }
				else if (e.key === 'Escape'){ e.preventDefault(); finish(false); }
			});
			input.addEventListener('blur', function(){ finish(true); });
		};

	// Issue 3: for round-robin brackets, let the organizer choose how to resolve a
	// withdrawal/DQ (forfeit vs annul). Default per FIDE: <50% of this participant's
	// matches played -> annul; else forfeit. Other formats apply status directly.
	window.tnWithdrawIntent = function(pid, status, bid, menuItemEl) {
		var li = menuItemEl && menuItemEl.closest ? menuItemEl.closest('li') : null;
		var card = li && li.closest ? li.closest('.tn-bracket-card') : null;
		var method = card ? card.getAttribute('data-method') : '';
		var _bdW = (TnConfig.bracketData || {})[bid];
		var bst = (_bdW && _bdW.Bracket && _bdW.Bracket.Status) || (card && card.getAttribute('data-status')) || 'setup';
		var openMenuW = menuItemEl && menuItemEl.closest ? menuItemEl.closest('.tn-status-menu') : null;
		// Already in that status: nothing to do.
		if (menuItemEl && menuItemEl.classList && menuItemEl.classList.contains('tn-sm-active')) { if (openMenuW) window.tnCloseStatusMenu(openMenuW, true); return; }
		var _pW = (_bdW && _bdW.Participants || []).find(function(p) { return parseInt(p.ParticipantId, 10) === parseInt(pid, 10); });
		var pName = _pW ? (_pW.Alias || _pW.Persona || 'This fighter') : ((li && li.querySelector('.tn-alias-text')) ? li.querySelector('.tn-alias-text').textContent.trim() : 'This fighter');
		// Before the draw nothing is played: the fighter is just left out of it.
		if (bst === 'setup' || !bst) { window.tnSetParticipantStatus(pid, status, bid, menuItemEl, ''); return; }
		// How to undo it, naming only controls that will exist afterwards: a withdrawal that
		// ends the bracket (no other fighter left, or every open match is theirs) locks the
		// status menu until the bracket is reopened.
		var _wdMatches = (_bdW && _bdW.Matches) || [];
		var _wdOpen = _wdMatches.filter(function(m) { return parseInt(m.Counts, 10) > 0 && !m.Result; });
		var _wdInv = function(m) { return parseInt(m.Participant1Id, 10) === parseInt(pid, 10) || parseInt(m.Participant2Id, 10) === parseInt(pid, 10); };
		var _wdActive = (_bdW && _bdW.Participants || []).filter(function(p) { var s2 = String(p.Status || 'active').toLowerCase(); return s2 !== 'withdrawn' && s2 !== 'disqualified'; }).length;
		var _wdEnds = (method !== 'ironman' && method !== 'points') && (_wdActive <= 2 || (_wdOpen.length > 0 && _wdOpen.every(_wdInv)));
		if (method === 'swiss') {
			// Swiss finishes only through a walkover in its last round (or when fewer than two
			// fighters are left to pair). With nothing open the bracket stays live (Finish).
			var _wdLast = 0;
			_wdMatches.forEach(function(m) { if ((m.BracketSide || 'winners') === 'winners') _wdLast = Math.max(_wdLast, parseInt(m.Round, 10) || 0); });
			_wdEnds = _wdOpen.length > 0 && (_wdActive <= 2
				|| (_wdOpen.every(_wdInv) && _wdOpen.every(function(m) { return (parseInt(m.Round, 10) || 0) >= _wdLast; })));
		} else if (_wdOpen.length === 0 && method !== 'ironman' && method !== 'points') {
			// Nothing open (a reopened bracket): round robin and elimination finish at once.
			_wdEnds = true;
		}
		var _wdUndo = _wdEnds
			? 'This finishes the bracket. To undo it, reopen the bracket (Reopen bracket in its More menu), then set them back to Active.'
			: 'To undo it, set them back to Active in this menu.';
		// Round robin asks Forfeit or Annul (below); every other running format says what happens.
		if (method !== 'round-robin') {
			if (openMenuW) window.tnCloseStatusMenu(openMenuW, true);
			var dq = status === 'disqualified';
			var what;
			if (method === 'single' || method === 'double') what = dq
				? 'Their open match goes to the opponent, and they lose their place: a disqualified fighter is not placed.'
				: 'Their open match goes to the opponent. They keep the place they reached (for example, a finalist who withdraws is 2nd).';
			else if (method === 'swiss') what = 'Their match in the current round goes to the opponent; if nobody in that round has fought yet, the round is paired again without them. They are not paired in later rounds' + (dq ? ' and are not placed.' : ', and keep their record and place.');
			else if (method === 'ironman') {
				// Who holds a ring now (the same replay the Run view draws).
				var _imHeld = 0;
				try {
					var _imOutW = ((_bdW && _bdW.Participants) || []).filter(function(x) { var s3 = String(x.Status || 'active').toLowerCase(); return s3 === 'withdrawn' || s3 === 'disqualified'; }).map(function(x) { return parseInt(x.ParticipantId, 10) || 0; });
					var _imK = window.TnIronman.replay(_wdMatches, (_bdW && _bdW.Bracket && _bdW.Bracket.IronmanStatusLog) || [], _imOutW).kings;
					Object.keys(_imK).forEach(function(r) { if (_imK[r] === parseInt(pid, 10)) _imHeld = parseInt(r, 10); });
				} catch (e) {}
				var _imMulti = (parseInt((_bdW && _bdW.Bracket && _bdW.Bracket.Rings) || 1, 10) || 1) > 1;
				what = (dq ? 'They stop fighting and are not placed.' : 'They stop fighting and keep their wins and best streak.')
					+ (_imHeld ? ' They leave ' + (_imMulti ? 'ring ' + _imHeld : 'the ring') + ', which stays open for the next winner.' : '')
					+ (dq ? '' : ' Their current streak ends.');
				_wdUndo = 'Set back to Active (in this menu), they join the line again; ' + (_imHeld ? 'they do not get the ring back.' : 'their streak starts again from their next win.');
			}
			else if (method === 'points') what = dq ? 'Their scores are locked and they are not placed.' : 'Scoring stops for them; they keep their score.';
			else what = '';
			tnConfirm({
				title: (dq ? 'Disqualify ' : 'Withdraw ') + pName + '?',
				body: '<p style="margin:0">' + tnEsc(what) + ' ' + tnEsc(_wdUndo) + '</p>',
				confirmLabel: dq ? 'Disqualify' : 'Withdraw',
				danger: true,
				onConfirm: function() { window.tnSetParticipantStatus(pid, status, bid, menuItemEl, ''); }
			});
			return;
		}

		var verb = (status === 'disqualified') ? 'Disqualify' : 'Withdraw';
		// The last fighter still active: nothing would be left to rank.
		var _actLeft = (_bdW && _bdW.Participants || []).filter(function(p) { var s2 = String(p.Status || 'active').toLowerCase(); return s2 !== 'withdrawn' && s2 !== 'disqualified'; }).length;
		var _lastWarn = _actLeft <= 2 ? '<p class="tn-confirm-warn"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> After this, fewer than two fighters are still active, so the bracket ends. With Annul, ' + (_actLeft <= 1 ? 'no results will remain (No contest).' : 'only the remaining fighter keeps a place.') + '</p>' : '';
		function openModal(defMode) {
			// Close the ⋮ status menu so it doesn't linger behind the confirm.
			var openMenu = menuItemEl && menuItemEl.closest ? menuItemEl.closest('.tn-status-menu') : null;
			if (openMenu) window.tnCloseStatusMenu(openMenu, true);
			tnConfirm({
				title: verb + ' participant',
				body: _lastWarn +
					'<p style="margin:0 0 10px">How should this round-robin participant\u2019s matches be resolved?</p>' +
					'<label style="display:block;margin-bottom:8px;cursor:pointer"><input type="radio" name="tn-wd-mode" value="forfeit"' + (defMode === 'forfeit' ? ' checked' : '') + '> <strong>Forfeit</strong> \u2014 already-fought matches stand; remaining matches become wins for their opponents.</label>' +
					'<label style="display:block;cursor:pointer"><input type="radio" name="tn-wd-mode" value="annul"' + (defMode === 'annul' ? ' checked' : '') + '> <strong>Annul</strong> \u2014 all of their matches stop counting toward everyone\u2019s standings.</label>' +
					'<p style="margin:10px 0 0">' + tnEsc(_wdUndo) + '</p>',
				confirmLabel: verb,
				danger: true,
				onConfirm: function() {
					var sel = document.querySelector('input[name="tn-wd-mode"]:checked');
					window.tnSetParticipantStatus(pid, status, bid, menuItemEl, sel ? sel.value : defMode);
				}
			});
		}

		// FIDE default from this participant's played fraction.
		function defaultFrom(matches) {
			var total = 0, played = 0;
			(matches || []).forEach(function(m) {
				var p1 = parseInt(m.Participant1Id, 10), p2 = parseInt(m.Participant2Id, 10);
				if (p1 === pid || p2 === pid) {
					if (p1 > 0 && p2 > 0) { // ignore bye/placeholder slots
						total++;
						if ((m.Result || '').toString().trim() !== '') played++;
					}
				}
			});
			if (total === 0) return 'forfeit';
			return (played / total < 0.5) ? 'annul' : 'forfeit';
		}

		// Prefer cached matches; otherwise fetch; on any failure default to forfeit.
		var cached = (window.TnConfig && TnConfig.bracketData && TnConfig.bracketData[bid]) ? TnConfig.bracketData[bid].Matches : null;
		if (cached && cached.length) {
			openModal(defaultFrom(cached));
		} else {
			fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches')
				.then(function(r) { return r.json(); })
				.then(function(d) { openModal(defaultFrom(d && d.status === 0 ? d.matches : [])); })
				.catch(function() { openModal('forfeit'); });
		}
	};
		window.tnSetParticipantStatus = function(pid, status, bid, menuItemEl, mode) {
			// Picking the status the fighter already has changes nothing.
			if (status === 'active' && menuItemEl && menuItemEl.classList && menuItemEl.classList.contains('tn-sm-active')) {
				var _om = menuItemEl.closest ? menuItemEl.closest('.tn-status-menu') : null;
				if (_om) window.tnCloseStatusMenu(_om, true);
				return;
			}
			var fd = new FormData();
	fd.append('ParticipantId', pid);
	fd.append('Status', status);
	fd.append('TournamentId', TnConfig.tournamentId);
	if (mode) fd.append('Mode', mode);
	var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
	if (window.tnRegisterAction) window.tnRegisterAction(actionId);
	if (window.tnCollabNudge) window.tnCollabNudge();
	fd.append('ActionId', actionId);
	fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/updateparticipantstatus', {method:'POST', body:fd})
		.then(function(r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
		.then(function(d) {
			if (d && d.status === 0) {
				if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
				var li = menuItemEl.closest('li');
				if (li) {
					// Clear all status classes
					['active','withdrawn','disqualified'].forEach(function(s) {
						li.classList.remove('tn-pstatus-' + s);
					});
					li.classList.remove('tn-checked');
					if (status !== 'active') li.classList.add('tn-pstatus-' + status);
					if (status === 'present') li.classList.add('tn-checked');
					li.dataset.status = status;


					// Update active indicator in menu
					var menu = menuItemEl.closest('.tn-status-menu');
					if (menu) {
						menu.querySelectorAll('.tn-status-menu-item').forEach(function(item) {
							item.classList.remove('tn-sm-active');
						});
						menuItemEl.classList.add('tn-sm-active');
					}

					// Update status pills
					li.querySelectorAll('.tn-pstatus-pill').forEach(function(pill) { pill.remove(); });
					var nameSpan = li.querySelector('span[style*="flex:1"]');
					if (nameSpan && status === 'withdrawn') {
						var pill = document.createElement('span');
						pill.className = 'tn-pstatus-pill tn-pstatus-pill-withdrawn';
						pill.textContent = 'WD';
						nameSpan.appendChild(pill);
					} else if (nameSpan && status === 'disqualified') {
						var pill = document.createElement('span');
						pill.className = 'tn-pstatus-pill tn-pstatus-pill-disqualified';
						pill.textContent = 'DQ';
						nameSpan.appendChild(pill);
					}
				}
				// Close the menu
				var menuWrap = menuItemEl.closest('.tn-status-menu');
				if (menuWrap) window.tnCloseStatusMenu(menuWrap, true);

				// What the change did beyond the status (Swiss/RR returners rejoining, a fighter
				// left out of an elimination draw): the server says it in d.note.
				if (d.note) window.tnToast(String(d.note), 7000);
				// Reflect bracket changes (walkover advancement / completion) immediately.
				if (typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(bid);
			} else {
				window.tnToast((d && d.error) ? d.error : 'Failed to update status.', 6000);
				// The card may be stale (another device finished the bracket): show the current one.
				if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(bid);
				if (typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(bid);
			}
			})
			.catch(function() { window.tnLost('the status may or may not have changed', { bids: bid }); });
			};

// Close status menus when clicking elsewhere
document.addEventListener('click', function(e) {
	if (!e.target.closest('.tn-status-wrap')) {
		document.querySelectorAll('.tn-status-menu.tn-status-open').forEach(function(m) {
			window.tnCloseStatusMenu(m, false);
		});
	}
});

// Shows a small non-blocking stale-data warning at the top of the bracket viz.
window.tnShowStaleWarning = function() {
	var cont = document.getElementById('tn-bv-container');
	if (!cont) return;
	if (cont.querySelector('.tn-bv-stale-warning')) return;
	var w = document.createElement('div');
	w.className = 'tn-bv-stale-warning';
	w.textContent = 'Refresh failed — reload page if data looks wrong';
	cont.insertBefore(w, cont.firstChild);
};

// A result post refused because the match changed on another device (stale: 1):
// close whatever entry is open, say so, and repaint the bracket from the server.
window.tnHandleStaleResult = function(d, bid) {
	if (!d || !d.stale) return false;
	var ov = document.getElementById('tn-recordresult-overlay');
	if (ov && ov.classList.contains('tn-open')) tnCloseModal('tn-recordresult-overlay');
	window.tnToast(d.error || 'This match changed. Check the fighters and record again.', 5000, { assertive: true });
	var b = parseInt(bid, 10) || 0;
	if (!b) { var _s = document.getElementById('tn-bv-bracket-select'); b = _s ? (parseInt(_s.value, 10) || 0) : 0; }
	if (b && typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(b);
	return true;
};
window.tnSubmitQuickResult = function(matchId, result, event, p1Id, p2Id) {
	if (event) event.stopPropagation();
	var btn = (event && event.currentTarget) ? event.currentTarget : ((event && event.target) ? event.target : null);
	if (btn) btn.disabled = true;
	var tid = TnConfig.tournamentId;

	var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
	if (window.tnRegisterAction) window.tnRegisterAction(actionId);

	// Optimistic: mark the match result locally + show a pending state immediately.
	var sel = document.getElementById('tn-bv-bracket-select');
	var bid = sel ? parseInt(sel.value) : 0;
	var prevResult = null, matchObj = null;
	if (bid && TnConfig.bracketData[bid]) {
		(TnConfig.bracketData[bid].Matches || []).forEach(function(m) {
			if (parseInt(m.MatchId) === parseInt(matchId)) { matchObj = m; }
		});
		if (matchObj) {
			prevResult = matchObj.Result;
			matchObj.Result = result;
			matchObj._pending = true;
			if (typeof tnRenderBracketViz === 'function') tnRenderBracketViz(bid);
		}
	}
	if (window.tnCollabNudge) window.tnCollabNudge();

	var fd = new FormData();
	fd.append('Result', result);
	fd.append('Score', '');
	fd.append('Bouts', '[]');
	fd.append('ActionId', actionId);
	// The two fighters the reeve was looking at: the server refuses the result if the
	// match changed since (another device reset or re-recorded a feeder).
	if (p1Id == null && matchObj) { p1Id = matchObj.Participant1Id; p2Id = matchObj.Participant2Id; }
	if (p1Id != null) { fd.append('Participant1Id', parseInt(p1Id, 10) || 0); fd.append('Participant2Id', parseInt(p2Id, 10) || 0); }

	fetch(TnConfig.uir + 'TournamentAjax/match/' + matchId + '/' + tid, {method:'POST', body:fd})
		.then(function(r) { return r.json(); })
		.then(function(d) {
			if (d && d.status === 0) {
				if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
				// settled: a fighter here had withdrawn; the server settled the match itself.
				if (d.settled) window.tnToast(d.settled, 8000);
				if (bid && TnConfig.bracketData[bid]) {
					var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bid) : 0;
					Promise.all([
						fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches').then(function(r) { return r.json(); }),
						fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r) { return r.json(); })
					]).then(function(results) {
						var md = results[0], bd = results[1];
						var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bid, _rt); // a newer fetch of this bracket writes + paints
						if (_rtCur && md && md.status === 0) TnConfig.bracketData[bid].Matches = md.matches;
						if (_rtCur && bd && bd.status === 0 && bd.brackets && TnConfig.bracketData[bid]) {
							var br = bd.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bid); });
							if (br) TnConfig.bracketData[bid].Bracket = br;
						}
						if (_rtCur) tnRenderBracketViz(bid);
						// #35: offer a tap-to-undo now that downstream state is fresh.
						if (!d.settled && window.tnResultRecordedToast) window.tnResultRecordedToast(matchId, bid);
					}).catch(function(err) { console.warn('[tn] refresh failed', err); tnShowStaleWarning(); });
				}
			} else {
				// Reject — roll back the optimistic change and tell the reeve why.
				if (matchObj) { matchObj.Result = prevResult; delete matchObj._pending; if (typeof tnRenderBracketViz === 'function') tnRenderBracketViz(bid); }
				if (btn) btn.disabled = false;
				if (window.tnUnregisterAction) window.tnUnregisterAction(actionId);
				if (window.tnHandleStaleResult(d, bid)) return;
				if (window.tnToast) window.tnToast((d && d.error) ? d.error : 'Result not saved — it may have just been recorded by someone else.');
			}
		})
		.catch(function() {
			if (matchObj) { matchObj.Result = prevResult; delete matchObj._pending; if (typeof tnRenderBracketViz === 'function') tnRenderBracketViz(bid); }
			if (btn) btn.disabled = false;
			window.tnLost('the result may or may not have saved', { bids: bid });
		});
};

})();
