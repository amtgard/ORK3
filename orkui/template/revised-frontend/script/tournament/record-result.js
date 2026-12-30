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
		var won = tnBoutTally(bouts), p1 = won.p1, p2 = won.p2;
		var el = document.getElementById('tn-rr-bout-score');
		if (el) el.textContent = (p1 + p2 > 0) ? (p1 + ' – ' + p2) : '';
	}

	// ---- Auto-populate result dropdown from pip state ----
	function updateResultFromBouts() {
		var won = tnBoutTally(bouts), p1 = won.p1, p2 = won.p2;
		var sel = document.getElementById('tn-rr-result');
		if (!sel || p1 + p2 === 0) return;
		if (p1 > p2)      sel.value = '1-wins';
		else if (p2 > p1) sel.value = '2-wins';
		else {
			// Even pips: only offer a tie in formats that can carry one. In an
			// elimination bracket a tie strands the match, so force a decider.
			var _ov = document.getElementById(OVERLAY);
			var _m  = _ov ? _ov.getAttribute('data-method') : '';
			var _allowTie = window.tnMethodAllowsTie(_m);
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
		if (tnIsVoid(match)) {
			window.tnToast('This match does not count (it was voided), so there is no result to record.', 5000);
			return;
		}
		window.tnHideTooltip();   // the mobile sheet path bypasses tnOpenModal
		bouts = [null, null, null, null, null, null, null, null, null];
		// Editing an already-recorded match — preload the stored bouts and the
		// recorded result instead of opening a blank form that invites an overwrite.
		var _isEdit = !!(match && match.Result && match.Result !== '');
		if (_isEdit) {
			tnMatchBouts(match).slice(0, 9).forEach(function(b, i) { if (b === '1' || b === '2') bouts[i] = b; });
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
		var _bestOf = tnBestOf(_bdata);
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
		// Stash the effective best-of on the overlay so the auto-save
		// countdown (below) can read it for its remaining-pips math.
		var _ov = document.getElementById(OVERLAY);
		if (_ov) _ov.setAttribute('data-best-of', String(_bestOf));
		// Stash the bracket method so the pip/result logic can suppress ties in
		// elimination formats, and hide the Tie option unless the format allows one.
		if (_ov) _ov.setAttribute('data-method', _method || '');
		var _allowTie = window.tnMethodAllowsTie(_method);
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
		// Preload the recorded result for an edit (renderPips re-derives it from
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
			var _why = TnConfig.canManage ? window.tnMatchResetBlock(match) : 'Only an organizer can reset a recorded result.';
			_rsBtn.style.display = _why ? 'none' : '';
			_rsBtn.disabled = false;
			document.getElementById('tn-rr-edit-text').textContent = _why
				? 'This match already has a result. ' + _why
				: 'This match already has a result. To change it, reset it' + (match.ResetAlso ? ' (this ' + String(match.ResetAlso) + ')' : '') + ', then record the correct result.';
			_rsBtn.onclick = function() {
				_rsBtn.disabled = true;
				tnPost('match/' + match.MatchId + '/' + TnConfig.tournamentId + '/reset', {}, { tag: true })
					.then(function(d) {
						if (!d || d.status !== 0) { _rsBtn.disabled = false; tnShowFeedback('tn-recordresult-feedback', (d && d.error) ? d.error : 'Reset failed.', false); return; }
						window.tnCollabBumpSeq(d.seq);
						// Now an open match: clear the old result and let the reeve record the right one.
						bouts = [null, null, null, null, null, null, null, null, null];
						document.getElementById('tn-rr-result').value = '';
						if (_note) _note.hidden = true;
						if (_sv) _sv.style.display = '';
						document.getElementById('tn-rr-round-info').textContent = document.getElementById('tn-rr-round-info').textContent.replace(' \u00b7 Editing recorded result', '');
						renderPips();
						tnShowFeedback('tn-recordresult-feedback', 'Result cleared' + (d.redrawnRounds && d.redrawnRounds.length ? ' (round ' + d.redrawnRounds.join(', ') + ' pairings will be redrawn)' : '') + '. Record the correct result.', true);
						window.tnRefreshAndRender(match.BracketId);
					})
					.catch(function() { _rsBtn.disabled = false; tnShowFeedback('tn-recordresult-feedback', window.tnLostText('the result may or may not have been cleared', { bids: match.BracketId }), false); window.tnResync({ bids: match.BracketId }); });
			};
		}
		document.getElementById('tn-rr-bout-score').textContent = '';
		renderPips();
		tnHideFeedback('tn-recordresult-feedback');
		// Present as a true bottom sheet on mobile (swipe-down dismiss, focus trap,
		// keyboard-safe footer via visualViewport). On desktop it opens as a
		// centered overlay.
		// tnCloseModal already routes _tnSheet overlays through TnMobile.sheet.close,
		// so the submit-success + cancel/close paths tear down cleanly either way.
		tnOpenAsSheet(OVERLAY, {});
	};

	tnWireDialog(OVERLAY, 'tn-recordresult');

	var submitBtn = document.getElementById('tn-recordresult-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn    = this;
			var matchId = document.getElementById('tn-recordresult-match-id').value;
			var tid     = document.getElementById('tn-recordresult-tournament-id').value;
			var result  = document.getElementById('tn-rr-result').value;
			var won     = tnBoutTally(bouts), p1w = won.p1, p2w = won.p2;
			var winnerW = (tnWinnerSide(result) === 2) ? p2w : p1w;
			var loserW  = (tnWinnerSide(result) === 2) ? p1w : p2w;
			var score   = (p1w + p2w > 0) ? (winnerW + '-' + loserW) : '';

			if (!result) { tnShowFeedback('tn-recordresult-feedback', 'Choose who won before saving.', false); var _fb = document.getElementById('tn-recordresult-feedback'); if (_fb) _fb.setAttribute('data-tn-pick-prompt', '1'); return; }
			// The result must agree with the bouts entered (the server refuses it otherwise):
			// a win needs the winner ahead, within the best-of; a tie needs level bouts.
			var _bwMsg = '';
			var _isWin = (result === '1-wins' || result === '2-wins');
			var _ovBo = parseInt(document.getElementById(OVERLAY).getAttribute('data-best-of'), 10) || 1;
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

			btn.disabled = true;
			var actionId = tnOwnAction();
			var fd = {
				Result: result,
				Score: score,
				Bouts: JSON.stringify(bouts.filter(function(b) { return b !== null; })),
				ActionId: actionId
			};
			var _ovP = document.getElementById(OVERLAY);
			if (_ovP && _ovP.hasAttribute('data-p1')) { fd.Participant1Id = _ovP.getAttribute('data-p1'); fd.Participant2Id = _ovP.getAttribute('data-p2'); }

			tnPost('match/' + matchId + '/' + tid, fd)
				.then(function(d) {
					btn.disabled = false;
					if (d && d.status === 0) {
						window.tnCollabBumpSeq(d.seq);
						// settled: a fighter here had withdrawn; the server settled the match itself.
						if (d.settled) window.tnToast(d.settled, 8000);
						tnShowFeedback('tn-recordresult-feedback', d.settled ? 'Settled automatically (see the message).' : 'Result saved!', true);
						setTimeout(function() {
							tnCloseModal(OVERLAY);
							var bid = tnRunBid();
							if (bid && TnConfig.bracketData[bid]) {
								// Offer a tap-to-undo now that downstream state is fresh.
								tnRepullAndPaint(bid, function() { window.tnResultRecordedToast(matchId, bid); });
							}
						}, 400);
					} else {
						window.tnUnregisterAction(actionId);
						if (window.tnHandleStaleResult(d, _ovP ? _ovP.getAttribute('data-bid') : 0)) return;
						tnShowFeedback('tn-recordresult-feedback', (d && d.error) ? d.error : 'Failed to save result.', false);
					}
				})
				.catch(function() {
					btn.disabled = false;
					// The write may have committed server-side before we timed out/failed.
					// Drop our own-action registration so the echo is treated as new and the
					// collab loop refetches, keeping the initiator's screen in sync.
					window.tnUnregisterAction(actionId);
					var _lb = _ovP ? _ovP.getAttribute('data-bid') : 0;
					tnShowFeedback('tn-recordresult-feedback', window.tnLostText('the result may or may not have saved', { bids: _lb }), false); window.tnResync({ bids: _lb });
				});
		});
	}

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
	var b = parseInt(bid, 10) || tnRunBid();
	if (b) window.tnRefreshAndRender(b);
	return true;
};
window.tnSubmitQuickResult = function(matchId, result, event, p1Id, p2Id) {
	if (event) event.stopPropagation();
	var btn = (event && event.currentTarget) ? event.currentTarget : ((event && event.target) ? event.target : null);
	if (btn) btn.disabled = true;
	var tid = TnConfig.tournamentId;

	var actionId = tnOwnAction();

	// Optimistic: mark the match result locally + show a pending state immediately.
	var bid = tnRunBid();
	var prevResult = null, matchObj = null;
	if (bid && TnConfig.bracketData[bid]) {
		(TnConfig.bracketData[bid].Matches || []).forEach(function(m) {
			if (parseInt(m.MatchId) === parseInt(matchId)) { matchObj = m; }
		});
		if (matchObj) {
			prevResult = matchObj.Result;
			matchObj.Result = result;
			matchObj._pending = true;
			tnRenderBracketViz(bid);
		}
	}

	var fd = { Result: result, Score: '', Bouts: '[]', ActionId: actionId };
	// The two fighters the reeve was looking at: the server refuses the result if the
	// match changed since (another device reset or re-recorded a feeder).
	if (p1Id == null && matchObj) { p1Id = matchObj.Participant1Id; p2Id = matchObj.Participant2Id; }
	if (p1Id != null) { fd.Participant1Id = parseInt(p1Id, 10) || 0; fd.Participant2Id = parseInt(p2Id, 10) || 0; }

	tnPost('match/' + matchId + '/' + tid, fd)
		.then(function(d) {
			if (d && d.status === 0) {
				window.tnCollabBumpSeq(d.seq);
				// settled: a fighter here had withdrawn; the server settled the match itself.
				if (d.settled) window.tnToast(d.settled, 8000);
				if (bid && TnConfig.bracketData[bid]) {
					// Offer a tap-to-undo now that downstream state is fresh.
					tnRepullAndPaint(bid, function() { if (!d.settled) window.tnResultRecordedToast(matchId, bid); });
				}
			} else {
				// Reject — roll back the optimistic change and tell the reeve why.
				if (matchObj) { matchObj.Result = prevResult; delete matchObj._pending; tnRenderBracketViz(bid); }
				if (btn) btn.disabled = false;
				window.tnUnregisterAction(actionId);
				if (window.tnHandleStaleResult(d, bid)) return;
				window.tnToast((d && d.error) ? d.error : 'Result not saved — it may have just been recorded by someone else.');
			}
		})
		.catch(function() {
			if (matchObj) { matchObj.Result = prevResult; delete matchObj._pending; tnRenderBracketViz(bid); }
			if (btn) btn.disabled = false;
			window.tnLost('the result may or may not have saved', { bids: bid });
		});
};

})();

// ================================================================
// Pip majority → soft auto-commit
// The dialog mirrors pip state to the result dropdown but does not save
// without a button click. When one fighter reaches mathematical majority
// (the other side can no longer catch up), we start a 2s visible countdown
// and auto-click the submit button. Any pip click or a modal close cancels.
// ================================================================
(function(){
	'use strict';
	function $(id){ return document.getElementById(id); }

	var rrOverlay  = $('tn-recordresult-overlay');
	var scoreEl    = $('tn-rr-bout-score');
	if (!rrOverlay || !scoreEl) return;

	var commitTimer = null;
	var countdownTimer = null;

	function countWins(side){
		return document.querySelectorAll('#tn-rr-pips-' + side + ' .tn-pip-win').length;
	}

	function cancelCommit(){
		if (commitTimer){ clearTimeout(commitTimer); commitTimer = null; }
		if (countdownTimer){ clearInterval(countdownTimer); countdownTimer = null; }
		if (scoreEl.dataset.tnAutocommit === '1'){
			scoreEl.dataset.tnAutocommit = '';
			scoreEl.style.color = '';
			// let renderPips / updateScoreDisplay repaint naturally on the next click
		}
	}

	var commitSide = 0;
	function startCommit(winnerLabel, side){
		cancelCommit();
		commitSide = side || 0;
		scoreEl.dataset.tnAutocommit = '1';
		scoreEl.style.color = '#276749';
		var remaining = 2;
		// Build stable DOM ONCE so the cancel link doesn't race user clicks.
		scoreEl.innerHTML = '';
		var winStrong = document.createElement('strong');
		winStrong.textContent = winnerLabel;
		scoreEl.appendChild(winStrong);
		scoreEl.appendChild(document.createTextNode(' · saving in '));
		var numSpan = document.createElement('span');
		numSpan.className = 'tn-rr-countdown-num';
		numSpan.textContent = String(remaining);
		scoreEl.appendChild(numSpan);
		scoreEl.appendChild(document.createTextNode('s · '));
		var cancelLink = document.createElement('a');
		cancelLink.href = '#';
		cancelLink.id = 'tn-rr-cancel-commit';
		cancelLink.style.color = '#e53e3e';
		cancelLink.style.textDecoration = 'underline';
		cancelLink.textContent = 'cancel';
		cancelLink.addEventListener('click', function(e){ e.preventDefault(); cancelCommit(); });
		scoreEl.appendChild(cancelLink);
		countdownTimer = setInterval(function(){
			remaining--;
			if (remaining <= 0){ clearInterval(countdownTimer); countdownTimer = null; return; }
			numSpan.textContent = String(remaining);
		}, 1000);
		commitTimer = setTimeout(function(){
			commitTimer = null;
			scoreEl.dataset.tnAutocommit = '';
			scoreEl.style.color = '';
			// Abort if modal was closed mid-countdown.
			if (!rrOverlay.classList.contains('tn-open')) return;
			var sb = $('tn-recordresult-submit');
			if (sb && !sb.disabled) sb.click();
		}, 2000);
	}

	function evaluate(){
		var p1 = countWins(1);
		var p2 = countWins(2);
		var total = p1 + p2;
		if (total === 0){ cancelCommit(); return; }
		// Effective best-of is stashed on the overlay by tnOpenRecordResult.
		var bestOf = parseInt(rrOverlay.getAttribute('data-best-of'), 10);
		var remaining = bestOf - total;
		if (p1 > p2 && (p1 - p2) > remaining){
			var n1 = $('tn-rr-p1-name') ? $('tn-rr-p1-name').textContent : 'Player 1';
			startCommit(n1 + ' wins', 1);
		} else if (p2 > p1 && (p2 - p1) > remaining){
			var n2 = $('tn-rr-p2-name') ? $('tn-rr-p2-name').textContent : 'Player 2';
			startCommit(n2 + ' wins', 2);
		} else {
			cancelCommit();
		}
	}

	// Piggyback on pip clicks: the existing click handler fires first
	// (it was attached with addEventListener during IIFE init), then
	// our bubble-phase listener reads the freshly-painted pip classes.
	['tn-rr-pips-1','tn-rr-pips-2'].forEach(function(id){
		var el = $(id);
		if (!el) return;
		el.addEventListener('click', function(){
			setTimeout(evaluate, 0); // after existing handler completes
		});
	});

	// The reeve picks a different result by hand (winner button or the Other result
	// select) while the countdown runs: stop it and show the bout score again, so the
	// line never says "F4 wins, saving" beside a different selection.
	function onManualPick(){
		if (scoreEl.dataset.tnAutocommit !== '1') return;
		var sel = $('tn-rr-result');
		if (sel && sel.value === commitSide + '-wins') return;
		cancelCommit();
		var a = countWins(1), b = countWins(2);
		scoreEl.textContent = (a + b > 0) ? (a + ' \u2013 ' + b) : '';
	}
	rrOverlay.querySelectorAll('.tn-win').forEach(function(b){ b.addEventListener('click', function(){ setTimeout(onManualPick, 0); }); });
	var _rrSel = $('tn-rr-result');
	if (_rrSel) _rrSel.addEventListener('change', function(){ setTimeout(onManualPick, 0); });

	// Closing the modal cancels any pending commit
	var mo = new MutationObserver(function(){
		if (!rrOverlay.classList.contains('tn-open')) cancelCommit();
	});
	mo.observe(rrOverlay, { attributes: true, attributeFilter: ['class'] });
})();
