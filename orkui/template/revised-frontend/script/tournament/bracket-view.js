// Tournament page: Run tab: draws the bracket on screen, for every format.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ============================================================
// Bracket Visualization
// ============================================================
(function() {
	// Module-level refs for currently-open quick-result bar (closed by ref instead of
	// document-wide querySelectorAll on every match-card click).
	var _openQrBar = null, _openQrBox = null;
	// Exposed so the collab delta loop can tell when the local user has an open
	// quick-result bar (in-progress entry) and defer a destructive re-render.
	window.tnQrEntryOpen = function() { return !!_openQrBar; };
	// True when the match under the open quick-result bar no longer matches what the bar
	// was opened on (recorded, voided or different fighters) in the stored data.
	window.tnQrOpenMatchChanged = function(bid) {
		if (!_openQrBar || !_openQrBox) return false;
		var mid = String(_openQrBox.dataset.matchid || '');
		var bd = TnConfig.bracketData[bid];
		var m = bd && bd.Matches ? bd.Matches.find(function(x) { return String(x.MatchId) === mid; }) : null;
		if (!m) return true;
		return !!m.Result || !!(m.Voided && m.Voided !== '0')
			|| String(parseInt(m.Participant1Id, 10) || 0) !== String(_openQrBox.dataset.p1 || '')
			|| String(parseInt(m.Participant2Id, 10) || 0) !== String(_openQrBox.dataset.p2 || '');
	};
	// Per-bracket request sequence for the matches/brackets refresh paths
	// (tnRefreshAndRender, collab refetchBracket, spectator refreshAll): each fetch
	// takes a token up front and only the newest may write + paint, so an older
	// response landing late can't overwrite a newer render (e.g. drop the GF reset
	// banner). A stale response is still applied while Matches has never loaded, so
	// a failed newer fetch can't strand the bracket on 'Loading bracket…'.
	var _tnBvReqSeq = {};
	window.tnBvReqBegin = function(bid) { bid = parseInt(bid, 10) || 0; return (_tnBvReqSeq[bid] = (_tnBvReqSeq[bid] || 0) + 1); };
	window.tnBvReqCurrent = function(bid, tok) {
		bid = parseInt(bid, 10) || 0;
		if (tok === _tnBvReqSeq[bid]) return true;
		var _rb = TnConfig.bracketData && TnConfig.bracketData[bid];
		return !!(_rb && _rb.Matches === undefined);
	};
	// Find first bracket id with matches, or first bracket
	function firstBracketId() {
		var bd = TnConfig.bracketData;
		// A running bracket first, then any drawn one (Matches may be lazy: the _hasMatches flag, #63).
		for (var bidL in bd) {
			if (bd.hasOwnProperty(bidL) && bd[bidL].Bracket && bd[bidL].Bracket.Status === 'active') return parseInt(bidL);
		}
		for (var bidA in bd) {
			if (bd.hasOwnProperty(bidA) && ((bd[bidA].Matches && bd[bidA].Matches.length > 0) || bd[bidA]._hasMatches)) return parseInt(bidA);
		}
		for (var bidB in bd) { if (bd.hasOwnProperty(bidB)) return parseInt(bidB); }
		return 0;
	}

	// ── Server standings for the Run view ──
	// Tournament::GetStandings is the one ranking authority (ties, withdrawals, DQ,
	// Swiss tiebreaks, joint 3rd). The Run view never re-ranks: it reads these rows.
	// Each bracket's rows are tagged with a signature of what ranks depend on (status,
	// results, fighters' status); a stale bracket triggers one standings fetch and a
	// repaint when it lands.
	var _tnStdSig = {}, _tnStdTimer = null, _tnStdBusy = false, _tnStdAgain = false;
	function tnStdSigOf(bid) {
		var bd = TnConfig.bracketData && TnConfig.bracketData[bid];
		if (!bd || !bd.Bracket || bd.Matches === undefined) return '';
		var b = bd.Bracket, parts = [b.Status || '', b.TiebreakerDeclined || 0];
		(bd.Matches || []).forEach(function(m) {
			parts.push(m.MatchId + ':' + (m.Result || '') + ':' + (m.Voided && m.Voided !== '0' ? 1 : 0) + ':' + (m.Participant1Id || 0) + ':' + (m.Participant2Id || 0));
		});
		(bd.Participants || []).forEach(function(p) { parts.push('p' + p.ParticipantId + ':' + (p.Status || '')); });
		return parts.join('|');
	}
	function tnStdRequest() {
		if (_tnStdBusy) { _tnStdAgain = true; return; }
		clearTimeout(_tnStdTimer);
		_tnStdTimer = setTimeout(function() {
			_tnStdBusy = true;
			var snap = {};
			Object.keys(TnConfig.bracketData || {}).forEach(function(k) { snap[k] = tnStdSigOf(k); });
			tnFetchStandings()
				.then(function(d) {
					if (!d || d.status !== 0) return;
					if (d.superseded) { _tnStdAgain = true; return; }
					var sd = d.standings || {};
					if (d.leaderboard) TnConfig.leaderboard = d.leaderboard;
					TnConfig.standingsData = TnConfig.standingsData || {};
					Object.keys(snap).forEach(function(k) {
						if (!snap[k]) return;
						if (sd[k]) TnConfig.standingsData[k] = sd[k];
						_tnStdSig[k] = snap[k];
					});
					var sel = document.getElementById('tn-bv-bracket-select');
					var cur = sel ? (parseInt(sel.value, 10) || 0) : 0;
					if (cur && _tnStdSig[cur] && _tnStdSig[cur] === tnStdSigOf(cur)) {
						if (window.tnQrEntryOpen && window.tnQrEntryOpen()) window._tnPendingRerenderBid = cur;
						else if (!(window.TnQuickBracket && window.TnQuickBracket.holdRepaint(cur))) tnRenderBracketViz(cur);
					}
				})
				.catch(function(err) { console.warn('[tn] standings fetch failed', err); })
				.then(function() {
					_tnStdBusy = false;
					if (_tnStdAgain) { _tnStdAgain = false; tnStdRequest(); }
				});
		}, 120);
	}
	// Current server rows for a bracket, or null while they are being fetched.
	window.tnServerStandings = function(bid) {
		bid = parseInt(bid, 10) || 0;
		var sig = tnStdSigOf(bid);
		if (sig && _tnStdSig[bid] === sig) return (TnConfig.standingsData || {})[bid] || [];
		tnStdRequest();
		return null;
	};
	// Placed rows (Placed !== false, Rank > 0) in server order.
	window.tnPlacedRows = function(rows) {
		return (rows || []).filter(function(r) { return r.Placed !== false && (parseInt(r.Rank, 10) || 0) > 0; });
	};

	// force: paint even while a Quick Bracket editor is open on this bracket (the editor is
	// reopened from its snapshot). Otherwise an open editor withholds the paint until it closes.
	function tnRefreshAndRender(bracketId, lazyLoad, force) {
		var tid = TnConfig.tournamentId;
		var _qbHold = function() { return !force && window.TnQuickBracket && window.TnQuickBracket.holdRepaint(bracketId); };
		// Invalidate any in-flight ironman fast-path fetch so it can't land after this fuller refresh.
		if (_tnImInfoSeq) _tnImInfoSeq[bracketId] = (_tnImInfoSeq[bracketId] || 0) + 1;
		var _reqTok = window.tnBvReqBegin(bracketId);
		var _rbd = TnConfig.bracketData[bracketId];
		var _isPtsR = !!(_rbd && _rbd.Bracket && _rbd.Bracket.Method === 'points');
		Promise.all([
			fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/matches').then(function(r){ return r.json(); }),
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r){ return r.json(); }),
			fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/participants').then(function(r){ return r.json(); }),
			// Points: the grid's scores and statuses live in the point standings.
			_isPtsR ? fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/pointstandings').then(function(r){ return r.json(); }).catch(function() { return null; }) : Promise.resolve(null)
		]).then(function(results) {
			var mData = results[0], bData = results[1], pData = results[2];
			if (results[3] && results[3].status === 0 && TnConfig.bracketData[bracketId]) TnConfig.bracketData[bracketId].PointStandings = results[3].standings || [];
			// A newer refresh of this bracket is in flight: let it write and paint the
			// matches; still keep Participants and the card/standings in step.
			if (!window.tnBvReqCurrent(bracketId, _reqTok)) {
				if (pData && pData.status === 0 && TnConfig.bracketData[bracketId]) TnConfig.bracketData[bracketId].Participants = pData.participants || [];
				if (!lazyLoad) {
					// The newer response may already have painted with older Participants
					// (e.g. a fresh WD/DQ): repaint from the store, which holds the newest Matches.
					var _sbd = TnConfig.bracketData[bracketId];
					if (_sbd && _sbd.Matches !== undefined && !window.tnQrEntryOpen() && !_qbHold()) tnRenderBracketViz(bracketId);
					if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(bracketId);
					if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
				}
				return;
			}
			if (mData.status === 0 && TnConfig.bracketData[bracketId]) {
				TnConfig.bracketData[bracketId].Matches = mData.matches || [];
			} else if (TnConfig.bracketData[bracketId] && TnConfig.bracketData[bracketId].Matches === undefined) {
				// Server-side get_matches error on a never-loaded bracket: show the #52
				// Retry state instead of leaving the render guard on 'Loading bracket…'.
				TnConfig.bracketData[bracketId]._matchesLoadError = true;
			}
			if (bData.status === 0 && bData.brackets && TnConfig.bracketData[bracketId]) {
				var br = bData.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bracketId); });
				if (br) TnConfig.bracketData[bracketId].Bracket = br;
			}
			// Keep Participants fresh too (e.g. added in another tab).
			if (pData && pData.status === 0 && TnConfig.bracketData[bracketId]) {
				TnConfig.bracketData[bracketId].Participants = pData.participants || [];
			}
			if (!_qbHold()) tnRenderBracketViz(bracketId);
			// A real refresh (not the first lazy match load) follows a mutation: keep
			// the Brackets-tab card, header stats and standings in step with the Run view.
			if (!lazyLoad) {
				if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(bracketId);
				if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
			}
		}).catch(function(err){
			console.warn('[tn] refresh failed', err);
			if (!window.tnBvReqCurrent(bracketId, _reqTok)) return;
			// #52: remember the load failed so the renderer shows an explicit error state
			// instead of masquerading as an empty bracket (enabled Generate + no wipe warning).
			if (TnConfig.bracketData[bracketId]) TnConfig.bracketData[bracketId]._matchesLoadError = true;
			if (!_qbHold()) tnRenderBracketViz(bracketId);
			if (window.tnShowStaleWarning) tnShowStaleWarning();
		});
	}

	function renderBracketVizBase(bracketId) {
		tnHideTooltip();
		var container = document.getElementById('tn-bv-container');
		if (!container) return;
		container.innerHTML = '';
		// Quick Bracket editor/swap state belongs to the draft render only. Decided up front, before
		// any early return, so loading/error/non-draft paints never leave an orphan input or dropdown
		// on <body>. A draft paint skips this: renderDraft closes the editor itself and keeps _restore.
		if (window.TnQuickBracket) {
			var _qbBd = TnConfig.bracketData[bracketId];
			if (!(_qbBd && window.TnQuickBracket.isDraft(_qbBd))) window.TnQuickBracket.teardown();
		}
		// The wipe detaches any open quick-result bar; drop the stale pointers so
		// tooltips and deferred peer repaints aren't suppressed forever.
		_openQrBar = null; _openQrBox = null;

		var bd = TnConfig.bracketData[bracketId];
		if (!bd) { container.innerHTML = '<div class="tn-bv-empty">Bracket not found.</div>'; return; }
		// Remember the Run bracket so a reload returns to it instead of the first one.
		try { sessionStorage.setItem('tnRunBracket_' + TnConfig.tournamentId, String(bracketId)); } catch (e) {}

		// #63 lazy-load: Matches are stripped from the initial payload and fetched on the
		// first render of each bracket via the existing refresh helper, then cached
		// (Matches becomes an array). The _matchesLoaded guard also prevents a failed
		// fetch (tnRefreshAndRender's catch re-renders without setting Matches) from looping.
		if (bd.Matches === undefined && !bd._matchesLoaded) {
			bd._matchesLoaded = true;
			container.innerHTML = '<div class="tn-bv-empty">Loading bracket…</div>';
			tnRefreshAndRender(bracketId, true);
			return;
		}
		// The lazy fetch is still in flight (another render — e.g. a collab refetch
		// or a tab switch — landed first): keep the placeholder rather than painting
		// an empty tree that would omit state such as the GF reset banner.
		if (bd.Matches === undefined && bd._matchesLoaded && !bd._matchesLoadError) {
			container.innerHTML = '<div class="tn-bv-empty">Loading bracket…</div>';
			return;
		}

		// #52: matches never loaded (fetch failed). Show an explicit, retryable error
		// state rather than the empty "No matches yet — Generate" state, which would
		// offer an enabled Generate and hide the destructive-regen warning.
		if (bd.Matches === undefined && bd._matchesLoadError) {
			container.innerHTML = '';
			var errBox = document.createElement('div');
			errBox.className = 'tn-bv-empty';
			errBox.innerHTML = 'Couldn\'t load matches. ';
			var retryBtn = document.createElement('button');
			retryBtn.type = 'button';
			retryBtn.className = 'tn-btn tn-btn-outline tn-btn-sm';
			retryBtn.innerHTML = '<i class="fas fa-redo"></i> Retry';
			retryBtn.onclick = function() { bd._matchesLoaded = false; bd._matchesLoadError = false; tnRenderBracketViz(bracketId); };
			errBox.appendChild(retryBtn);
			container.appendChild(errBox);
			return;
		}

		var bracket      = bd.Bracket;
		var matches      = bd.Matches  || [];
		var participants = bd.Participants || [];
		var method       = bracket.Method;

		// Participant lookup by id
		var pMap = {};
		participants.forEach(function(p) { pMap[p.ParticipantId] = p; });
		// Quick Bracket draft: an empty seeded draw filled in place (script/tournament-quickbracket.js).
		if (window.TnQuickBracket && window.TnQuickBracket.isDraft(bd)) {
			window.TnQuickBracket.renderDraft(container, bd, bracketId, function(c, ms, pm) { renderElimTree(c, ms, pm, method, bracketId); });
			return;
		}

		// Run bar: progress, Start/Generate, and Re-generate behind a "More" menu.
		// The bracket pill above already names the bracket, so the bar does not repeat it.
		if (TnConfig.canManage) {
			var bar = document.createElement('div');
			bar.className = 'tn-bv-generate-bar tn-runbar';
			if (matches.length > 0) {
				// One definition of a match count everywhere (tnMatchCounts / PHP twin).
				var _mc = tnMatchCounts(matches);
				var resolved   = _mc.done;
				var ready      = _mc.ready;
				var progInfo = document.createElement('span');
				progInfo.className = 'tn-bv-progress-info';
				if (method === 'ironman') {
					// Ironman fights have participant_2_id = 0, so resolvable === 0 and an
					// "X/Y complete" ratio is meaningless ("3/0"). Show a fight count instead.
					var recorded = matches.filter(function(m) { return m.Result && m.Result !== ''; }).length;
					progInfo.textContent = recorded + ' fight' + (recorded === 1 ? '' : 's') + ' recorded';
				} else {
					var total = _mc.total, done = _mc.done;
					progInfo.innerHTML = done + ' of ' + total + ' matches complete' + (ready > 0 ? ' &middot; <span class="tn-bv-pi-ready">' + ready + ' ready to fight</span>' : '');
				}
				bar.appendChild(progInfo);
			}
			// Points brackets have no draw, but they still have to be started: the server
			// only accepts scores once the bracket leaves setup. One participant is enough.
			if (method === 'points' && participants.length >= 1 && (!bracket.Status || bracket.Status === 'setup')) {
				var startBtn = document.createElement('button');
				startBtn.className = 'tn-btn tn-btn-primary tn-btn-sm';
				startBtn.innerHTML = '<i class="fas fa-play"></i> Start Scoring';
				startBtn.onclick = function() { tnGenerateMatches(bracketId, TnConfig.tournamentId); };
				bar.appendChild(startBtn);
			}
			// No Regenerate for points brackets (no draw) or once the bracket is
			// complete/finalized — matches the Brackets-tab card's server-side gate.
			// Generate only in setup; Regenerate only for an active bracket with a draw.
			if (participants.length >= 2 && method !== 'ironman' && method !== 'points'
				&& (!bracket.Status || bracket.Status === 'setup' || (bracket.Status === 'active' && matches.length > 0))) {
				var isRegenerate = matches.length > 0;
				var _rmc = tnMatchCounts(matches);
				var genBtn = document.createElement('button');
				genBtn.type = 'button';
				if (!isRegenerate) {
					genBtn.className = 'tn-btn tn-btn-primary tn-btn-sm';
					genBtn.innerHTML = '<i class="fas fa-play"></i> Generate draw';
					genBtn.onclick = function() { tnGenerateMatches(bracketId, TnConfig.tournamentId); };
					bar.appendChild(genBtn);
				} else {
					// Destructive: kept off the strip, inside a "More" menu that spells out the
					// consequence. tnGenerateMatches keeps its own confirm.
					var menu = document.createElement('details');
					menu.className = 'tn-menu';
					menu.innerHTML = '<summary class="tn-btn tn-btn-outline tn-btn-sm" aria-label="More bracket actions"><i class="fas fa-ellipsis-h" aria-hidden="true"></i> More</summary><div class="tn-menu-pop" role="menu"></div>';
					genBtn.className = 'tn-menu-item tn-menu-danger';
					genBtn.setAttribute('role', 'menuitem');
					// Same offer and wording as the Brackets-tab menu: the server clears and
					// redraws an active bracket whether or not results exist, so say so.
					genBtn.innerHTML = '<i class="fas fa-redo" aria-hidden="true"></i><span><strong>Re-generate draw</strong><small>'
						+ 'Throws away all ' + _rmc.total + ' match' + (_rmc.total === 1 ? '' : 'es') + (_rmc.done ? ', including ' + _rmc.done + ' recorded result' + (_rmc.done === 1 ? '' : 's') : '') + ', and draws a new bracket.'
						+ '</small></span>';
					genBtn.onclick = function() { menu.open = false; tnGenerateMatches(bracketId, TnConfig.tournamentId); };
					// Swiss: stop after the round in play (the rounds after it are removed).
					if (method === 'swiss' && bracket.Status === 'active') {
						var endBtn = document.createElement('button');
						endBtn.type = 'button';
						endBtn.className = 'tn-menu-item';
						endBtn.setAttribute('role', 'menuitem');
						endBtn.innerHTML = '<i class="fas fa-step-forward" aria-hidden="true"></i><span><strong>End after this round</strong><small>No more rounds are paired: the round in play is the last. The rounds after it are removed.</small></span>';
						endBtn.onclick = function() { menu.open = false; window.tnEndSwissEarly(bracketId); };
						menu.querySelector('.tn-menu-pop').appendChild(endBtn);
					}
					menu.querySelector('.tn-menu-pop').appendChild(genBtn);
					bar.appendChild(menu);
				}
			}
			// A running bracket with no matches (an interrupted draw): offer the draw again
			// instead of leaving the reeve with nothing to press.
			if (participants.length >= 2 && method !== 'ironman' && method !== 'points' && bracket.Status === 'active' && matches.length === 0) {
				var reGenBtn = document.createElement('button');
				reGenBtn.type = 'button';
				reGenBtn.className = 'tn-btn tn-btn-primary tn-btn-sm';
				reGenBtn.innerHTML = '<i class="fas fa-play"></i> Generate draw';
				reGenBtn.onclick = function() {
					tnConfirm({ title: 'Generate the draw again?', body: 'This bracket is running but has no matches. Draw it now?', confirmLabel: 'Generate', onConfirm: function() { window.tnRegenCommit(bracketId, TnConfig.tournamentId); } });
				};
				bar.appendChild(reGenBtn);
			}
			// Drawn formats (ironman and points have their own finished bars): a finished
			// bracket can always be reopened to correct it (a mistaken withdrawal, a wrong
			// result), and a reopened bracket with nothing left to fight can be finished.
			if (method !== 'ironman' && method !== 'points' && matches.length > 0) {
				var _bst = String(bracket.Status || '');
				if (_bst === 'complete' || _bst === 'finalized') {
					var reopenBtn = document.createElement('button');
					reopenBtn.type = 'button';
					reopenBtn.className = 'tn-btn tn-btn-outline tn-btn-sm tn-bv-reopen-btn';
					reopenBtn.innerHTML = '<i class="fas fa-lock-open" aria-hidden="true"></i> Reopen bracket';
					reopenBtn.setAttribute('data-tip', 'Unlocks the results to correct them (reset a match, set a fighter back to Active). Every result is kept.');
					reopenBtn.setAttribute('data-tip-right', '');
					reopenBtn.onclick = function() { window.tnReopenBracket(bracketId); };
					bar.appendChild(reopenBtn);
				} else if (_bst === 'active') {
					if (window.tnNothingToFight(matches)) {
						var finBtn = document.createElement('button');
						finBtn.type = 'button';
						finBtn.className = 'tn-btn tn-btn-primary tn-btn-sm tn-bv-finish-btn';
						finBtn.innerHTML = '<i class="fas fa-flag-checkered" aria-hidden="true"></i> Finish bracket';
						finBtn.setAttribute('data-tip', 'Nothing is left to fight. Finish the bracket to record the final standings.');
						finBtn.setAttribute('data-tip-right', '');
						finBtn.onclick = function() { window.tnFinishBracket(bracketId); };
						bar.appendChild(finBtn);
					}
				}
			}
			if (bar.firstChild) container.appendChild(bar);
		}

		if (matches.length === 0 && method !== 'ironman' && method !== 'points') {
			var empty = document.createElement('div');
			empty.className = 'tn-bv-empty';
			empty.textContent = participants.length < 2
				? 'Add at least 2 fighters to generate a draw.'
				: (!bracket.Status || bracket.Status === 'setup')
					? 'No draw yet.' + (TnConfig.canManage ? ' Use Generate draw to create the matches.' : '')
					: 'No matches yet.';
			container.appendChild(empty);
			return;
		}

		// Route to correct renderer
		if (method === 'single' || method === 'double') {
			renderElimTree(container, matches, pMap, method, bracketId);
		} else if (method === 'ironman') {
			renderIronmanView(container, matches, pMap, participants, bracketId);
		} else if (method === 'points') {
			renderPointsView(container, bd, bracketId);
		} else {
			renderRoundTable(container, matches, pMap, bracketId);
		}
		// A decision banner (3rd place, Grand Final rematch, tie for first) is the way to
		// finish in that state: do not offer a second, plain Finish beside it.
		var _finB = container.querySelector('.tn-bv-finish-btn');
		if (_finB && container.querySelector('.tn-gf-confirm-banner')) {
			var _finBar = _finB.parentNode;
			_finB.parentNode.removeChild(_finB);
			if (_finBar && !_finBar.firstChild && _finBar.parentNode) _finBar.parentNode.removeChild(_finBar);
		}
	}
	// Every paint is followed by the layout pass in enhance.js (Grand Final
	// placement, auto-fit, ironman numbers note, round pills).
	window.tnRenderBracketViz = function(bracketId) {
		var ret = renderBracketVizBase.apply(this, arguments);
		if (window.tnBvAfterRender) {
			try { window.tnBvAfterRender(parseInt(bracketId, 10) || 0); } catch (e) { console.warn('[tn] after-render', e); }
		}
		return ret;
	};

	// -- Points-bracket renderer --
	// Draws the score grid on the Run view and on the Brackets-tab card. Clicks and typing
	// are handled by delegation (.tn-pip, .tn-points-input).
	// Brackets tab: draw the grid of every points card in `root` from the data on the card.
	window.tnFillPointsCards = function(root) {
		(root || document).querySelectorAll('.tn-points-card').forEach(function(el) {
			var bd;
			try { bd = JSON.parse(el.getAttribute('data-points') || '{}'); } catch (e) { return; }
			el.innerHTML = '';
			renderPointsView(el, bd, parseInt(el.dataset.bid, 10) || 0, true);
		});
	};
	// Phones show one round at a time: the one the scorer picked, else the first with a gap.
	var _tnPtsRound = {};
	window.tnPointsPickRound = function(bid, round) { _tnPtsRound[bid] = round; };
	window.tnPointsShowRound = function(bid, round, btn) {
		_tnPtsRound[bid] = round;
		var wrap = btn.closest('.tn-points-wrap');
		wrap.querySelectorAll('.tn-points-rounds button').forEach(function(b) { b.setAttribute('aria-pressed', parseInt(b.dataset.round, 10) === round ? 'true' : 'false'); });
		wrap.querySelectorAll('[data-round]:not(button)').forEach(function(c) { c.classList.toggle('tn-pts-off', parseInt(c.dataset.round, 10) !== round); });
	};
	// Finish bar content: Finalize is the primary action only once every score is in.
	window.tnPointsFinbarHtml = function(bd, bid) {
		var g = window.tnPointsGaps ? window.tnPointsGaps(bd) : { empty: 0 };
		return g.empty > 0
			? '<span class="tn-points-gap"><i class="fas fa-exclamation-circle" aria-hidden="true"></i> ' + g.empty + ' score' + (g.empty === 1 ? '' : 's') + ' still empty' + (g.rounds ? ' (round ' + g.rounds + ')' : '') + '</span>'
				+ '<button type="button" class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnFinalizePointsBracket(' + bid + ')" data-tip="Scoring is not finished yet. Finalizing locks the grid as it is." data-tip-right><i class="fas fa-flag-checkered"></i> Finalize anyway\u2026</button>'
			: '<button type="button" class="tn-btn tn-btn-primary tn-btn-sm" onclick="tnFinalizePointsBracket(' + bid + ')" data-tip="Lock scoring and record the final standings" data-tip-right><i class="fas fa-flag-checkered"></i> Finalize bracket</button>';
	};
	// `card`: the copy on the Brackets tab, without the finish and reopen bars.
	function renderPointsView(container, bd, bracketId, card) {
		var bracket = bd.Bracket || {};
		var pmode   = bracket.PointMode || 'fixed';
		var rounds  = parseInt(bracket.PointRounds || 0, 10) || 0;
		var scaleRaw = String(bracket.PointScale || '');
		var scale   = (pmode === 'fixed' && scaleRaw)
			? scaleRaw.split(',').map(function(s){ return s.trim(); }).filter(Boolean)
			: [];
		var standings = bd.PointStandings || [];
		// A finalized or not-yet-generated (setup) points grid is read-only (the server rejects the save anyway).
		var canEdit = !!(TnConfig.canManage || TnConfig.isBracketRunner || TnConfig.isOrganizerReeve) && bracket.Status !== 'finalized' && (bracket.Status || 'setup') !== 'setup';
		var isActive = (bracket.Status || 'setup') === 'active';

		var wrap = document.createElement('div');
		wrap.className = 'tn-points-wrap';
		wrap.dataset.bid = bracketId;
		wrap.dataset.mode = pmode;
		wrap.dataset.scale = scaleRaw;
		wrap.dataset.rounds = rounds;

		// Ribbon
		var ribbon = document.createElement('div');
		ribbon.className = 'tn-points-ribbon';
		ribbon.innerHTML = window.tnPointsRibbonHtml ? window.tnPointsRibbonHtml(standings) : '';
		wrap.appendChild(ribbon);
		var ptsKey = document.createElement('p');
		ptsKey.className = 'tn-points-key';
		ptsKey.innerHTML = '<strong>Higher score wins.</strong> Each round\u2019s score adds to the fighter\u2019s Total; the highest Total takes 1st.'
			+ (pmode === 'fixed' && scale.length ? ' Tap a score in each round (' + scale.map(escapeHtml).join(', ') + ').' : '');
		wrap.appendChild(ptsKey);

		// A finished points bracket is corrected by reopening it (scores are kept).
		if (!card && (bracket.Status === 'finalized' || bracket.Status === 'complete') && (TnConfig.canManage || TnConfig.isOrganizerReeve)) {
			var reBar = document.createElement('div');
			reBar.className = 'tn-points-finbar';
			reBar.innerHTML = '<span class="tn-muted"><i class="fas fa-lock" aria-hidden="true"></i> Scoring is finalized.</span>'
				+ '<button type="button" class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnReopenBracket(' + bracketId + ')" data-tip="Unlock scoring to correct it. Every score is kept." data-tip-right><i class="fas fa-lock-open"></i> Reopen scoring</button>';
			wrap.appendChild(reBar);
		}
		// Points brackets have no final match, so finishing one is an explicit step.
		if (!card && isActive && (TnConfig.canManage || TnConfig.isOrganizerReeve)) {
			var finBar = document.createElement('div');
			finBar.className = 'tn-points-finbar';
			finBar.innerHTML = window.tnPointsFinbarHtml(bd, bracketId);
			wrap.appendChild(finBar);
		}

		var _val = function(row, r) { var v = row.RoundScores ? row.RoundScores[r - 1] : null; return v == null ? '' : String(v); };
		// The round shown on a phone.
		var shown = _tnPtsRound[bracketId] || 0;
		if (!(shown >= 1 && shown <= rounds)) {
			shown = 0;
			for (var sr = 1; sr <= rounds && !shown; sr++) {
				if (standings.some(function(rw) { return ['withdrawn', 'disqualified'].indexOf(String(rw.Status || '').toLowerCase()) < 0 && _val(rw, sr) === ''; })) shown = sr;
			}
			shown = shown || rounds;
		}
		var _off = function(r) { return r === shown ? '' : ' tn-pts-off'; };

		// Round picker (phones) and Add / Remove round, above the grid so the rounds get its width.
		var tools = document.createElement('div');
		tools.className = 'tn-points-tools';
		var th = '';
		if (rounds > 1) {
			th += '<div class="tn-points-rounds" role="group" aria-label="Round shown">';
			for (var pr = 1; pr <= rounds; pr++) th += '<button type="button" data-round="' + pr + '" aria-pressed="' + (pr === shown) + '" onclick="tnPointsShowRound(' + bracketId + ',' + pr + ',this)"><span class="tn-points-rounds-w">Round </span>' + pr + '</button>';
			th += '</div>';
		}
		if (canEdit && isActive) {
			// The last round can be taken off again while nobody has a score in it.
			var _lastEmpty = rounds > 1 && !standings.some(function(rw) { return _val(rw, rounds) !== ''; });
			th += '<div class="tn-points-roundbtns">'
				+ (_lastEmpty ? '<button type="button" class="tn-btn tn-btn-sm tn-btn-ghost" onclick="tnPointsRemoveRound(' + bracketId + ', this)" data-tip="Round ' + rounds + ' has no scores"><i class="fas fa-minus" aria-hidden="true"></i> Remove round ' + rounds + '</button>' : '')
				+ '<button type="button" class="tn-btn tn-btn-sm tn-btn-outline" onclick="tnPointsAddRound(' + bracketId + ', this)"><i class="fas fa-plus" aria-hidden="true"></i> Add round</button></div>';
		}
		if (th) { tools.innerHTML = th; wrap.appendChild(tools); }

		// Table
		var scroll = document.createElement('div');
		scroll.className = 'tn-points-grid-scroll';
		var table = document.createElement('table');
		table.className = 'tn-points-grid';

		// Header
		var thead = document.createElement('thead');
		var trh = document.createElement('tr');
		trh.innerHTML = '<th class="tn-points-col-player">Player</th>';
		for (var r = 1; r <= rounds; r++) {
			trh.innerHTML += '<th class="tn-points-col-round' + _off(r) + '" data-round="' + r + '">R' + r + '</th>';
		}
		trh.innerHTML += '<th class="tn-points-col-total">Total</th>';
		thead.appendChild(trh);
		table.appendChild(thead);

		// Body
		var tbody = document.createElement('tbody');
		if (standings.length === 0) {
			var tr = document.createElement('tr');
			var colspan = 2 + rounds;
			tr.innerHTML = '<td colspan="' + colspan + '" class="tn-muted" style="text-align:center;padding:16px">No participants yet.</td>';
			tbody.appendChild(tr);
		} else {
			// While scoring runs, rows stay in fighter order so they do not jump under the
			// scorer after each save; the ribbon and Total column still show the ranking.
			// Teams carry no player number (0): they keep the order they were added in.
			var _rowsOrdered = isActive ? standings.slice().sort(function(a, b) { return ((parseInt(a.ParticipantNumber, 10) || 0) - (parseInt(b.ParticipantNumber, 10) || 0)) || ((parseInt(a.ParticipantId, 10) || 0) - (parseInt(b.ParticipantId, 10) || 0)); }) : standings;
			_rowsOrdered.forEach(function(row){
				var inactive = (row.Status !== 'active' && row.Status !== '');
				var _dq = String(row.Status || '').toLowerCase() === 'disqualified';
				// A withdrawn fighter keeps the score earned and scoring stops (as the withdraw dialog says).
				var _wd = String(row.Status || '').toLowerCase() === 'withdrawn';
				var tr = document.createElement('tr');
				tr.dataset.pid = row.ParticipantId;
				if (inactive) tr.className = 'tn-points-row-inactive';

				var _pn = parseInt(row.ParticipantNumber, 10) || 0;
				var html = '<td class="tn-points-col-player">' + (_pn > 0 ? '#' + _pn + ' ' : '') + escapeHtml(row.Alias)
					+ (inactive ? ' <span class="tn-pstatus-pill tn-pstatus-pill-' + escapeHtml(String(row.Status).toLowerCase()) + '">' + (String(row.Status).toLowerCase() === 'withdrawn' ? 'WD' : 'DQ') + '</span>' : '') + '</td>';
				for (var r = 1; r <= rounds; r++) {
					var val = _val(row, r);
					html += '<td class="tn-points-cell' + _off(r) + '" data-pid="' + row.ParticipantId + '" data-round="' + r + '" data-value="' + escapeHtml(val) + '">';
					if (!canEdit || _dq || _wd) {
						html += '<span class="tn-points-readonly"' + ((_dq || _wd) && canEdit ? ' data-tip="' + (_wd ? 'Withdrawn: scoring stopped, the score earned is kept.' : 'Disqualified: scores are locked.') + ' Set the fighter back to Active to score them."' : '') + '>' + (val !== '' ? escapeHtml(val) : '-') + '</span>';
					} else if (pmode === 'fixed') {
						html += '<div class="tn-pips">';
						scale.forEach(function(sv){
							var selected = (val !== '' && parseFloat(val) === parseFloat(sv));
							html += '<button type="button" class="tn-pip' + (selected ? ' tn-pip-selected' : '') + '" data-val="' + escapeHtml(sv) + '" aria-pressed="' + selected + '" aria-label="' + escapeHtml(row.Alias) + ', round ' + r + ': ' + escapeHtml(sv) + ' points">' + escapeHtml(sv) + '</button>';
						});
						html += '</div>';
					} else {
						html += '<input type="text" class="tn-points-input" inputmode="decimal" maxlength="10" value="' + escapeHtml(val) + '" aria-label="Round ' + r + ' score for ' + escapeHtml(row.Alias) + '">';
					}
					html += '<span class="tn-points-status" aria-hidden="true"></span></td>';
				}
				html += '<td class="tn-points-col-total">' + escapeHtml(row.Total || '0.00') + '</td>';
				tr.innerHTML = html;
				tbody.appendChild(tr);
			});
		}
		table.appendChild(tbody);
		scroll.appendChild(table);
		wrap.appendChild(scroll);

		container.appendChild(wrap);
		// Bring the first round still missing scores into view (wide grids scroll).
		requestAnimationFrame(function() {
			if (scroll.scrollWidth <= scroll.clientWidth + 4) return;
			var open = null;
			for (var rr = 1; rr <= rounds && !open; rr++) {
				var cells = table.querySelectorAll('td.tn-points-cell[data-round="' + rr + '"]');
				for (var ci = 0; ci < cells.length; ci++) { if (!cells[ci].getAttribute('data-value')) { open = cells[ci]; break; } }
			}
			if (!open) return;
			var stickyL = (table.querySelector('td.tn-points-col-player, th.tn-points-col-player') || {}).offsetWidth || 0;
			scroll.scrollLeft = Math.max(0, open.offsetLeft - stickyL - 8);
		});
	}

	function escapeHtml(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){
			return ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' })[c];
		});
	}

	// ── Elimination tree renderer ──
	function renderElimTree(container, matches, pMap, method, bracketId) {
		// Fixed scroll viewport; the inner wrap is what we zoom so more bouts fit.
		var viewport = document.createElement('div');
		viewport.className = 'tn-bv-viewport';
		container.appendChild(viewport);
		var wrap = document.createElement('div');
		wrap.className = 'tn-bv-wrap';
		viewport.appendChild(wrap);

		// Zoom controls — persisted per bracket so collab re-renders don't reset it.
		// Opens at 100% unless the reeve zoomed this bracket themselves this session
		// (only the +/- buttons write the key; a render never does).
		var _zoomKey = 'tnZoomUser_' + (bracketId || 0);
		var zoomLevel = 100;
		try { var _zSaved = parseInt(sessionStorage.getItem(_zoomKey), 10); if (_zSaved >= 50 && _zSaved <= 150) zoomLevel = _zSaved; } catch (e) {}
		var zoomWrap = document.createElement('div');
		zoomWrap.className = 'tn-bv-zoom-controls';
		var zoomOut = document.createElement('button');
		zoomOut.className = 'tn-bv-zoom-btn'; zoomOut.innerHTML = '&minus;'; zoomOut.setAttribute('data-tip', 'Zoom out');
		var zoomIn = document.createElement('button');
		zoomIn.className = 'tn-bv-zoom-btn'; zoomIn.innerHTML = '&plus;'; zoomIn.setAttribute('data-tip', 'Zoom in');
		var zoomReset = document.createElement('button');
		zoomReset.className = 'tn-bv-zoom-btn'; zoomReset.innerHTML = '<i class="fas fa-compress-arrows-alt" style="font-size:12px"></i>'; zoomReset.setAttribute('data-tip', 'Reset zoom');
		var zoomLabel = document.createElement('span');
		zoomLabel.className = 'tn-bv-zoom-level'; zoomLabel.textContent = '100%';
		function applyZoom() {
			zoomLabel.textContent = zoomLevel + '%';
			// CSS zoom shrinks the content's layout box, so the fixed viewport shows
			// more of the bracket (transform:scale only shrinks visually, not layout).
			wrap.style.zoom = (zoomLevel / 100);
			zoomWrap.classList.toggle('tn-zoom-small', zoomLevel < 100);
		}
		function saveZoom() { try { if (zoomLevel === 100) sessionStorage.removeItem(_zoomKey); else sessionStorage.setItem(_zoomKey, String(zoomLevel)); } catch (e) {} }
		zoomOut.onclick = function() { zoomLevel = Math.max(50, zoomLevel - 10); applyZoom(); saveZoom(); };
		zoomIn.onclick = function() { zoomLevel = Math.min(150, zoomLevel + 10); applyZoom(); saveZoom(); };
		zoomReset.onclick = function() { zoomLevel = 100; applyZoom(); saveZoom(); };
		zoomOut.setAttribute('aria-label', 'Zoom out'); zoomIn.setAttribute('aria-label', 'Zoom in'); zoomReset.setAttribute('aria-label', 'Back to 100%');
		zoomReset.setAttribute('data-tip', 'Back to 100%');
		zoomWrap.appendChild(zoomOut);
		zoomWrap.appendChild(zoomLabel);
		zoomWrap.appendChild(zoomIn);
		zoomWrap.appendChild(zoomReset);
		container.insertBefore(zoomWrap, viewport);
		applyZoom();   // restore persisted zoom on (re-)render

		// Separate sections: winners, losers, grand-final
		var sections = [
			{ key:'winners',     label:'Winners Bracket' },
			{ key:'losers',      label:'Second Chance Bracket' },
			{ key:'grand-final', label:'Grand Final' },
			
		];

		var hasSections = matches.some(function(m) { return m.BracketSide && m.BracketSide !== 'winners' && m.BracketSide !== 'tiebreaker-3rd'; });

		if (!hasSections) {
			// Single section
			renderSection(wrap, matches, pMap, null);
		} else {
			sections.forEach(function(s) {
				var sMatches = matches.filter(function(m) { var side = m.BracketSide || 'winners'; return side === s.key || (s.key === 'winners' && side === 'tiebreaker-3rd'); });
				if (!sMatches.length) return;
				var iconMap = {'winners':'fa-trophy','losers':'fa-shield-alt','grand-final':'fa-star','tiebreaker-3rd':'fa-medal'};
				var lbl = document.createElement('div');
				lbl.className = 'tn-bv-section-hdr ' + s.key;
				lbl.innerHTML = '<i class="fas ' + (iconMap[s.key] || 'fa-circle') + '"></i> ' + s.label;
				wrap.appendChild(lbl);
				if (s.key === 'losers') {
					var losersDiv = document.createElement('div');
					losersDiv.className = 'tn-bv-losers-compact';
					wrap.appendChild(losersDiv);
					renderSection(losersDiv, sMatches, pMap, s.key);
				} else {
					renderSection(wrap, sMatches, pMap, s.key);
				}
			});
		}

		// Champion / podium callout when bracket is complete/finalized. Places come from
		// the server standings (GetStandings), the same rows every other surface uses.
		var bd0 = TnConfig.bracketData[bracketId];
		var bracketSt = bd0 && bd0.Bracket ? (bd0.Bracket.Status || '') : '';
		if (bracketSt === 'complete' || bracketSt === 'finalized') {
			var _srvE = window.tnServerStandings(bracketId);
			var _plE = _srvE ? window.tnPlacedRows(_srvE) : [];
			var _champsE = _plE.filter(function(r) { return parseInt(r.Rank, 10) === 1; });
			if (_champsE.length) {
				var _nm = function(r) { var pp = pMap[r.ParticipantId] || null; return (pp && (pp.Alias || pp.Persona)) || r.Alias || '?'; };
				var champ = pMap[_champsE[0].ParticipantId] || null;
				var championBanner = document.createElement('div');
				championBanner.className = 'tn-bv-champion-banner';
				var crownIcon = document.createElement('div');
				crownIcon.className = 'tn-bv-champion-crown';
				crownIcon.innerHTML = '<i class="fas fa-trophy" style="color:#744210;font-size:28px"></i>';
				championBanner.appendChild(crownIcon);
				var champInfo = document.createElement('div');
				champInfo.className = 'tn-bv-champion-info';
				champInfo.innerHTML = '<div class="tn-bv-champion-label">' + (_champsE.length > 1 ? 'Joint Champions' : 'Champion') + '</div>'
					+ '<div class="tn-bv-champion-name">' + tnEscHtml(_champsE.map(_nm).join(', ')) + '</div>'
					+ (_champsE.length === 1 && champ && !champ.IsTeam && champ.ParkName ? '<div class="tn-bv-champion-park">' + tnEscHtml(champ.ParkName) + '</div>' : '');
				championBanner.appendChild(champInfo);
				var podium = document.createElement('div');
				podium.className = 'tn-bv-podium';
				var podiumHtml = '';
				var _rankN = {};
				_plE.forEach(function(r) { var k = parseInt(r.Rank, 10); _rankN[k] = (_rankN[k] || 0) + 1; });
				_plE.forEach(function(r) {
					var k = parseInt(r.Rank, 10);
					if (k > 4) return;
					var cls = ['', '1st', '2nd', '3rd', '4th'][k];
					podiumHtml += '<div class="tn-bv-podium-card tn-bv-podium-' + cls + '"><span class="tn-bv-podium-num">' + (_rankN[k] > 1 ? 'T-' : '') + tnOrdinal(k) + '</span> ' + tnEscHtml(_nm(r)) + '</div>';
				});
				podium.innerHTML = podiumHtml;
				championBanner.appendChild(podium);
				wrap.insertBefore(championBanner, wrap.firstChild);
			}
		}

		// ── Grand Final confirmation match banner + inline buttons ────────────
		// Show when: double-elim, GF round-1 decided with '2-wins' (LB winner won),
		// no confirmation match yet, and organizer hasn't already waived it.
		if (method === 'double' && TnConfig.canManage) {
			var bd = TnConfig.bracketData[bracketId];
			var bracketStatus = bd && bd.Bracket ? bd.Bracket.Status : '';
			var gfMatches = matches.filter(function(m) { return m.BracketSide === 'grand-final'; });
			var gfR1 = gfMatches.filter(function(m) { return parseInt(m.Round) === 1; });
			var gfR2 = gfMatches.filter(function(m) { return parseInt(m.Round) > 1; });
			var gfResetUnresolved = gfR2.filter(function(m) { return !m.Result || m.Result === ''; });
			if (gfR1.length === 1 && gfR1[0].Result === '2-wins' && bracketStatus !== 'finalized' && gfResetUnresolved.length >= 1) {
				// #3: GF2 now auto-creates, so an unresolved Grand-Final reset match
				// already exists. Offer to play it out (existing bracket entry) OR waive
				// the rematch and finalize on the GF1 result (WaiveReset=1 per contract).
				var tid = TnConfig.tournamentId;
				var _gfRefresh = function() {
					var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bracketId) : 0;
					Promise.all([
						fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/matches').then(function(r) { return r.json(); }),
						fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r) { return r.json(); })
					]).then(function(results) {
						var mData = results[0], bData = results[1];
						var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bracketId, _rt); // a newer fetch of this bracket writes + paints
						if (_rtCur && mData.status === 0 && TnConfig.bracketData[bracketId]) TnConfig.bracketData[bracketId].Matches = mData.matches;
						if (_rtCur && bData.status === 0 && bData.brackets && TnConfig.bracketData[bracketId]) {
							var br = bData.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bracketId); });
							if (br) TnConfig.bracketData[bracketId].Bracket = br;
						}
						if (_rtCur) tnRenderBracketViz(bracketId);
						// Brackets-tab card (status, results table) + stats + standings.
						if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bracketId);
					}).catch(function(err) { console.warn('[tn] refresh failed', err); window.tnToast('Saved, but the page could not refresh. It updates when the server answers.', 6000); window.tnResync(); });
				};
				// Waiving finalizes on the GF1 result, so the GF1 WINNER (the Second-Chance
				// bracket champion, who took game 1) is crowned — NOT the winners-bracket
				// champion who lost GF1. Name the actual winner so the reeve isn't misled.
				var _winId = (gfR1[0].Result === '2-wins') ? parseInt(gfR1[0].Participant2Id) : parseInt(gfR1[0].Participant1Id);
				var _win = pMap[_winId] || null;
				var _winName = _win ? (_win.Alias || _win.Persona || 'the Second Chance champion') : 'the Second Chance champion';
				var doWaiveReset = function() {
					var fd = new FormData();
					fd.append('BracketId', bracketId);
					fd.append('WaiveReset', '1');
					if (window.tnTagAction) window.tnTagAction(fd);
					fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/completebracket', { method:'POST', body:fd })
						.then(function(r) { return r.json(); })
						.then(function(d) {
							if (d.status === 0) { _gfRefresh(); }
							else { window.tnToast('Error: ' + (d.error || 'Unknown error')); }
						}).catch(function(err) { window.tnLost('the bracket may or may not have been finished', { bids: bracketId }); });
				};
				var rbanner = document.createElement('div');
				rbanner.className = 'tn-gf-confirm-banner';
				rbanner.innerHTML =
					'<div class="tn-gf-confirm-text"><i class="fas fa-exclamation-circle"></i> The Second Chance winner took the Grand Final — a reset match will decide the champion. Play it out, or waive the rematch.</div>' +
					'<div class="tn-gf-confirm-btns">' +
						'<button class="tn-gf-confirm-yes"><i class="fas fa-play-circle"></i> Play reset match</button>' +
						'<button class="tn-gf-confirm-no"><i class="fas fa-flag-checkered"></i> Waive rematch — declare ' + tnEscHtml(_winName) + ' the winner</button>' +
					'</div>';
				wrap.insertBefore(rbanner, wrap.firstChild);
				rbanner.querySelector('.tn-gf-confirm-yes').onclick = function() {
					if (rbanner.parentNode) rbanner.parentNode.removeChild(rbanner);
					var gfCard = wrap.querySelector('[data-matchid="' + gfResetUnresolved[0].MatchId + '"]');
					// Scroll after the banner-removal layout shift settles, not in the same frame.
					if (gfCard && gfCard.scrollIntoView) requestAnimationFrame(function() { gfCard.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'nearest' }); });
				};
				// Waiving ends the event on one tap: confirm in the page first (no native dialog).
				rbanner.querySelector('.tn-gf-confirm-no').onclick = function() {
					tnConfirm({
						title: 'Waive the reset match?',
						body: '<p style="margin:0">The bracket finishes on the Grand Final result: <strong>' + tnEscHtml(_winName) + '</strong> is the champion and the reset match is removed. You can reopen the bracket later (More &gt; Reopen bracket) and play the reset after all.</p>',
						confirmLabel: 'Waive and finish',
						danger: true,
						onConfirm: doWaiveReset
					});
				};
			} else if (gfR1.length === 1 && gfR1[0].Result === '2-wins' && gfR2.length === 0 && bracketStatus !== 'finalized') {
				var tid = TnConfig.tournamentId;

				var doConfirmYes = function() {
					var fd = new FormData();
					fd.append('BracketId', bracketId);
					fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/confirmationmatch', { method:'POST', body:fd })
						.then(function(r) { return r.json(); })
						.then(function(d) {
							if (d.status === 0) {
								var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bracketId) : 0;
								Promise.all([
									fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/matches').then(function(r) { return r.json(); }),
									fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r) { return r.json(); }),
								]).then(function(results) {
									var mData = results[0], bData = results[1];
									var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bracketId, _rt); // a newer fetch of this bracket writes + paints
									if (_rtCur && mData.status === 0 && TnConfig.bracketData[bracketId]) TnConfig.bracketData[bracketId].Matches = mData.matches;
									if (_rtCur && bData.status === 0 && bData.brackets && TnConfig.bracketData[bracketId]) {
										var br = bData.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bracketId); });
										if (br) TnConfig.bracketData[bracketId].Bracket = br;
									}
									if (_rtCur) tnRenderBracketViz(bracketId);
									if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bracketId);
								}).catch(function(err) { console.warn('[tn] refresh failed', err); window.tnToast('Saved, but the page could not refresh. It updates when the server answers.', 6000); window.tnResync(); });
							} else {
								window.tnToast('Error: ' + (d.error || 'Unknown error'));
							}
						}).catch(function(err) { window.tnLost('the confirmation match may or may not have been created', { bids: bracketId }); });
				};

				var doConfirmNo = function() {
					var fd = new FormData();
					fd.append('BracketId', bracketId);
					if (window.tnTagAction) window.tnTagAction(fd);
					fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/completebracket', { method:'POST', body:fd })
						.then(function(r) { return r.json(); })
						.then(function(d) {
							if (d.status === 0) {
								// The server finalized the bracket; refetch so the Run view, the
								// Brackets-tab card, stats and standings all show the real status.
								tnRefreshAndRender(bracketId);
							} else {
								window.tnToast('Error: ' + (d.error || 'Unknown error'));
							}
						}).catch(function(err) { window.tnLost('the bracket may or may not have been finished', { bids: bracketId }); });
				};

				// Yellow banner above the bracket
				var banner = document.createElement('div');
				banner.className = 'tn-gf-confirm-banner';
				banner.innerHTML =
					'<div class="tn-gf-confirm-text"><i class="fas fa-exclamation-circle"></i> The Second Chance winner claimed the Grand Final — the champion may need to lose twice. Is a confirmation match required?</div>' +
					'<div class="tn-gf-confirm-btns">' +
						'<button class="tn-gf-confirm-yes"><i class="fas fa-check-circle"></i> Confirmation Match</button>' +
						'<button class="tn-gf-confirm-no"><i class="fas fa-flag-checkered"></i> No, finish bracket</button>' +
					'</div>';
				wrap.insertBefore(banner, wrap.firstChild);
				// "No, finish bracket" ends the event on one tap: confirm in the page first.
				var askConfirmNo = function() {
					tnConfirm({
						title: 'Finish without a confirmation match?',
						body: '<p style="margin:0">The bracket finishes on the Grand Final result. You can reopen it later (More &gt; Reopen bracket) to add the confirmation match after all.</p>',
						confirmLabel: 'Finish bracket',
						onConfirm: doConfirmNo
					});
				};
				banner.querySelector('.tn-gf-confirm-yes').onclick = doConfirmYes;
				banner.querySelector('.tn-gf-confirm-no').onclick = askConfirmNo;

				// Inline stacked buttons to the right of the GF match card
				var gfBox = wrap.querySelector('[data-matchid="' + gfR1[0].MatchId + '"]');
				if (gfBox && gfBox.parentElement) {
					var btnCol = document.createElement('div');
					btnCol.className = 'tn-gf-inline-btns';
					btnCol.innerHTML =
						'<button class="tn-gf-confirm-yes"><i class="fas fa-check-circle"></i> Confirmation Match</button>' +
						'<button class="tn-gf-confirm-no"><i class="fas fa-flag-checkered"></i> No, finish bracket</button>';
					gfBox.parentElement.appendChild(btnCol);
					btnCol.querySelector('.tn-gf-confirm-yes').onclick = doConfirmYes;
					btnCol.querySelector('.tn-gf-confirm-no').onclick = askConfirmNo;
				}
			}
		}

		// ── Single-elim 3rd place tiebreaker banner ─────────────────────────────
		// Show as soon as the finals pairing is set (both semifinals resolved) so the
		// organizer can bracket out the 3rd/4th fight while the finals are still pending.
		// The "No, finish bracket" (waive) button only appears once the bracket is
		// actually complete; requires ≥2 rounds (semis exist), no tiebreaker-3rd match
		// yet, and bracket not finalized.
		if (method === 'single' && TnConfig.canManage) {
			var bd2 = TnConfig.bracketData[bracketId];
			var bracketStatus2 = bd2 && bd2.Bracket ? bd2.Bracket.Status : '';
			var hasTiebreaker = matches.some(function(m) { return m.BracketSide === 'tiebreaker-3rd'; });
			var maxWRRound = 0;
			matches.forEach(function(m) {
				if ((m.BracketSide || 'winners') === 'winners') maxWRRound = Math.max(maxWRRound, parseInt(m.Round) || 0);
			});
			var finalsReady = matches.some(function(m) {
				return (m.BracketSide || 'winners') === 'winners' && (parseInt(m.Round) || 0) === maxWRRound
					&& parseInt(m.Participant1Id) > 0 && parseInt(m.Participant2Id) > 0;
			});
			// Complete, or reopened with nothing left to fight: either way it can be finished here.
			var bracketDone = (bracketStatus2 === 'complete') || (bracketStatus2 === 'active' && window.tnNothingToFight(matches));
			// A 3rd-place tie needs two semifinal losers: a semifinal decided by a bye has none.
			var realSemis = matches.filter(function(m) {
				return (m.BracketSide || 'winners') === 'winners' && (parseInt(m.Round) || 0) === maxWRRound - 1
					&& parseInt(m.Participant1Id) > 0 && parseInt(m.Participant2Id) > 0;
			}).length;
			if ((bracketDone || finalsReady) && bracketStatus2 !== 'finalized' && !hasTiebreaker && maxWRRound >= 2 && realSemis >= 2) {
				var tid2 = TnConfig.tournamentId;

				var doTiebreakerYes = function() {
					var fd = new FormData();
					fd.append('BracketId', bracketId);
					if (window.tnTagAction) window.tnTagAction(fd);
					fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid2 + '/tiebreakerfor3rd', { method:'POST', body:fd })
						.then(function(r) { return r.json(); })
						.then(function(d) {
							if (d.status === 0) {
								var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bracketId) : 0;
								Promise.all([
									fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/matches').then(function(r) { return r.json(); }),
									fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid2 + '/brackets').then(function(r) { return r.json(); }),
								]).then(function(results) {
									var mData = results[0], bData = results[1];
									var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bracketId, _rt); // a newer fetch of this bracket writes + paints
									if (_rtCur && mData.status === 0 && TnConfig.bracketData[bracketId]) TnConfig.bracketData[bracketId].Matches = mData.matches;
									if (_rtCur && bData.status === 0 && bData.brackets && TnConfig.bracketData[bracketId]) {
										var br = bData.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bracketId); });
										if (br) TnConfig.bracketData[bracketId].Bracket = br;
									}
									if (_rtCur) tnRenderBracketViz(bracketId);
									if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bracketId);
								}).catch(function(err) { console.warn('[tn] refresh failed', err); window.tnToast('Saved, but the page could not refresh. It updates when the server answers.', 6000); window.tnResync(); });
							} else {
								window.tnToast(d.error || 'Could not create the 3rd place match.');
								tnRefreshAndRender(bracketId);
							}
							}).catch(function(err) { window.tnLost('the 3rd place match may or may not have been created', { bids: bracketId }); });
							};

							var doTiebreakerNo = function() {
					var fd = new FormData();
					fd.append('BracketId', bracketId);
					if (window.tnTagAction) window.tnTagAction(fd);
					fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid2 + '/completebracket', { method:'POST', body:fd })
						.then(function(r) { return r.json(); })
						.then(function(d) {
							if (d.status === 0) {
								// The server finalized the bracket; refetch so the Run view, the
								// Brackets-tab card, stats and standings all show the real status.
								tnRefreshAndRender(bracketId);
							} else {
								window.tnToast('Error: ' + (d.error || 'Unknown error'));
							}
						}).catch(function(err) { window.tnLost('the bracket may or may not have been finished', { bids: bracketId }); });
				};

				// Yellow banner above the bracket
				var tbBanner = document.createElement('div');
				tbBanner.className = 'tn-gf-confirm-banner';
				var tbText = bracketDone
					? (bracketStatus2 === 'complete' ? 'The bracket is complete' : 'Nothing is left to fight') + ' — the two semifinal runners-up are tied for 3rd place. Is a tiebreaker match needed?'
					: 'The finals are set — the two semifinal runners-up are tied for 3rd place. Bracket out a 3rd/4th place match?';
				tbBanner.innerHTML =
					'<div class="tn-gf-confirm-text"><i class="fas fa-medal"></i> ' + tbText + '</div>' +
					'<div class="tn-gf-confirm-btns">' +
						'<button class="tn-gf-confirm-yes"><i class="fas fa-check-circle"></i> Tiebreaker for 3rd</button>' +
						(bracketDone ? '<button class="tn-gf-confirm-no"><i class="fas fa-flag-checkered"></i> No, finish bracket</button>' : '') +
					'</div>';
				wrap.insertBefore(tbBanner, wrap.firstChild);
				tbBanner.querySelector('.tn-gf-confirm-yes').onclick = doTiebreakerYes;
				var tbNoBtn = tbBanner.querySelector('.tn-gf-confirm-no');
				if (tbNoBtn) tbNoBtn.onclick = doTiebreakerNo;
			}
		}
	}

	function tnDrawBracketConnectors(tree, rounds, maxRound) {
		if (maxRound < 2) return;
		function draw() {
			var _old = tree.querySelector(':scope > svg.tn-bv-connectors');
			if (_old && _old.parentNode) _old.parentNode.removeChild(_old);
			var treeRect = tree.getBoundingClientRect();
			if (!treeRect.width) return;

			var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
			svg.style.cssText = 'position:absolute;top:0;left:0;width:100%;height:100%;pointer-events:none;overflow:visible;z-index:0';
			svg.classList.add('tn-bv-connectors');
			// Rects are in screen px but the SVG sits inside the zoomed wrap; a
			// viewBox in screen px keeps the lines on the boxes at any zoom level.
			svg.setAttribute('viewBox', '0 0 ' + treeRect.width + ' ' + treeRect.height);
			svg.setAttribute('preserveAspectRatio', 'none');

			// One-pass index of matchId → element to avoid O(matches) attribute-selector queries per pair
			var matchBoxByMid = {};
			tree.querySelectorAll('[data-matchid]').forEach(function(el) { matchBoxByMid[el.getAttribute('data-matchid')] = el; });

			// PASS 1 — gather all pairs and read every getBoundingClientRect
			// up front so the path-building pass triggers zero forced reflows.
			var pairs = [];
			// Pair each match with the one its winner feeds, by match number (the
			// server's routing), not by screen order. Second Chance odd rounds feed
			// the same-numbered match one round on (1:1, where pairing by position
			// drew crossing lines); every other round feeds match ceil(n/2).
			for (var r = 1; r < maxRound; r++) {
				var _notTb = function(m) { return m.BracketSide !== 'tiebreaker-3rd'; };
				var srcRound = (rounds[r] || []).filter(_notTb).sort(function(a,b){ return (parseInt(a.Match,10)||a.Order||0)-(parseInt(b.Match,10)||b.Order||0); });
				var dstRound = (rounds[r+1] || []).filter(_notTb);
				if (!srcRound.length || !dstRound.length) continue;
				var oneToOne = (srcRound[0].BracketSide === 'losers' && r % 2 === 1) || dstRound.length === srcRound.length;
				var dstByNum = {};
				dstRound.forEach(function(dm, di) { dstByNum[parseInt(dm.Match, 10) || (di + 1)] = dm; });
				var groups = {}, order = [];
				srcRound.forEach(function(sm, si) {
					var n = parseInt(sm.Match, 10) || (si + 1);
					var dn = oneToOne ? n : Math.ceil(n / 2);
					if (!dstByNum[dn]) return;
					if (!groups[dn]) { groups[dn] = []; order.push(dn); }
					groups[dn].push(sm);
				});
				order.forEach(function(dn) {
					var g = groups[dn], m1 = g[0], m2 = g[1] || null, mDst = dstByNum[dn];
					var box1 = matchBoxByMid[m1.MatchId], box2 = m2 ? matchBoxByMid[m2.MatchId] : null, boxDst = matchBoxByMid[mDst.MatchId];
					if (!box1 || !boxDst) return;
					var _r1 = box1.getBoundingClientRect(), _rD = boxDst.getBoundingClientRect();
					var _r2 = box2 ? box2.getBoundingClientRect() : null;
					// A collapsed (Fit) round has zero-size boxes: draw no arm from it.
					if (!_r1.width || !_rD.width) return;
					if (_r2 && !_r2.width) _r2 = null;
					pairs.push({ m1: m1, m2: _r2 ? m2 : null, mDst: mDst, r1: _r1, r2: _r2, rDst: _rD });
				});
			}

			// Orthogonal connector arm: horizontal stub from (fx,fy) to column x=cx,
			// a rounded corner, then a straight vertical to y=ty. Reads as a clean
			// bracket line at any vertical span (curvy beziers looked like glitches
			// on the long later-round arms).
			function elbow(fx, fy, cx, ty) {
				var dx = cx - fx, dy = ty - fy;
				if (Math.abs(dy) < 0.5) return 'M' + fx + ',' + fy + ' L' + cx + ',' + ty;
				var r = Math.min(8, Math.abs(dx), Math.abs(dy));
				var hs = dx >= 0 ? 1 : -1, vs = dy >= 0 ? 1 : -1;
				return 'M' + fx + ',' + fy + ' L' + (cx - hs*r) + ',' + fy +
				       ' Q' + cx + ',' + fy + ' ' + cx + ',' + (fy + vs*r) + ' L' + cx + ',' + ty;
			}

			// PASS 2 — build SVG paths from the cached rects (no layout reads)
			pairs.forEach(function(pr) {
					var m1   = pr.m1;
					var m2   = pr.m2;
					var r1   = pr.r1;
					var rDst = pr.rDst;
					var box2 = pr.r2;
					var x1   = r1.right   - treeRect.left;
					var y1   = r1.top     - treeRect.top  + r1.height / 2;
					var xDst = rDst.left  - treeRect.left;
					var yDst = rDst.top   - treeRect.top  + rDst.height / 2;
					var xMid = (x1 + xDst) / 2;

					var m1Resolved = m1.Result && m1.Result !== '';
					var m2Resolved = m2 && m2.Result && m2.Result !== '';

					if (box2) {
						var r2 = box2;
						var x2 = r2.right - treeRect.left;
						var y2 = r2.top - treeRect.top + r2.height / 2;
						var yMid = (y1 + y2) / 2;

						var color1 = m1Resolved ? '#48bb78' : '#cbd5e0';
						var p1 = document.createElementNS('http://www.w3.org/2000/svg', 'path');
						p1.setAttribute('d', elbow(x1, y1, xMid, yMid));
						p1.setAttribute('stroke', color1); p1.setAttribute('stroke-width', m1Resolved ? '2.5' : '1.5');
						p1.setAttribute('fill', 'none'); p1.setAttribute('stroke-linecap', 'round');
						svg.appendChild(p1);

						var color2 = m2Resolved ? '#48bb78' : '#cbd5e0';
						var p2 = document.createElementNS('http://www.w3.org/2000/svg', 'path');
						p2.setAttribute('d', elbow(x2, y2, xMid, yMid));
						p2.setAttribute('stroke', color2); p2.setAttribute('stroke-width', m2Resolved ? '2.5' : '1.5');
						p2.setAttribute('fill', 'none'); p2.setAttribute('stroke-linecap', 'round');
						svg.appendChild(p2);

						var colorC = (m1Resolved && m2Resolved) ? '#48bb78' : '#cbd5e0';
						var pC = document.createElementNS('http://www.w3.org/2000/svg', 'path');
						pC.setAttribute('d', 'M'+xMid+','+yMid+' L'+xDst+','+yDst);
						pC.setAttribute('stroke', colorC); pC.setAttribute('stroke-width', (m1Resolved && m2Resolved) ? '2.5' : '1.5');
						pC.setAttribute('fill', 'none'); pC.setAttribute('stroke-linecap', 'round');
						svg.appendChild(pC);
					} else {
						var colorS = m1Resolved ? '#48bb78' : '#cbd5e0';
						var pS = document.createElementNS('http://www.w3.org/2000/svg', 'path');
						pS.setAttribute('d', elbow(x1, y1, xMid, yDst) + ' L'+xDst+','+yDst);
						pS.setAttribute('stroke', colorS); pS.setAttribute('stroke-width', m1Resolved ? '2.5' : '1.5');
						pS.setAttribute('fill', 'none'); pS.setAttribute('stroke-linecap', 'round');
						svg.appendChild(pS);
					}
			});
			tree.insertBefore(svg, tree.firstChild);
		}
		requestAnimationFrame(draw);
		// Reactive connectors: a one-shot draw goes stale the moment the layout
		// reflows (window/container resize, sidebar, zoom reflow, late font load),
		// which is the classic 'connectors drift' bug. Bind the redraw to the live
		// layout via ResizeObserver so the SVG link layer always tracks the boxes.
		if (window.ResizeObserver) {
			if (tree._tnConnObs) tree._tnConnObs.disconnect();
			var _pending = false;
			tree._tnConnObs = new ResizeObserver(function() {
				if (_pending) return; _pending = true;
				requestAnimationFrame(function() { _pending = false; draw(); });
			});
			tree._tnConnObs.observe(tree);
			var _vp = tree.closest('.tn-bv-viewport');
			if (_vp) tree._tnConnObs.observe(_vp);
		}
	}
	// Why a recorded match cannot be reset right now ('' = it can): the server's
	// ResetBlock (GetMatches), the same check ResetMatch makes first, so the button
	// and the server can never disagree. No client re-derivation.
	function matchResetBlock(m) {
		return (m && m.ResetBlock) ? String(m.ResetBlock) : '';
	}
	function isMatchResettable(m) { return matchResetBlock(m) === ''; }
	// What else a reset takes with it (server ResetAlso, e.g. "also removes the 3rd
	// place match"), named on the second click so it is not a surprise.
	function matchResetExtra(m) {
		return (m && m.ResetAlso) ? String(m.ResetAlso) : '';
	}
	window.tnMatchResetExtra = matchResetExtra;
	// #35: expose the resettability test so the shared "undo" result toast (defined
	// near tnToast, outside this IIFE) can decide whether to offer an Undo affordance.
	window.tnIsMatchResettable = function(m) { return window.tnMatchResetBlock(m) === ''; };
	// Reason a recorded match cannot be reset ('' = it can), including byes, void rows
	// and automatic results (server ResetBlock).
	window.tnMatchResetBlock = function(m) {
		if (!m) return 'Match not found.';
		if (m.ResetBlock) return String(m.ResetBlock);
		if (!((parseInt(m.Participant1Id) || 0) > 0 && (parseInt(m.Participant2Id) || 0) > 0)) return 'A bye has nothing to reset.';
		return '';
	};

	// Should the 'Play-In' first-round option be offered for this bracket?
	// True only for single/double elim where the field is not a power of two AND
	// contested round-1 matches (N - P/2) are fewer than half the round-1 slots
	// (P/4) -- i.e. byes outnumber real matches at least 2:1. See spec table.
	// Attached to window so the edit-bracket modal code (a separate IIFE) can call it.
	window.tnShouldOfferPlayIn = function(method, n) {
		n = parseInt(n) || 0;
		if (method !== 'single' && method !== 'double') return false;
		if (n < 3) return false;
		var P = 1; while (P < n) P *= 2;          // next power of two >= n
		if (P === n) return false;                 // power of two -> no byes
		var contested = n - P / 2;
		return contested < P / 4;
	};

	function renderSection(wrap, matches, pMap, side) {
		// Group by round
		var rounds = {};
		var maxRound = 0;
		matches.forEach(function(m) {
			var r = parseInt(m.Round) || 1;
			if (!rounds[r]) rounds[r] = [];
			rounds[r].push(m);
			if (r > maxRound) maxRound = r;
		});

		// Play-in presentation: only for single/double-elim winners side, when the
		// bracket's FirstRoundMode is 'play-in' AND round 1 actually has bye matches.
		var _playIn = false;
		(function(){
			if (side !== null && side !== 'winners') return;
			var bid = matches.length ? matches[0].BracketId : null;
			var bd = (TnConfig.bracketData || {})[bid];
			if (!bd || !bd.Bracket) return;
			var method = bd.Bracket.Method;
			if (method !== 'single' && method !== 'double') return;
			if (bd.Bracket.FirstRoundMode !== 'play-in') return;
			var r1 = (rounds[1] || []);
			var hasBye = r1.some(function(m){
				var a = parseInt(m.Participant1Id) || 0, b = parseInt(m.Participant2Id) || 0;
				return (!a && b) || (a && !b);
			});
			_playIn = hasBye;
		})();

		var tree = document.createElement('div');
		tree.className = 'tn-bv-tree';

		for (var r = 1; r <= maxRound; r++) {
			var rMatches = (rounds[r] || []).sort(function(a,b) { return (a.Order||0)-(b.Order||0); });
			if (rMatches.length === 0) continue; // Skip empty rounds (e.g. tiebreaker-3rd has only one round)
			var col = document.createElement('div');
			col.className = 'tn-bv-round';
			var lbl = document.createElement('div');
			lbl.className = 'tn-bv-round-label';
			if (_playIn && r === 1) {
				lbl.textContent = 'Play-In';
			} else if (side === 'grand-final') {
				lbl.textContent = r > 1 ? 'Grand Final rematch' : 'Grand Final';
			} else if (side === 'losers') {
				// Section header already says Second Chance Bracket.
				lbl.textContent = r === maxRound ? 'Final' : 'Round ' + r;
			} else if (r === maxRound) {
				lbl.textContent = 'Final';
			} else if (r === maxRound - 1) {
				lbl.textContent = 'Semifinal';
			} else if (r === maxRound - 2) {
				lbl.textContent = 'Quarterfinal';
			} else {
				lbl.textContent = 'Round ' + r;
			}
			col.appendChild(lbl);

			var body = document.createElement('div');
			body.className = 'tn-bv-round-body';
			rMatches.forEach(function(m) {
				if (_playIn && r === 1) {
					var a = parseInt(m.Participant1Id) || 0, b = parseInt(m.Participant2Id) || 0;
					if ((!a && b) || (a && !b)) {
						// Bye match: render an invisible spacer that preserves the slot
						// position (and thus connector alignment) without drawing a box
						// or a connector line (no data-matchid -> connector skips it).
						var sp = buildMatchBox(m, pMap, matches);
						sp.removeAttribute('data-matchid');
						sp.style.visibility = 'hidden';
						sp.style.pointerEvents = 'none';
						sp.setAttribute('aria-hidden', 'true');
						body.appendChild(sp);
						return;
					}
				}
				body.appendChild(buildMatchBox(m, pMap, matches));
			});
			col.appendChild(body);
			tree.appendChild(col);
		}
		wrap.appendChild(tree);
		tnDrawBracketConnectors(tree, rounds, maxRound);
	}

	// Avatar color palette
	var _tnAvatarColors = ['#276749','#2b6cb0','#6b46c1','#c05621','#b83280','#2c7a7b','#744210','#4c51bf','#9b2c2c','#2c5282'];
	// Colour follows the person (their player number), so it is the same in every bracket.
	var _tnAvKey = {};
	function tnAvatarColor(pid) {
		pid = parseInt(pid, 10) || 0;
		if (!(pid in _tnAvKey)) {
			Object.keys(TnConfig.bracketData || {}).forEach(function(k) {
				(TnConfig.bracketData[k].Participants || []).forEach(function(p) { _tnAvKey[parseInt(p.ParticipantId, 10) || 0] = parseInt(p.ParticipantNumber, 10) || parseInt(p.ParticipantId, 10) || 0; });
			});
			if (!(pid in _tnAvKey)) return _tnAvatarColors[pid % _tnAvatarColors.length];
		}
		return _tnAvatarColors[_tnAvKey[pid] % _tnAvatarColors.length];
	}
	function tnInitials(name) { if (!name) return '?'; var parts = name.trim().split(/\s+/); return parts.length > 1 ? (parts[0][0]+parts[parts.length-1][0]).toUpperCase() : name.substring(0,2).toUpperCase(); }

	// Tooltip singleton
	var _tnTooltipEl = null;
	function tnShowTooltip(e, html) {
		if (!_tnTooltipEl) { _tnTooltipEl = document.createElement('div'); _tnTooltipEl.className = 'tn-bv-tooltip'; document.body.appendChild(_tnTooltipEl); }
		_tnTooltipEl.innerHTML = html;
		_tnTooltipEl.classList.add('tn-bv-tooltip-show');
		var x = e.clientX + 12, y = e.clientY + 12;
		if (x + 260 > window.innerWidth) x = e.clientX - 270;
		if (y + 100 > window.innerHeight) y = e.clientY - 110;
		_tnTooltipEl.style.left = x + 'px'; _tnTooltipEl.style.top = y + 'px';
	}
	function tnHideTooltip() { if (_tnTooltipEl) _tnTooltipEl.classList.remove('tn-bv-tooltip-show'); }
	// Exposed so opening any modal (tnOpenModal) or Record Result can dismiss a lingering hover card.
	window.tnHideTooltip = tnHideTooltip;
	function tnEscHtml(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

	function buildMatchBox(m, pMap, sectionMatches) {
		if (m._qbDraft && window.TnQuickBracket) return window.TnQuickBracket.buildDraftBox(m);
		var p1Id = parseInt(m.Participant1Id) || 0;
		var p2Id = parseInt(m.Participant2Id) || 0;
		var p1   = p1Id ? (pMap[p1Id] || null) : null;
		var p2   = p2Id ? (pMap[p2Id] || null) : null;
		// Only show the seed badge if at least one participant in this bracket is
		// actually seeded — otherwise it's just a column of "?" noise.
		var anySeed = false;
		for (var _spid in pMap) { if (pMap[_spid] && (parseInt(pMap[_spid].Seed) || 0) > 0) { anySeed = true; break; } }
		var hasResult = m.Result && m.Result !== '';
		// A voided match (both fighters out, or annulled) never takes a result.
		var isVoided = !!(m.Voided && m.Voided !== '0' && m.Voided !== 0);
		var isClickable = !hasResult && !isVoided && p1 && p2 && TnConfig.canRecordResult;

		// An empty slot is a true bye only in round 1 (not the Grand Final / 3rd-place
		// match, which are fed from elsewhere) or when its elimination feeder is itself
		// an empty bye. Otherwise the feeder is still pending: 'Awaiting Rd N', not 'Bye'.
		// Round-robin / swiss (and other non-elimination) byes are stored as real rows
		// in any round, so an empty slot there is always a bye.
		var _mRound = parseInt(m.Round) || 1;
		var _mSide  = m.BracketSide || '';
		var _mBd    = TnConfig.bracketData[m.BracketId];
		var _mMeth  = (_mBd && _mBd.Bracket) ? _mBd.Bracket.Method : '';
		function slotIsBye(slotNum) {
			if (_mMeth !== 'single' && _mMeth !== 'double') return true;
			if (_mSide === 'grand-final' || _mSide === 'tiebreaker-3rd') return false;
			if (hasResult) return true;
			var _bdm = (TnConfig.bracketData[m.BracketId] && TnConfig.bracketData[m.BracketId].Matches) || sectionMatches || [];
			var _mNum = parseInt(m.Match, 10) || 0;
			// Losers-bracket slots follow the draw's drop mapping, which only the server
			// knows (it differs between older and newer draws): without its slot states,
			// call them awaiting rather than guess a bye.
			if (_mSide !== '' && _mSide !== 'winners') return false;
			if (_mRound <= 1) return true;
			if (!_mNum) return false;
			var _fNum = slotNum === 1 ? (2 * _mNum - 1) : (2 * _mNum);
			var feeder = _bdm.find(function(fm) {
				return (fm.BracketSide || '') === _mSide && parseInt(fm.Round) === _mRound - 1 && parseInt(fm.Match, 10) === _fNum;
			});
			return !!feeder && !(parseInt(feeder.Participant1Id) || 0) && !(parseInt(feeder.Participant2Id) || 0);
		}
		// Server slot states (GetMatches Slot1State/Slot2State: filled | awaiting | bye) are
		// the authority for elimination; slotIsBye stays only as a fallback for rows that
		// lack them. Outside elimination a one-sided recorded row is a bye and an empty,
		// unrecorded slot is waiting for the next round's pairing.
		var _isElimBox = (_mMeth === 'single' || _mMeth === 'double');
		function slotState(slotNum) {
			var k = slotNum === 1 ? m.Slot1State : m.Slot2State;
			if (_isElimBox) {
				if (k === 'bye' || k === 'awaiting' || k === 'filled') return k;
				return slotIsBye(slotNum) ? 'bye' : 'awaiting';
			}
			// Opposite a seated fighter it is that fighter's bye (round robin stores byes
			// unrecorded); with nobody seated it waits for the next round's pairing.
			if ((slotNum === 1 ? p2Id : p1Id) > 0) return 'bye';
			return hasResult ? 'bye' : 'awaiting';
			}
		var p1IsBye = !p1Id && slotState(1) === 'bye';
		var p2IsBye = !p2Id && slotState(2) === 'bye';
		var isBye = (p1IsBye && p2Id) || (p1Id && p2IsBye) || (p1Id === -1 || p2Id === -1);

		var box = document.createElement('div');
		box.className = 'tn-bv-match';
		box.dataset.matchid = m.MatchId || '';
		box.dataset.p1 = p1Id; box.dataset.p2 = p2Id;
		if (isClickable) {
			box.className += ' tn-bv-clickable';
		}
		// The two slots sit in their own wrapper so the keyboard/AT button role
		// never contains the quick-result bar's buttons (no nested interactives).
		var hit = document.createElement('div');
		hit.className = 'tn-bv-hit';
		if (isClickable) {
			hit.setAttribute('role', 'button');
			hit.setAttribute('tabindex', '0');
			hit.setAttribute('data-tn-keyclick', '');
			hit.setAttribute('aria-expanded', 'false');
			hit.setAttribute('aria-label', 'Record result: ' + (p1.Alias || p1.Persona || 'Side 1') + ' vs ' + (p2.Alias || p2.Persona || 'Side 2'));
		}
		if (hasResult)   box.className += ' tn-bv-resolved';
		if (isBye && !hasResult) box.className += ' tn-bv-bye-match';
		if (isVoided) box.className += ' tn-bv-voided';
		if (!hasResult && !isVoided && p1 && p2) box.className += ' tn-bv-next-playable';
		if (m._pending) box.className += ' tn-match-pending';

			// Swiss could not avoid pairing two fighters who already met.
			if (parseInt(m.Rematch, 10) === 1) {
				var rmLabel = document.createElement('span');
				rmLabel.className = 'tn-bv-match-num tn-bv-rematch-badge';
				rmLabel.textContent = 'Rematch';
				rmLabel.setAttribute('data-tip', 'These two have met before: no other pairing was possible this round.');
				box.classList.add('tn-bv-has-badge');
				box.appendChild(rmLabel);
			}
			if (m.BracketSide === 'tiebreaker-3rd') {
				var tbLabel = document.createElement('span');
			tbLabel.className = 'tn-bv-match-num tn-bv-tb-badge';
			tbLabel.textContent = '3rd Place';
			box.classList.add('tn-bv-has-badge');
			box.appendChild(tbLabel);
		}

		[
			{ pid:p1Id, p:p1, slot:1 },
			{ pid:p2Id, p:p2, slot:2 },
		].forEach(function(info) {
			var slot = document.createElement('div');
			slot.className = 'tn-bv-slot';

			// A tie has no loser: neither side is struck through.
			if (hasResult && tnWinnerSide(m.Result)) {
				var w = tnWinnerSide(m.Result) === info.slot;
				if (w) slot.classList.add('tn-bv-winner');
				else   slot.classList.add('tn-bv-loser');
			}

			if (!info.pid && (info.slot === 1 ? p1IsBye : p2IsBye)) {
				slot.classList.add('tn-bv-bye');
				slot.innerHTML = (anySeed ? '<span class="tn-bv-seed">—</span>' : '') + '<span>Bye</span>';
			} else if (!info.p) {
				// Name the round the fighter is coming from, in the same words as the column heads.
				var awaitLabel;
				if (!_isElimBox) awaitLabel = 'Awaiting pairing';
				else if (_mSide === 'grand-final') awaitLabel = info.slot === 1 ? 'Winners Bracket champion' : 'Second Chance champion';
				else if (_mSide === 'tiebreaker-3rd') awaitLabel = 'Semifinal runner-up';
				// Even Second Chance rounds take a winners-round loser in slot 2 (losers round
				// 2r-2 gets the losers of winners round r); every other slot is a winner.
				else if (_mSide === 'losers') awaitLabel = _mRound <= 1 ? 'Winners Bracket loser'
					: (_mRound % 2 === 0 && info.slot === 2 ? 'Loser of ' + tnRoundName(m.BracketId, 'winners', _mRound / 2 + 1, false)
					: 'Winner of ' + tnRoundName(m.BracketId, 'losers', _mRound - 1, true));
				else awaitLabel = _mRound > 1 ? 'Winner of ' + tnRoundName(m.BracketId, _mSide || 'winners', _mRound - 1, true) : 'TBD';
				slot.innerHTML = (anySeed ? '<span class="tn-bv-seed">?</span>' : '') + '<span class="tn-bv-tbd-label">' + awaitLabel + '</span>';
			} else {
				var displayName = info.p.Alias || info.p.Persona || '—';
				var av = document.createElement('span');
				av.className = 'tn-bv-avatar';
				av.style.background = tnAvatarColor(info.pid);
				// One badge per fighter: their player number, or initials when they have none (teams).
				var _pidn = info.p.IsTeam ? 0 : (parseInt(info.p.ParticipantNumber, 10) || 0);
				av.textContent = _pidn > 0 ? _pidn : tnInitials(displayName);
				if (_pidn > 0) av.setAttribute('data-tip', 'Player #' + _pidn + ' — same number across every bracket');
				slot.appendChild(av);

				if (anySeed) {
					var seed = document.createElement('span');
					seed.className = 'tn-bv-seed';
					seed.setAttribute('data-tip', 'Seed'); seed.innerHTML = '<i class="fas fa-seedling tn-seedling"></i>' + (info.p.Seed || '?');
					slot.appendChild(seed);
				}
				var name = document.createElement('span');
				name.className = 'tn-bv-name';
				name.textContent = displayName;
				slot.appendChild(name);
				// Same WD/DQ pill the Brackets tab shows, so a reeve running matches can
				// see the fighter is out.
				var _pst = String(info.p.Status || '').toLowerCase();
				if (_pst === 'withdrawn' || _pst === 'disqualified') {
					var stPill = document.createElement('span');
					stPill.className = 'tn-pstatus-pill tn-pstatus-pill-' + _pst;
					stPill.textContent = _pst === 'withdrawn' ? 'WD' : 'DQ';
					stPill.setAttribute('data-tip', _pst === 'withdrawn' ? 'Withdrawn' : 'Disqualified');
					slot.appendChild(stPill);
				}
				if (hasResult && info.slot === 1 && tnWinnerSide(m.Result) === 1) {
					var pill = document.createElement('span');
					pill.className = 'tn-bv-result-pill';
					pill.textContent = 'W';
					slot.appendChild(pill);
				} else if (hasResult && info.slot === 2 && tnWinnerSide(m.Result) === 2) {
					var pill = document.createElement('span');
					pill.className = 'tn-bv-result-pill';
					pill.textContent = 'W';
					slot.appendChild(pill);
				}
			}
			hit.appendChild(slot);
		});
		box.appendChild(hit);

		if (isVoided) {
			var voidLabel = document.createElement('div');
			voidLabel.className = 'tn-bv-bye-label tn-bv-void-label';
			voidLabel.textContent = 'Void: does not count';
			voidLabel.setAttribute('data-tip', (hasResult && m.ResetBlock) ? String(m.ResetBlock) : 'A fighter in this match withdrew or was disqualified, so it will not be fought.');
			box.appendChild(voidLabel);
		}
		if (hasResult && parseInt(m.AutoResolved, 10) === 1 && !isBye) {
			var autoLabel = document.createElement('div');
			autoLabel.className = 'tn-bv-bye-label tn-bv-auto-label';
			autoLabel.textContent = 'Automatic result';
			autoLabel.setAttribute('data-tip', m.ResetBlock ? String(m.ResetBlock) : 'Recorded automatically because a fighter withdrew or was disqualified.');
			box.appendChild(autoLabel);
		}
		// Bye auto-advance label
		if (isBye && !hasResult && !isVoided) {
			var byeLabel = document.createElement('div');
			byeLabel.className = 'tn-bv-bye-label';
			byeLabel.textContent = 'Auto-advance';
			box.appendChild(byeLabel);
		}

		// Tooltip on hover
		if (p1 || p2) {
			box.addEventListener('mouseenter', function(e) {
				var lines = [];
				[p1, p2].forEach(function(pp, idx) {
					if (!pp) return;
					var pName = pp.Alias || pp.Persona || 'Unknown';
					lines.push('<div class="tn-bv-tooltip-name">' + (idx+1) + '. ' + tnEscHtml(pName) + '</div>');
					if (pp.IsTeam && pp.Members && pp.Members.length) {
						var memberList = pp.Members.map(function(m) { return tnEscHtml(m.Persona || m.MundaneId || "?"); }).join(", ");
						lines.push('<div class="tn-bv-tooltip-park">' + memberList + '</div>');
					} else {
						var pPark = pp.ParkName || '';
						if (pPark) lines.push('<div class="tn-bv-tooltip-park">' + tnEscHtml(pPark) + '</div>');
					}
				});
				if (hasResult) {
					var _tipSide = tnWinnerSide(m.Result);
					var resultLabel = _tipSide === 1 ? tnEscHtml((p1 && (p1.Alias || p1.Persona)) || 'Side 1') + ' wins'
							: _tipSide === 2 ? tnEscHtml((p2 && (p2.Alias || p2.Persona)) || 'Side 2') + ' wins'
							: m.Result === 'tie' ? 'Tie' : tnEscHtml(m.Result);
					if (_tipSide && m.Result !== '1-wins' && m.Result !== '2-wins') resultLabel += ' (' + tnEscHtml(m.Result) + ')';
					lines.push('<div class="tn-bv-tooltip-bouts">Result: ' + resultLabel + '</div>');
					try {
						var ba = (m.Bouts && m.Bouts !== '[]') ? JSON.parse(m.Bouts) : [];
						if (ba.length > 0) {
							var w1 = ba.filter(function(b){return b==='1'}).length;
							var w2 = ba.filter(function(b){return b==='2'}).length;
							lines.push('<div class="tn-bv-tooltip-bouts">Bouts: ' + w1 + '-' + w2 + '</div>');
						}
					} catch(ex){}
				}
				box._tnTipHtml = lines.join('');
				if (_openQrBar) return; // suppressed while a quick-result bar is open
				tnShowTooltip(e, box._tnTipHtml);
			});
			box.addEventListener('mousemove', function(e) {
				if (_openQrBar) return; // suppressed while a quick-result bar is open
				// Over the reset button its own data-tip (shown by the button's handler) wins.
				if (e.target.closest && e.target.closest('.tn-bv-reset-btn')) return;
				if (box._tnTipHtml) tnShowTooltip(e, box._tnTipHtml);
			});
			box.addEventListener('mouseleave', tnHideTooltip);
		}

		if (hasResult) {
			var boutsArr = [];
			try { boutsArr = (m.Bouts && m.Bouts !== '[]') ? JSON.parse(m.Bouts) : []; } catch(e) {}
			if (boutsArr.length > 0) {
				var p1Bouts = 0, p2Bouts = 0;
				boutsArr.forEach(function(b) { if (b === '1') p1Bouts++; else if (b === '2') p2Bouts++; });
				var boutRow = document.createElement('div');
				boutRow.className = 'tn-bv-bout-row';
				// Bout score pill (winner-loser format)
				var _bSide = tnWinnerSide(m.Result);
				var winBouts = (_bSide === 2) ? p2Bouts : p1Bouts;
				var loseBouts = (_bSide === 2) ? p1Bouts : p2Bouts;
				var scorePill = document.createElement('span');
				scorePill.className = 'tn-bout-score-pill';
				scorePill.textContent = winBouts + '-' + loseBouts;
				scorePill.setAttribute('data-tip', 'Bout score (winner-loser)');
				boutRow.appendChild(scorePill);
				// Also show bout dots
				boutsArr.forEach(function(b) {
					var dot = document.createElement('span');
					var winSide = (_bSide === 2) ? '2' : '1';
					dot.className = 'tn-bv-bout-dot ' + (b === winSide ? 'tn-bd-1' : 'tn-bd-2');
					boutRow.appendChild(dot);
				});
				box.appendChild(boutRow);
			} else if (m.Score) {
				// Fallback: show Score field as a pill if no bouts recorded
				var scoreRow = document.createElement('div');
				scoreRow.className = 'tn-bv-bout-row';
				var scorePill = document.createElement('span');
				scorePill.className = 'tn-bout-score-pill';
				scorePill.textContent = m.Score;
				scorePill.setAttribute('data-tip', 'Match score');
				scoreRow.appendChild(scorePill);
				box.appendChild(scoreRow);
			}
		}
		if (isClickable) {
			// Click on the match card opens quick result inline
			box.addEventListener('click', function(e) {
				// Don't toggle if clicking a button inside
				if (e.target.closest('.tn-qr-bar') || e.target.closest('.tn-bv-reset-btn')) return;
				var existing = box.querySelector('.tn-qr-bar');
				if (existing) {
					existing.remove();
					box.classList.remove('tn-qr-expanded');
					hit.setAttribute('aria-expanded', 'false');
					if (_openQrBar === existing) { _openQrBar = null; _openQrBox = null; }
					return;
				}
				// Close previously open bar by reference instead of querying the whole document
				if (_openQrBar) { _openQrBar.remove(); _openQrBar = null; }
				if (_openQrBox) {
					_openQrBox.classList.remove('tn-qr-expanded');
					var _prevHit = _openQrBox.querySelector('.tn-bv-hit[aria-expanded]');
					if (_prevHit) _prevHit.setAttribute('aria-expanded', 'false');
					_openQrBox = null;
				}
				var qrBar = document.createElement('div');
				qrBar.className = 'tn-qr-bar';
				var p1Label = p1 ? (p1.Alias || p1.Persona || 'P1') : 'P1';
				var p2Label = p2 ? (p2.Alias || p2.Persona || 'P2') : 'P2';
				// Button label = name (CSS end-ellipsis) + fixed ' Wins' suffix, so the verb
				// always stays visible; the full name is in aria-label. When both names share a
				// long prefix ('E2E-2026 Alice' / 'E2E-2026 Bob'), end-ellipsis would render two
				// identical buttons, so middle-truncate instead: head + '…' + distinct tail.
				var _qrCp = 0;
				while (_qrCp < p1Label.length && _qrCp < p2Label.length && p1Label.charAt(_qrCp) === p2Label.charAt(_qrCp)) _qrCp++;
				var _qrMid = _qrCp >= 4 && _qrCp < p1Label.length && _qrCp < p2Label.length;
				var _qrText = function(label) {
					if (!_qrMid || label.length <= 10) return label;
					// Start the tail at the word holding the first differing char ('…Alice' / '…Alan').
					var st = label.lastIndexOf(' ', _qrCp - 1) + 1;
					if (st < 4) st = _qrCp;
					return label.substring(0, 4).replace(/\s+$/, '') + '\u2026' + label.substring(st);
				};
				var _qrLabel = function(btn, label) {
					var nm = document.createElement('span');
					nm.className = 'tn-qr-name';
					nm.textContent = _qrText(label);
					var sfx = document.createElement('span');
					sfx.className = 'tn-qr-sfx';
					sfx.textContent = '\u00a0Wins';
					btn.appendChild(nm);
					btn.appendChild(sfx);
					btn.setAttribute('aria-label', label + ' wins');
				};
				var btn1 = document.createElement('button');
				btn1.className = 'tn-qr-btn tn-qr-btn-p1';
				_qrLabel(btn1, p1Label);
				btn1.onclick = function(ev) { tnSubmitQuickResult(m.MatchId, '1-wins', ev, p1Id, p2Id); };
				var btn2 = document.createElement('button');
				btn2.className = 'tn-qr-btn tn-qr-btn-p2';
				_qrLabel(btn2, p2Label);
				btn2.onclick = function(ev) { tnSubmitQuickResult(m.MatchId, '2-wins', ev, p1Id, p2Id); };
				// The two winners are the only quick choices; Tie (where the format allows one:
				// round-robin/swiss/points) lives with forfeit/DQ behind the secondary link.
				var _qrSel = document.getElementById('tn-bv-bracket-select');
				var _qrBid = _qrSel ? parseInt(_qrSel.value) : 0;
				var _qrMethod = (_qrBid && TnConfig.bracketData[_qrBid] && TnConfig.bracketData[_qrBid].Bracket)
					? (TnConfig.bracketData[_qrBid].Bracket.Method || '') : '';
				var _qrAllowTie = !window.tnMethodAllowsTie || window.tnMethodAllowsTie(_qrMethod);
				var moreLink = document.createElement('button');
				moreLink.type = 'button';
				moreLink.className = 'tn-qr-more';
				moreLink.textContent = 'Other result\u2026';
				moreLink.setAttribute('aria-label', _qrAllowTie ? 'Other result: tie, forfeit or DQ' : 'Other result: forfeit or DQ');
				moreLink.onclick = function(ev) { ev.stopPropagation(); tnOpenRecordResult(m, p1, p2); };
				qrBar.appendChild(btn1);
				qrBar.appendChild(btn2);
				qrBar.appendChild(moreLink);
				box.appendChild(qrBar);
				box.classList.add('tn-qr-expanded');
				hit.setAttribute('aria-expanded', 'true');
				_openQrBar = qrBar;
				_openQrBox = box;
				// Hover tooltips would cover the bar: hide the match tooltip now; the
				// mouseenter/mousemove handlers and CSS keep them off while it's open.
				tnHideTooltip();
			});
		}

		// A bye advances automatically and an automatic result (withdrawal / DQ) is undone
		// by setting the fighter back to Active: neither has anything to reset here.
		// A void row (annulled / two withdrawn) does not count either: no Reset.
		if (hasResult && TnConfig.canManage && p1Id > 0 && p2Id > 0 && parseInt(m.AutoResolved, 10) !== 1 && !isVoided
			&& !(p1IsBye || p2IsBye || /-is-bye$/.test(String(m.Result)))) {
			var _resetWhy = matchResetBlock(m);
			var canReset = _resetWhy === '';
			var _resetExtra = canReset ? matchResetExtra(m) : '';
			var resetBtn = document.createElement('button');
			resetBtn.className = 'tn-bv-reset-btn';
			resetBtn.innerHTML = '<i class="fas fa-undo-alt" aria-hidden="true"></i><span class="tn-bv-reset-txt">Reset</span>';
			resetBtn.setAttribute('data-tip', canReset ? 'Reset this match' + (_resetExtra ? ' (' + _resetExtra + ')' : '') : 'Cannot reset: ' + _resetWhy);
			resetBtn.setAttribute('data-tip-right', '');
			resetBtn.setAttribute('aria-label', canReset ? 'Reset this match' : 'Cannot reset: ' + _resetWhy);
			if (!canReset) resetBtn.disabled = true;
			// Body-level tooltip: a CSS data-tip bubble is clipped by the card / bracket viewport.
			var showResetTip = function(e) { tnShowTooltip(e, tnEscHtml(resetBtn.getAttribute('data-tip') || '')); };
			resetBtn.addEventListener('mouseenter', showResetTip);
			resetBtn.addEventListener('mousemove', showResetTip);
			resetBtn.addEventListener('mouseleave', tnHideTooltip);
			var tnResetConfirmed = false;
			var tnResetTimer = null;
			var tnResetArmedAt = 0;
			resetBtn.addEventListener('click', function(e) {
				e.stopPropagation();
				// A double tap must not arm and confirm at once: ignore a second tap for 600 ms.
				if (tnResetConfirmed && Date.now() - tnResetArmedAt < 600) return;
				if (!tnResetConfirmed) {
					tnResetConfirmed = true;
					tnResetArmedAt = Date.now();
					resetBtn.classList.add('tn-bv-reset-confirm');
					resetBtn.innerHTML = '<i class="fas fa-undo-alt" aria-hidden="true"></i> Click again to reset' + (_resetExtra ? ' (' + tnEscHtml(_resetExtra) + ')' : '');
					resetBtn.setAttribute('data-tip', 'Click again to confirm reset' + (_resetExtra ? ': ' + _resetExtra : ''));
					tnResetTimer = setTimeout(function() {
						tnResetConfirmed = false;
						resetBtn.classList.remove('tn-bv-reset-confirm');
						resetBtn.innerHTML = '<i class="fas fa-undo-alt" aria-hidden="true"></i><span class="tn-bv-reset-txt">Reset</span>';
						resetBtn.setAttribute('data-tip', 'Reset this match' + (_resetExtra ? ' (' + _resetExtra + ')' : ''));
					}, 3000);
				} else {
					clearTimeout(tnResetTimer);
					resetBtn.disabled = true;
					var tid = TnConfig.tournamentId;
					var url = TnConfig.uir + 'TournamentAjax/match/' + m.MatchId + '/' + tid + '/reset';
					// #29: tag the reset so the reeve's own undo echoes back as a
					// recognized own-action (no spurious "someone reset" toast) and keep
					// our collab cursor ahead of the returned seq.
					var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
					if (window.tnRegisterAction) window.tnRegisterAction(actionId);
					if (window.tnCollabNudge) window.tnCollabNudge();
					var rfd = new FormData();
					rfd.append('ActionId', actionId);
					fetch(url, { method: 'POST', body: rfd })
						.then(function(res) { return res.json(); })
						.then(function(d) {
							if (d && d.status === 0) {
								if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
								if (d.redrawnRounds && d.redrawnRounds.length) window.tnToast('Match reset. Round ' + d.redrawnRounds.join(', ') + ' pairings will be redrawn when the corrected result is recorded.', 5000);
								var sel = document.getElementById('tn-bv-bracket-select');
								var bid = sel ? parseInt(sel.value) : 0;
								if (bid && TnConfig.bracketData[bid]) {
									var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bid) : 0;
									Promise.all([
										fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches').then(function(r2) { return r2.json(); }),
										fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r2) { return r2.json(); })
									]).then(function(res2) {
										var md = res2[0], bd2 = res2[1];
										var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bid, _rt); // a newer fetch of this bracket writes + paints
										if (_rtCur && md && md.status === 0) TnConfig.bracketData[bid].Matches = md.matches;
										if (_rtCur && bd2 && bd2.status === 0 && bd2.brackets && TnConfig.bracketData[bid]) {
											var br = bd2.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bid); });
											if (br) TnConfig.bracketData[bid].Bracket = br;
										}
										if (_rtCur) tnRenderBracketViz(bid);
										if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bid);
									}).catch(function(err) { console.warn('[tn] refresh failed', err); if (window.tnShowStaleWarning) tnShowStaleWarning(); });
								}
							} else {
								window.tnToast((d && d.error) ? d.error : 'Reset failed.');
								resetBtn.disabled = false;
								// The board may have moved on another device: show the current state.
								if (typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(m.BracketId);
							}
						})
						.catch(function() { window.tnLost('the match may or may not have been reset', { bids: m.BracketId }); resetBtn.disabled = false; });
				}
			});
			box.appendChild(resetBtn);
		}
		return box;
	}

	// ── Ironman / King of the Hill renderer ──
	function getIronmanWinnerId(m) {
		var side = tnWinnerSide(m.Result);
		if (side === 1) return parseInt(m.Participant1Id) || 0;
		if (side === 2) return parseInt(m.Participant2Id) || 0;
		return 0;
	}

	// The replay rules (holders, streaks, rings left by a withdrawn fighter) live in
	// script/tournament-ironman.js (window.TnIronman), shared with the server's rules and
	// covered by tests/js/tournament-ironman.test.js. statusLog = Bracket.IronmanStatusLog.
	// Fighters withdrawn / disqualified now (the replay's "out before the log begins").
	function tnImOutNow(bracketId) {
		var bd = TnConfig.bracketData[bracketId];
		return ((bd && bd.Participants) || []).filter(function(p) {
			var st = String(p.Status || 'active').toLowerCase();
			return st === 'withdrawn' || st === 'disqualified';
		}).map(function(p) { return parseInt(p.ParticipantId, 10) || 0; });
	}
	function tnImVacated(bracketId) {
		var bd = TnConfig.bracketData[bracketId];
		return (bd && bd.Bracket && bd.Bracket.IronmanStatusLog) || [];
	}

	// The holder of one ring (0 = nobody yet / they left it) and their current streak.
	function computeIronmanStats(completedMatches, ringNumber, vacated, outNow) {
		var r = window.TnIronman.replay(completedMatches, vacated, outNow);
		var k = r.kings[ringNumber] || 0;
		return { currentKingId: k, currentStreak: k ? (r.streak[k] || 0) : 0 };
	}

	// Global (cross-ring) stats matching the server's denormalized columns: total wins,
	// current and best streak per fighter.
	function computeIronmanGlobalStats(completedMatches, vacated, outNow) {
		var r = window.TnIronman.replay(completedMatches, vacated, outNow);
		return { wins: r.wins, streak: r.streak, maxStreak: r.maxStreak };
	}

	// Ring color palette (border + label bg) for up to 8 rings
	var TN_RING_COLORS = ['','#3182ce','#38a169','#e53e3e','#805ad5','#dd6b20','#d69e2e','#d53f8c','#744210'];
	window.tnRefreshAndRender = tnRefreshAndRender;

	// Apply a recorded ironman win to the DOM. Fast path (king held the hill — the
	// common rapid-streak case) patches numbers in place: no rebuild, no lost focus.
	// A king change is structural, so fall back to a full refresh + render. The quick
	// entry box is never touched: the scorer may already be typing the next number.
	function tnIronmanApplyWin(bracketId, d, ringN, winnerName, statusEl) {
		if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
		// A duplicate reply carries no new numbers (nothing was saved twice): repaint from the server.
		if (!d || d.KingChanged || d.Duplicate) {
			if (winnerName) window['_tnLastWinner_' + bracketId + '_r' + ringN] = winnerName;
			tnRefreshAndRender(bracketId);
			return;
		}
		var root = document.getElementById('tn-bv-container');
		if (!root) { tnRefreshAndRender(bracketId); return; }
		// Fast path skips tnRefreshAndRender, so refresh the Brackets card + stats here.
		if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bracketId);
		// ...and the fight count + per-ring Fight History, which live off the Matches list.
		tnIronmanRefreshFightInfo(bracketId);
		// Winner's wins + streak, on every ring's card for this fighter.
		root.querySelectorAll('.tn-im-card[data-pid="' + d.WinnerId + '"]').forEach(function(card) {
			var winsEl = card.querySelector('.tn-im-card-wins');
			if (winsEl) winsEl.innerHTML = '<i class="fas fa-trophy"></i> ' + d.WinnerWins;
			var stEl = card.querySelector('.tn-im-card-streak');
			if (d.WinnerStreak >= 2) {
				if (!stEl) { stEl = document.createElement('div'); stEl.className = 'tn-im-card-streak'; card.appendChild(stEl); }
				stEl.innerHTML = '<i class="fas fa-link"></i> ' + d.WinnerStreak;
			} else if (stEl) {
				stEl.parentNode.removeChild(stEl);
			}
		});
		// Ring-local: fight counter + king badge streak.
		var ring = root.querySelector('.tn-im-ring[data-ring="' + ringN + '"]');
		var ringFights = 0;
		if (ring) {
			var fn = ring.querySelector('.tn-im-fight-num');
			if (fn) { var mch = fn.textContent.match(/(\d+)/); ringFights = mch ? parseInt(mch[1]) : 1; fn.textContent = 'Fight #' + (ringFights + 1); }
			var kb = ring.querySelector('.tn-im-king-badge');
			if (kb) {
				var ks = kb.querySelector('.tn-im-king-badge-streak');
				if (d.WinnerStreak > 1) {
					if (!ks) { ks = document.createElement('span'); ks.className = 'tn-im-king-badge-streak'; kb.appendChild(ks); }
					ks.textContent = d.WinnerStreak;
				} else if (ks) { ks.parentNode.removeChild(ks); }
			}
		}
		if (statusEl) { statusEl.className = 'tn-im-qe-status ok'; statusEl.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i> ' + tnEsc(winnerName || '') + (ringFights ? ' — Fight #' + ringFights + ' recorded' : ' won'); }
	}

	// Title + list nodes for one ring's Fight History (newest first, all fights, 2 shown
	// until expanded). Shared by the full render and the fast-path refresh below.
	function tnIronmanHistoryNodes(rCompleted, pMap, ringCount, rNum, bracketId) {
		var hTitle = document.createElement('div');
		hTitle.className = 'tn-im-section-title';
		hTitle.textContent = ringCount > 1 ? 'Ring ' + rNum + ' Fight History' : 'Fight History';
		// Undo the latest fight on this ring (a mis-tap). Only while the bracket runs.
		var _hb = bracketId && TnConfig.bracketData[bracketId] && TnConfig.bracketData[bracketId].Bracket;
		if (bracketId && TnConfig.canRecordResult && rCompleted.length && _hb && _hb.Status === 'active') {
			var _last = rCompleted[rCompleted.length - 1];
			var _lw = getIronmanWinnerId(_last);
			var _lwName = pMap[_lw] ? (pMap[_lw].Alias || pMap[_lw].Persona || '?') : '?';
			var undoBtn = document.createElement('button');
			undoBtn.type = 'button';
			undoBtn.className = 'tn-btn tn-btn-ghost tn-btn-sm tn-im-undo-btn';
			undoBtn.innerHTML = '<i class="fas fa-undo-alt" aria-hidden="true"></i> Undo last fight';
			undoBtn.setAttribute('data-tip', 'Take back fight #' + rCompleted.length + ' (' + _lwName + ' won). To fix who won, use Change winner on the fight instead.');
			undoBtn.onclick = function() {
				tnConfirm({
					title: 'Undo fight #' + rCompleted.length + (ringCount > 1 ? ' on ring ' + rNum : '') + '?',
					body: window.tnIronmanUndoBody(bracketId, _last, _lwName, rCompleted.length),
					confirmLabel: 'Undo fight',
					danger: true,
					onConfirm: function() { window.tnIronmanUndo(bracketId, rNum, parseInt(_last.Order, 10) || 0, undoBtn); }
				});
			};
			hTitle.appendChild(undoBtn);
		}

		var hList = document.createElement('div');
		hList.className = 'tn-im-history';
		// Newest first; the full history is one tap away (no cap).
		var _allRows = rCompleted.slice().reverse();
		var _showMax = 2;
		_allRows.forEach(function(m, i) {
			var fNum  = rCompleted.length - i;
			var wId   = getIronmanWinnerId(m);
			var wName = pMap[wId] ? (pMap[wId].Alias || pMap[wId].Persona || '?') : '?';
			var row   = document.createElement('div');
			row.className = 'tn-im-history-row';
			if (i >= _showMax) row.style.display = 'none';
			row.innerHTML = '<span><span class="tn-im-history-fight">#' + fNum + '</span>'
				+ '<span class="tn-im-history-winner">' + tnEsc(wName) + '</span> won</span>';
			// Change who won this fight, keeping its place in the log (a mis-tap noticed later).
			var _fid = parseInt(m._fightId || m.MatchId, 10) || 0;
			if (_fid && TnConfig.canRecordResult && _hb && _hb.Status === 'active') {
				var fixBtn = document.createElement('button');
				fixBtn.type = 'button';
				fixBtn.className = 'tn-btn tn-btn-ghost tn-btn-sm tn-im-fix-btn';
				fixBtn.innerHTML = '<i class="fas fa-exchange-alt" aria-hidden="true"></i> Change winner';
				fixBtn.setAttribute('data-tip', 'Fix who won fight #' + fNum + '. It keeps its place in the log.');
				fixBtn.setAttribute('data-tip-right', '');
				(function(fm, fnum, btn) {
					btn.onclick = function() { window.tnIronmanChangeWinner(bracketId, fm, fnum, ringCount > 1 ? rNum : 0, btn); };
				})(m, fNum, fixBtn);
				row.appendChild(fixBtn);
			}
			hList.appendChild(row);
		});
		if (_allRows.length > _showMax) {
			var _expandRow = document.createElement('button');
			_expandRow.type = 'button';
			_expandRow.className = 'tn-im-history-expand';
			var _hidden = _allRows.length - _showMax;
			_expandRow.innerHTML = '<i class="fas fa-chevron-down" aria-hidden="true"></i> Show ' + _hidden + ' earlier fight' + (_hidden === 1 ? '' : 's');
			_expandRow.addEventListener('click', function() {
				hList.querySelectorAll('.tn-im-history-row').forEach(function(r) { r.style.display = ''; });
				_expandRow.remove();
			});
			hList.appendChild(_expandRow);
		}
		return [hTitle, hList];
	}

	// Saves in flight or queued per tile (bid_ring_pid => count), so a repaint keeps the dim on
	// the tile now on screen. delta 0 just reads the count; at 0 the dim goes from the tapped
	// tile and from the one on screen.
	var _tnImSendingN = {};
	function tnImSending(bid, ring, pid, delta, card) {
		var k = bid + '_' + ring + '_' + pid;
		var n = Math.max(0, (_tnImSendingN[k] || 0) + delta);
		if (n) _tnImSendingN[k] = n; else delete _tnImSendingN[k];
		if (delta > 0 && card) card.classList.add('tn-im-card-sending');
		if (delta < 0 && !n) {
			if (card) card.classList.remove('tn-im-card-sending');
			var root = document.getElementById('tn-bv-container');
			var ringEl = root && root.querySelector('.tn-im-ring[data-ring="' + ring + '"]');
			var now = ringEl && ringEl.querySelector('.tn-im-card[data-pid="' + pid + '"]');
			if (now) now.classList.remove('tn-im-card-sending');
		}
		return n;
	}

	// Fast-path companion to tnIronmanApplyWin: refetch the bracket's matches (the
	// ironmanwin response doesn't carry the new fight), store them, then patch the
	// 'N fights recorded' line and each ring's Fight History in place. Debounced per
	// bracket and last-request-wins, so a rapid streak costs one fetch and an older
	// response can never overwrite a newer one.
	var _tnImInfoTimers = {}, _tnImInfoSeq = {};
	function tnIronmanRefreshFightInfo(bracketId) {
		clearTimeout(_tnImInfoTimers[bracketId]);
		_tnImInfoTimers[bracketId] = setTimeout(function() {
			var mySeq = _tnImInfoSeq[bracketId] = (_tnImInfoSeq[bracketId] || 0) + 1;
			fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/matches', { credentials: 'same-origin' })
				.then(function(r) { return r.json(); })
				.then(function(mData) {
					if (mySeq !== _tnImInfoSeq[bracketId]) return;
					var bd = TnConfig.bracketData[bracketId];
					if (!bd || !mData || mData.status !== 0) return;
					bd.Matches = mData.matches || [];
					var root = document.getElementById('tn-bv-container');
					var ringsWrap = root && root.querySelector('.tn-im-rings-wrap[data-bid="' + bracketId + '"]');
					if (!ringsWrap) return; // another bracket is on screen now
					var completed = bd.Matches.filter(function(m) { return m.Result && m.Result !== ''; })
						.sort(function(a, b) { return (parseInt(a.Order) || 0) - (parseInt(b.Order) || 0); });
					var prog = root.querySelector('.tn-bv-progress-info');
					if (prog) prog.textContent = completed.length + ' fight' + (completed.length === 1 ? '' : 's') + ' recorded';
					var pMap = {};
					(bd.Participants || []).forEach(function(p) { pMap[p.ParticipantId] = p; });
					var rings = ringsWrap.querySelectorAll('.tn-im-ring');
					rings.forEach(function(ringDiv) {
						var rNum = parseInt(ringDiv.dataset.ring, 10) || 1;
						var rCompleted = completed.filter(function(m) { return (parseInt(m.RingNumber) || 1) === rNum; });
						var oldTitle = ringDiv.querySelector('.tn-im-section-title');
						var oldList  = ringDiv.querySelector('.tn-im-history');
						if (oldTitle) oldTitle.parentNode.removeChild(oldTitle);
						if (oldList) oldList.parentNode.removeChild(oldList);
						if (rCompleted.length > 0) {
							tnIronmanHistoryNodes(rCompleted, pMap, rings.length, rNum, bracketId).forEach(function(n) { ringDiv.appendChild(n); });
						}
					});
				})
				.catch(function(err) { console.warn('[tn] ironman fight info refresh failed', err); });
		}, 300);
	}

	function renderIronmanView(container, matches, pMap, participants, bracketId) {
		var sorted    = matches.slice().sort(function(a,b){ return (parseInt(a.Order)||0)-(parseInt(b.Order)||0); });
		var completed = sorted.filter(function(m){ return m.Result && m.Result !== ''; });

		// Global wins + current streak per fighter (same numbers on every ring).
		var _imVac = tnImVacated(bracketId), _imOutNow = tnImOutNow(bracketId);
		var globalStats = computeIronmanGlobalStats(completed, _imVac, _imOutNow);

		var seedSorted = participants.slice().sort(function(a,b){
			var an = parseInt(a.ParticipantNumber) || parseInt(a.Seed) || 0;
			var bn = parseInt(b.ParticipantNumber) || parseInt(b.Seed) || 0;
			return an - bn;
		});

		// ── Shared clock + bracket state ──
		// The clock lives on the server (Bracket.Timer from GetBrackets), so every device
		// shows the same time and a pause never finishes the bracket. Fights can be
		// recorded only while the bracket runs and the clock (if any) is running.
		var _imBd      = TnConfig.bracketData[bracketId] || {};
		var _imBr      = _imBd.Bracket || {};
		var _imStatus  = _imBr.Status || 'setup';
		var _imDone    = (_imStatus === 'complete' || _imStatus === 'finalized');
		var _timer     = _imBr.Timer || null;
		var _tState    = _timer ? (_timer.State || 'idle') : '';
		var _imOut     = function(p) { var st = String((p && p.Status) || 'active').toLowerCase(); return st === 'withdrawn' || st === 'disqualified'; };
		var _activeCnt = participants.filter(function(p) { return !_imOut(p); }).length;
		var _remSec    = _timer ? window.tnIronmanRemaining(_timer) : 0;
		var _graceSec  = 10;
		var _inGrace   = !!(_timer && _tState === 'running' && _remSec <= 0);
		var _timerUnlocked = !_imDone && _imStatus === 'active' && _activeCnt >= 2 && (!_timer || _tState === 'running');
		var _fmtTime = function(sec) {
			sec = Math.max(0, Math.ceil(sec));
			var m = Math.floor(sec / 60), s2 = sec % 60;
			return (m < 10 ? '0' : '') + m + ':' + (s2 < 10 ? '0' : '') + s2;
		};
		var _isOrg = !!(TnConfig.canManage || TnConfig.isOrganizerReeve);
		var _isReeve = !!TnConfig.canRecordResult;
		var _btn = function(cls, html, onClick, tip) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'tn-im-timer-btn ' + cls;
			b.innerHTML = html;
			if (tip) b.setAttribute('data-tip', tip);
			b.onclick = function() { onClick(b); };
			return b;
		};
		var _op = function(op, btn, extra) { window.tnIronmanTimerOp(bracketId, op, btn, extra); };
		var _fightCount = completed.length;

		var timerBar = document.createElement('div');
		timerBar.className = 'tn-im-timer-bar';
		var timerDisplay = document.createElement('div');
		timerDisplay.className = 'tn-im-timer-display';
		timerBar.appendChild(timerDisplay);

		if (_imStatus === 'setup' || !_imStatus) {
			// Never started: say what is missing instead of showing live cards.
			timerDisplay.textContent = _timer ? _fmtTime(_timer.DurationSeconds || 0) : 'Not started';
			var _setupNote = document.createElement('span');
			_setupNote.className = 'tn-im-timer-locked';
			_setupNote.innerHTML = '<i class="fas fa-lock" aria-hidden="true"></i> ' + (_activeCnt < 2 ? 'Add at least 2 fighters, then start the ironman.' : 'Start the ironman to record fights.');
			timerBar.appendChild(_setupNote);
			if (TnConfig.canManage && _activeCnt >= 2) timerBar.appendChild(_btn('start', '<i class="fas fa-play"></i> Start ironman', function() { tnGenerateMatches(bracketId, TnConfig.tournamentId); }));
		} else if (_imDone) {
			timerDisplay.textContent = _timer ? 'ENDED' : 'FINISHED';
			timerDisplay.className = 'tn-im-timer-display expired';
			if (_isOrg) timerBar.appendChild(_btn('add', '<i class="fas fa-lock-open"></i> Reopen bracket', function() { window.tnReopenBracket(bracketId); }, 'Lets you record or undo fights again. Every fight is kept.'));
			timerBar.appendChild(_btn('standings', '<i class="fas fa-medal"></i> View Standings', function() { tnViewIronmanStandings(bracketId); }));
		} else if (!_timer) {
			// Untimed ironman: fights run until the organizer finishes it.
			timerDisplay.textContent = 'No time limit';
			timerDisplay.className = 'tn-im-timer-display running';
			if (_isOrg) timerBar.appendChild(_btn('end', '<i class="fas fa-flag-checkered"></i> Finish', function() { window.tnIronmanFinish(bracketId); }, 'End the fighting and record the final standings'));
		} else if (_tState === 'idle') {
			timerDisplay.textContent = _fmtTime(_timer.DurationSeconds || 0);
			if (_isReeve) timerBar.appendChild(_btn('start', '<i class="fas fa-play"></i> Start', function(b) { _op('start', b); }));
			var _lock = document.createElement('span');
			_lock.className = 'tn-im-timer-locked';
			_lock.innerHTML = '<i class="fas fa-lock"></i> Start the clock to record fights';
			timerBar.appendChild(_lock);
			if (_isOrg) timerBar.appendChild(_btn('end', 'Finish', function() { window.tnIronmanFinish(bracketId); }, 'End the ironman now and record the final standings'));
		} else if (_tState === 'running') {
			timerDisplay.className = 'tn-im-timer-display ' + (_inGrace ? 'grace' : 'running');
			timerDisplay.textContent = _inGrace ? 'FINISH RECORDING ' + _fmtTime(_graceSec + _remSec) : _fmtTime(_remSec);
			if (!_inGrace && _remSec <= 15) timerBar.classList.add('warning');
			if (_isReeve && !_inGrace) timerBar.appendChild(_btn('pause', '<i class="fas fa-pause"></i> Pause', function(b) { _op('pause', b); }, 'Stops the clock for everyone. Fights cannot be recorded while paused.'));
			if (_isOrg) timerBar.appendChild(_btn('add', '+1m', function(b) { _op('addtime', b, { Seconds: 60 }); }));
			if (_isOrg) timerBar.appendChild(_btn('end', 'End Early', function() { window.tnIronmanFinish(bracketId, true); }));
			if (_inGrace) {
				var graceNote = document.createElement('span');
				graceNote.className = 'tn-im-timer-locked tn-im-grace-note';
				graceNote.innerHTML = '<i class="fas fa-hourglass-end"></i> Time is up: finish recording, then the bracket completes';
				timerBar.appendChild(graceNote);
			}
		} else if (_tState === 'paused') {
			timerDisplay.className = 'tn-im-timer-display paused';
			timerDisplay.textContent = 'PAUSED ' + _fmtTime(_remSec);
			if (_isReeve) timerBar.appendChild(_btn('pause', '<i class="fas fa-play"></i> Resume', function(b) { _op('resume', b); }));
			if (_isOrg) timerBar.appendChild(_btn('add', '+1m', function(b) { _op('addtime', b, { Seconds: 60 }); }));
			if (_isOrg) timerBar.appendChild(_btn('start', '<i class="fas fa-redo"></i> Reset clock', function(b) {
				tnConfirm({ title: 'Reset the clock?', body: 'The clock goes back to ' + _fmtTime(_timer.DurationSeconds || 0) + ' and waits for Start. ' + (_fightCount === 1 ? 'The 1 recorded fight is kept.' : 'All ' + _fightCount + ' recorded fights are kept.'), confirmLabel: 'Reset clock', onConfirm: function() { _op('reset', b); } });
			}, 'Back to full time; recorded fights are kept'));
			if (_isOrg && _fightCount > 0) timerBar.appendChild(_btn('end', '<i class="fas fa-trash-alt"></i> Erase ' + _fightCount + ' fight' + (_fightCount === 1 ? '' : 's') + ' and restart', function(b) {
				tnConfirm({ title: 'Erase every fight?', body: 'This deletes all <strong>' + _fightCount + '</strong> recorded fight' + (_fightCount === 1 ? '' : 's') + ' in this ironman and resets the clock. It cannot be undone. To keep the fights, use <strong>Reset clock</strong> instead.', confirmLabel: 'Erase ' + _fightCount + ' fight' + (_fightCount === 1 ? '' : 's'), danger: true, onConfirm: function() {
					b.disabled = true;
					var fd = new FormData();
					fd.append('TournamentId', TnConfig.tournamentId);
					if (window.tnTagAction) window.tnTagAction(fd);
					fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/clearmatches', { method: 'POST', body: fd })
						.then(function(r){ return r.json(); })
						.then(function(d){ window.tnIronmanForgetOwn(bracketId, 0); if (!d || d.status !== 0) window.tnToast((d && d.error) || 'Could not erase the fights.'); tnRefreshAndRender(bracketId); })
						.catch(function(){ b.disabled = false; window.tnLost('the fights may or may not have been erased', { bids: bracketId }); });
				} });
			}));
			if (_isOrg) timerBar.appendChild(_btn('end', 'End Early', function() { window.tnIronmanFinish(bracketId, true); }));
			var _pl = document.createElement('span');
			_pl.className = 'tn-im-timer-locked';
			_pl.innerHTML = '<i class="fas fa-pause-circle"></i> Paused: resume to record fights';
			timerBar.appendChild(_pl);
		} else {
			// Clock ended on a bracket that is running again (reopened): add time to go on.
			timerDisplay.className = 'tn-im-timer-display expired';
			timerDisplay.textContent = 'TIME UP';
			if (_isOrg) timerBar.appendChild(_btn('add', '+1m', function(b) { _op('addtime', b, { Seconds: 60 }); }, 'Adds a minute; the clock waits paused until you resume'));
			if (_isOrg) timerBar.appendChild(_btn('start', '<i class="fas fa-redo"></i> Reset clock', function(b) { _op('reset', b); }, 'Back to full time; recorded fights are kept'));
			if (_isOrg) timerBar.appendChild(_btn('end', '<i class="fas fa-flag-checkered"></i> Finish', function() { window.tnIronmanFinish(bracketId); }));
			var _tl = document.createElement('span');
			_tl.className = 'tn-im-timer-locked';
			_tl.innerHTML = '<i class="fas fa-lock"></i> Add time to record more fights';
			timerBar.appendChild(_tl);
		}
		container.appendChild(timerBar);

		// Live tick: count down from the shared clock; at zero give a short grace to finish
		// recording, then one device tells the server time is up (it finalizes).
		if (window['_tnTimerInterval_' + bracketId]) clearInterval(window['_tnTimerInterval_' + bracketId]);
		if (_timer && _tState === 'running' && !_imDone) {
			var _wasGrace = _inGrace;
			window['_tnTimerInterval_' + bracketId] = setInterval(function() {
				if (!timerDisplay.isConnected) { clearInterval(window['_tnTimerInterval_' + bracketId]); return; }
				var rem = window.tnIronmanRemaining(_timer);
				if (rem > 0) {
					timerDisplay.textContent = _fmtTime(rem);
					timerBar.classList.toggle('warning', rem <= 15);
					return;
				}
				if (!_wasGrace) { _wasGrace = true; tnRenderBracketViz(bracketId); return; }
				if (rem + _graceSec > 0) { timerDisplay.textContent = 'FINISH RECORDING ' + _fmtTime(_graceSec + rem); return; }
				clearInterval(window['_tnTimerInterval_' + bracketId]);
				timerDisplay.textContent = 'ENDED';
				timerDisplay.className = 'tn-im-timer-display expired';
				container.querySelectorAll('.tn-im-card-btn').forEach(function(b) { b.classList.remove('tn-im-card-btn'); b.onclick = null; b.style.opacity = '0.45'; });
				container.querySelectorAll('.tn-im-qe-input').forEach(function(el) { el.disabled = true; });
				if (_isReeve) window.tnIronmanTimerOp(bracketId, 'expire', null, null, true);
				else setTimeout(function() { tnRefreshAndRender(bracketId); }, 4000);
			}, 500);
		}

		// ── Finished: champion and places from the server standings (GetStandings), the
		// same rows as the card, Standings tab and export. Ring kings are only who held a
		// ring last, not the result, so a finished ironman shows no crowns.
		if (_imDone) {
			var _srvI = window.tnServerStandings(bracketId);
			var _plI = _srvI ? window.tnPlacedRows(_srvI) : [];
			var _chI = _plI.filter(function(r) { return parseInt(r.Rank, 10) === 1; });
			if (_chI.length) {
				var _nmI = function(r) { var pp = pMap[r.ParticipantId] || null; return (pp && (pp.Alias || pp.Persona)) || r.Alias || '?'; };
				var _cbI = document.createElement('div');
				_cbI.className = 'tn-bv-champion-banner tn-im-champion';
				var _rnI = {};
				_plI.forEach(function(r) { var k = parseInt(r.Rank, 10); _rnI[k] = (_rnI[k] || 0) + 1; });
				var _podI = '';
				_plI.forEach(function(r) {
					var k = parseInt(r.Rank, 10);
					if (k > 4) return;
					_podI += '<div class="tn-bv-podium-card tn-bv-podium-' + ['', '1st', '2nd', '3rd', '4th'][k] + '"><span class="tn-bv-podium-num">' + (_rnI[k] > 1 ? 'T-' : '') + tnOrdinal(k) + '</span> '
						+ tnEscHtml(_nmI(r)) + ' <span class="tn-bv-podium-sub">(' + (parseInt(r.Wins, 10) || 0) + ' win' + ((parseInt(r.Wins, 10) || 0) === 1 ? '' : 's') + ')</span></div>';
				});
				_cbI.innerHTML = '<div class="tn-bv-champion-crown"><i class="fas fa-trophy" style="color:#744210;font-size:28px"></i></div>'
					+ '<div class="tn-bv-champion-info"><div class="tn-bv-champion-label">' + (_chI.length > 1 ? 'Joint Champions' : 'Champion') + '</div>'
					+ '<div class="tn-bv-champion-name">' + tnEscHtml(_chI.map(_nmI).join(', ')) + '</div></div>'
					+ '<div class="tn-bv-podium">' + _podI + '</div>';
				container.appendChild(_cbI);
			} else if (!_srvI) {
				var _wI = document.createElement('div');
				_wI.className = 'tn-rr-std-wait tn-muted';
				_wI.textContent = 'Updating standings\u2026';
				container.appendChild(_wI);
			}
		}

		// ── Determine ring count ──
		var ringCount = Math.max(1, Math.min(8, parseInt(
			(TnConfig.bracketData[bracketId] && TnConfig.bracketData[bracketId].Bracket &&
			 TnConfig.bracketData[bracketId].Bracket.Rings) || 1
		) || 1)); // inner || 1 guards against parseInt returning NaN

		// ── Holder of each ring — single pass, results cached ──
		// ringKings[rn] = the fighter holding ring rn (0 = open: no fight yet, or its holder
		// left it); allKingRing[pid] = the ring pid holds. A holder can't fight on another ring.
		var ringStats  = {};
		var ringKings  = {};
		var allKingRing = {}; // pid => ring they hold
		for (var ringIdx = 1; ringIdx <= ringCount; ringIdx++) {
			var _rs = computeIronmanStats(completed, ringIdx, _imVac, _imOutNow);
			ringStats[ringIdx] = _rs;
			var _realKingId = _rs.currentKingId;
			// A withdrawn / disqualified fighter holds no ring: the crown drops.
			if (_realKingId && pMap[_realKingId] && _imOut(pMap[_realKingId])) _realKingId = 0;
			if (_realKingId) allKingRing[_realKingId] = ringIdx;
			ringKings[ringIdx] = _realKingId;
		}

		// Build pNumMap once (shared across rings)
		var pNumMap = {};
		participants.forEach(function(participant) {
			var num = parseInt(participant.ParticipantNumber) || parseInt(participant.Seed) || 0;
			if (!num) return;
			var pid = parseInt(participant.ParticipantId) || 0;
			if (pNumMap[num] !== undefined && pNumMap[num] !== pid) {
				console.warn('Ironman QE collision at number ' + num + '; participants ' + pNumMap[num] + ' and ' + pid);
				return; // keep the first participant assigned to this number
			}
			pNumMap[num] = pid;
		});

		// ── Rings wrapper ──
		var ringsWrap = document.createElement('div');
		ringsWrap.className = 'tn-im-rings-wrap';
		ringsWrap.dataset.bid = bracketId;
		container.appendChild(ringsWrap);

		// ── Render each ring ──
		for (var ringNum = 1; ringNum <= ringCount; ringNum++) {
			(function(rNum) {
				var rStats     = ringStats[rNum]; // reuse cached stats from pre-pass
				var kingId     = _imDone ? 0 : ringKings[rNum]; // no crowns once it is finished
				var rCompleted = completed.filter(function(m){ return (parseInt(m.RingNumber)||1) === rNum; });
				var fightNum   = rCompleted.length + 1;
				var ringColor  = TN_RING_COLORS[rNum] || '#718096';

				// Ring container
				var ringDiv = document.createElement('div');
				ringDiv.className = 'tn-im-ring';
				ringDiv.style.borderColor = ringColor;
				ringDiv.dataset.ring = rNum;

				// Ring header: label + fight# + king badge
				var rHeader = document.createElement('div');
				rHeader.className = 'tn-im-ring-header';

				if (ringCount > 1) {
					var rLabel = document.createElement('span');
					rLabel.className = 'tn-im-ring-label';
					rLabel.style.cssText = 'background:' + ringColor + ';color:#fff;font-size:12px;font-weight:800;text-transform:uppercase;letter-spacing:0.8px;border-radius:6px;padding:3px 10px;';
					rLabel.textContent = 'Ring ' + rNum;
					rHeader.appendChild(rLabel);
				}

				var fightNumBadge = document.createElement('div');
				fightNumBadge.className = 'tn-im-fight-num';
				fightNumBadge.textContent = _imDone ? (rCompleted.length + ' fight' + (rCompleted.length === 1 ? '' : 's')) : 'Fight #' + fightNum;
				rHeader.appendChild(fightNumBadge);

				// Quick-entry inline in header (between fight# and king badge)
				var qeInput = null;
				if (TnConfig.canRecordResult && participants.length > 0 && _timerUnlocked) {
					var qeWrap = document.createElement('div');
					qeWrap.className = 'tn-im-qe-wrap';
					qeWrap.style.marginBottom = '0';
					if (ringCount > 1) qeWrap.style.borderColor = ringColor;

					var qeLabel = document.createElement('span');
					qeLabel.className = 'tn-im-qe-label';
					qeLabel.textContent = ringCount > 1 ? 'Ring ' + rNum + ' Winner #' : 'Winner #';
					qeWrap.appendChild(qeLabel);

					qeInput = document.createElement('input');
					qeInput.type = 'text';
					qeInput.inputMode = 'numeric';
					qeInput.className = 'tn-im-qe-input';
					qeInput.placeholder = '\u2014';
					qeInput.setAttribute('aria-label', 'Winner\u2019s player number');
					qeInput.autocomplete = 'off';
					qeWrap.appendChild(qeInput);

					var qeStatus = document.createElement('span');
					qeStatus.className = 'tn-im-qe-status';
					qeWrap.appendChild(qeStatus);

					// What the scorer is typing survives a repaint (another ring's fight, a peer's
					// change): the number, the caret, focus and the status line are kept per ring,
					// so "1" + repaint + "2" is still #12, never #2.
					var _qeKey = bracketId + '_' + rNum;
					var _qeDrafts = (window._tnImQeDraft = window._tnImQeDraft || {});
					var _qeD = _qeDrafts[_qeKey] || (_qeDrafts[_qeKey] = {});
					qeInput.setAttribute('data-qe-key', _qeKey);
					qeStatus.setAttribute('data-qe-status', _qeKey);
					if (_qeD.value) qeInput.value = _qeD.value;
					if (_qeD.busy > 0) { qeStatus.className = 'tn-im-qe-status'; qeStatus.textContent = 'Recording\u2026'; }
					else if (_qeD.st && Date.now() - _qeD.st.t < 120000) { qeStatus.className = _qeD.st.cls; qeStatus.textContent = _qeD.st.text; }
					(function(inp, d, key) {
						var save = function() { d.value = inp.value; try { d.s = inp.selectionStart; d.e = inp.selectionEnd; } catch (e2) {} };
						['input', 'keyup', 'click', 'select'].forEach(function(ev) { inp.addEventListener(ev, save); });
						inp.addEventListener('focus', function() { save(); d.focused = true; window._tnImQeFocusKey = key; });
						inp.addEventListener('blur', function() {
							// A repaint removes the focused input: that is not the scorer leaving it.
							setTimeout(function() {
								if (inp.isConnected && document.activeElement !== inp) { d.focused = false; if (window._tnImQeFocusKey === key) window._tnImQeFocusKey = null; }
							}, 0);
						});
					})(qeInput, _qeD, _qeKey);

					// Show last winner for this ring after re-render
					var lastWinKey = '_tnLastWinner_' + bracketId + '_r' + rNum;
					if (window[lastWinKey]) {
						qeStatus.className = 'tn-im-qe-status ok';
						qeStatus.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i> ' + tnEsc(window[lastWinKey]) + ' — Fight #' + rCompleted.length + ' recorded';
						window[lastWinKey] = null;
						_qeD.st = null;
					}

					qeInput.addEventListener('keydown', (function(ringN, statusEl0, inputEl0, qd, qkey) {
						// The ring's input and status as they are now (a repaint replaces them).
						var cur = function() {
							var i = document.querySelector('.tn-im-qe-input[data-qe-key="' + qkey + '"]');
							var st = document.querySelector('[data-qe-status="' + qkey + '"]');
							return { input: (i && i.isConnected) ? i : inputEl0, status: (st && st.isConnected) ? st : statusEl0 };
						};
						var say = function(cls, text) {
							var c = cur();
							c.status.className = 'tn-im-qe-status' + (cls ? ' ' + cls : '');
							c.status.textContent = text;
							qd.st = cls === 'err' ? { cls: c.status.className, text: text, t: Date.now() } : null;
						};
						return function(e) {
							if (e.key !== 'Enter') return;
							e.preventDefault();
							var inputEl = e.currentTarget || inputEl0;
							var typed = inputEl.value;
							inputEl.value = '';
							qd.value = '';
							var pick = window.TnIronman.typedWinner(typed, {
								ring: ringN,
								numbers: pNumMap,
								statusOf: function(pid) { return (pMap[pid] && _imOut(pMap[pid])) ? String(pMap[pid].Status).toLowerCase() : ''; },
								ringHeldBy: function(pid) { return allKingRing[pid] || 0; }
							});
							if (pick.err) {
								say('err', pick.err);
								inputEl.focus();
								return;
							}
							var num = pick.num, winnerId = pick.pid;
							var winnerName = pMap[winnerId] ? (pMap[winnerId].Alias || pMap[winnerId].Persona || '#' + num) : '#' + num;
							// Never blocks: the box stays open for the next number while this one saves
							// (queued behind the ring's save in flight, if any).
							say('', 'Recording #' + num + ' ' + winnerName + '\u2026');
							qd.busy = (qd.busy || 0) + 1;
							inputEl.focus();
							window.tnIronmanRecord(bracketId, ringN, winnerId, {
								onDone: function(d) {
									qd.busy = Math.max(0, qd.busy - 1);
									var c = cur();
									if (!d || d.status !== 0) {
										say('err', (d && d.error) || 'Error');
										if (!c.input.value) c.input.focus();
										return;
									}
									qd.st = null;
									tnIronmanApplyWin(bracketId, d, ringN, winnerName, c.status);
								},
								onLost: function(err) {
									qd.busy = Math.max(0, qd.busy - 1);
									if (err && err.tnSettled) { say('ok', '#' + num + ' ' + winnerName + ' was saved'); window.tnResync({ bids: bracketId }); return; }
									// A retry before the ring updates reuses the request id, so a save that
									// did land is not recorded twice (tnIronmanSend); once it updates, check it.
									say('err', 'No reply from the server: #' + num + ' may or may not have saved. The ring updates when the server answers: check its last fight before entering ' + num + ' again.');
									window.tnResync({ bids: bracketId });
								}
							});
						};
					})(rNum, qeStatus, qeInput, _qeD, _qeKey));

					rHeader.appendChild(qeWrap);
				}

				if (!kingId && !_imDone) {
					// Nobody holds this ring yet (or its holder left): no placeholder king.
					var ob = document.createElement('div');
					ob.className = 'tn-im-king-badge tn-im-ring-open';
					ob.innerHTML = '<span class="tn-im-king-badge-label">' + (ringCount > 1 ? 'Ring ' + rNum + ' open' : 'Ring open') + '</span>'
						+ '<span class="tn-im-king-badge-name">' + (rCompleted.length ? 'its holder left' : 'the first winner holds it') + '</span>';
					rHeader.appendChild(ob);
				}
				if (kingId && pMap[kingId]) {
					var kName = pMap[kingId].Alias || pMap[kingId].Persona || '?';
					var kb = document.createElement('div');
					kb.className = 'tn-im-king-badge';
					kb.innerHTML = '<i class="fas fa-crown tn-im-king-badge-crown"></i>'
						+ '<span class="tn-im-king-badge-label">' + (ringCount > 1 ? 'King of Ring ' + rNum : 'King') + '</span>'
						+ '<span class="tn-im-king-badge-name">' + tnEsc(kName) + '</span>'
						+ ((globalStats.streak[kingId] || 0) > 1
							? '<span class="tn-im-king-badge-streak">' + (globalStats.streak[kingId] || 0) + '</span>'
							: '');
					rHeader.appendChild(kb);
				}
				ringDiv.appendChild(rHeader);
				// Focus: back where the scorer was typing (with the caret), else ring 1's
				// quick entry when nothing else has focus. A microtask runs before the next
				// key press, so no keystroke is lost to the input this repaint removed.
				if (qeInput) (function(inp, key, rn) {
					var run = function() {
						if (!inp.isConnected) return;
						var d = (window._tnImQeDraft || {})[key] || {};
						var ae = document.activeElement;
						var aeFree = !ae || ae === document.body || !ae.isConnected;
						if (window._tnImQeFocusKey === key && d.focused) {
							if (ae !== inp && (aeFree || (ae.classList && ae.classList.contains('tn-im-qe-input')))) {
								inp.focus();
								try { var L = inp.value.length; inp.setSelectionRange(d.s == null ? L : Math.min(d.s, L), d.e == null ? L : Math.min(d.e, L)); } catch (e3) {}
							}
						} else if (rn === 1 && !window._tnImQeFocusKey && aeFree) {
							inp.focus();
						}
					};
					if (window.queueMicrotask) queueMicrotask(run); else Promise.resolve().then(run);
				})(qeInput, _qeKey, rNum);

				// Fighter grid
				var grid = document.createElement('div');
				grid.className = 'tn-im-grid';

				seedSorted.forEach(function(participant, idx) {
					var pid    = parseInt(participant.ParticipantId) || 0;
					var name   = participant.Alias || participant.Persona || '?';
					var wins   = globalStats.wins[pid] || 0;
					var streak = globalStats.streak[pid] || 0;
					var isKing = (pid === kingId);
					var color  = tnAvatarColor(pid);
					var seedNum = parseInt(participant.ParticipantNumber) || parseInt(participant.Seed) || (idx + 1);

					// Blocked if this person is king of a DIFFERENT ring
					var isKingElsewhere = (!isKing && allKingRing[pid] !== undefined);
					var _pOut = _imOut(participant);

					var card = document.createElement('div');
					card.dataset.pid = pid;
					card.className = 'tn-im-card'
						+ (isKing ? ' tn-im-card-king' : '')
						+ (isKingElsewhere ? ' tn-im-card-blocked' : '')
						+ (_pOut ? ' tn-im-card-out' : '');
					if (isKing) card.style.borderColor = ringColor;
					if (tnImSending(bracketId, rNum, pid, 0)) card.classList.add('tn-im-card-sending'); // a save still queued
					card.innerHTML = (isKing ? '<i class="fas fa-crown tn-im-card-crown"></i>' : '')
						+ (isKingElsewhere ? '<i class="tn-muted fas fa-shield-alt tn-im-card-crown" data-tip="King of Ring ' + allKingRing[pid] + '"></i>' : '')
						+ '<div class="tn-im-avatar" style="background:' + color + '">' + seedNum + '</div>'
						+ '<div class="tn-im-card-name">' + tnEsc(name) + (_pOut ? ' <span class="tn-pstatus-pill tn-pstatus-pill-' + String(participant.Status).toLowerCase() + '" data-tip="' + (String(participant.Status).toLowerCase() === 'withdrawn' ? 'Withdrawn' : 'Disqualified') + ': set back to Active on the Brackets tab to record their fights">' + (String(participant.Status).toLowerCase() === 'withdrawn' ? 'WD' : 'DQ') + '</span>' : '') + '</div>'
						+ '<div class="tn-im-card-wins"><i class="fas fa-trophy"></i> ' + wins + '</div>'
						+ (streak >= 2 ? '<div class="tn-im-card-streak"><i class="fas fa-link"></i> ' + streak + '</div>' : '');

					if (TnConfig.canRecordResult && pid && _timerUnlocked && !isKingElsewhere && !_pOut) {
						card.classList.add('tn-im-card-btn');
						card.setAttribute('role', 'button');
						card.tabIndex = 0;
						card.setAttribute('data-tn-keyclick', '');
						card.setAttribute('aria-label', name + ' wins this fight (' + wins + (wins === 1 ? ' win' : ' wins') + ' so far)');
						(function(winnerId, ringN) {
							// One tap records. Nothing is disabled while it saves: the next tap is
							// taken at once (window.tnIronmanRecord queues it behind this ring's save).
							card.onclick = function() {
								if (window.tnIronmanPad().bounce(bracketId + '_' + ringN, winnerId, Date.now())) return; // a finger bounce
								tnImSending(bracketId, ringN, winnerId, 1, card);
								window.tnIronmanRecord(bracketId, ringN, winnerId, {
									onDone: function(d) {
										tnImSending(bracketId, ringN, winnerId, -1, card);
										if (!d || d.status !== 0) {
											// One message and one repaint for every tap refused in a row
											// (a stale refusal is noted by tnIronmanSend).
											if (!(d && d.stale)) window.tnIronmanRefusedNote(bracketId, ringN, winnerId, d);
											return;
										}
										tnIronmanApplyWin(bracketId, d, ringN, null, null);
									},
									onLost: function(err) {
										tnImSending(bracketId, ringN, winnerId, -1, card);
										if (err && err.tnSettled) { window.tnResync({ bids: bracketId }); return; }
										window.tnToast('No reply from the server: that fight may or may not have saved. The ring updates when the server answers: check its last fight before tapping again.', 8000, { assertive: true });
										window.tnResync({ bids: bracketId });
									}
								});
							};
						})(pid, rNum);
					}
					grid.appendChild(card);
				});
				ringDiv.appendChild(grid);

				// Per-ring fight history
				if (rCompleted.length > 0) {
					tnIronmanHistoryNodes(rCompleted, pMap, ringCount, rNum, bracketId).forEach(function(n) { ringDiv.appendChild(n); });
				}

				ringsWrap.appendChild(ringDiv);
			})(ringNum);
		}
	}

	// ── Cross-table matrix view (Round Robin) ──
	function renderMatrixView(container, matches, pMap) {
		var participants = Object.keys(pMap).map(function(id) { return pMap[id]; });
		participants.sort(function(a, b) {
			var seedA = parseInt(a.Seed, 10) || 9999;
			var seedB = parseInt(b.Seed, 10) || 9999;
			if (seedA !== seedB) return seedA - seedB;
			var nameA = (a.Alias || a.Persona || '').toLowerCase();
			var nameB = (b.Alias || b.Persona || '').toLowerCase();
			return nameA < nameB ? -1 : nameA > nameB ? 1 : 0;
		});

		// Regular results and tiebreaker results are kept apart: a tiebreaker never
		// replaces the regular result in a cell, it is shown beside it. Voided matches
		// (annulled) do not count and are not shown as results.
		var matchLookup = {}, tbLookup = {};
		matches.forEach(function(match) {
			if (!(parseInt(match.Participant1Id) > 0 && parseInt(match.Participant2Id) > 0)) return;
			if (match.Voided && match.Voided !== '0') return;
			var lk = match.BracketSide === 'tiebreaker' ? tbLookup : matchLookup;
			lk[match.Participant1Id + '-' + match.Participant2Id] = match;
			lk[match.Participant2Id + '-' + match.Participant1Id] = match;
		});

		function displayName(p) { return p.Alias || p.Persona || 'Unknown'; }
		function truncate(str, max) { return str.length <= max ? str : str.substring(0, max) + '\u2026'; }

		function makeAvatar(pid, small) {
			var av = document.createElement('span');
			av.className = small ? 'tn-rr-mx-avatar tn-rr-mx-avatar-sm' : 'tn-rr-mx-avatar';
			av.style.backgroundColor = tnAvatarColor(pid);
			av.textContent = tnInitials(displayName(pMap[pid]));
			return av;
		}

		function boutScore(match, playerId) {
			if (!match.Bouts) return null;
			try {
				var bouts = JSON.parse(match.Bouts);
				if (!Array.isArray(bouts) || bouts.length === 0) return null;
				var isP1 = String(match.Participant1Id) === String(playerId);
				var wins = 0, losses = 0;
				bouts.forEach(function(b) {
					if (isP1) { if (b === '1') wins++; else if (b === '2') losses++; }
					else { if (b === '2') wins++; else if (b === '1') losses++; }
				});
				return wins + '-' + losses;
			} catch(e) { return null; }
		}

		// Unplayed pairings say when they are scheduled; unpaired cells (Swiss pairs
		// only some fighters) stay blank instead of reading "vs".
		function cellResult(match, rowPlayerId) {
			if (!match) return { code: 'none', label: '' };
			if (!match.Result) return { code: 'pending', label: 'Rd ' + (parseInt(match.Round, 10) || '?') };
			var result = match.Result;
			var isP1 = String(match.Participant1Id) === String(rowPlayerId);
			var side = tnWinnerSide(result);
			if (side) return (side === 1) === isP1 ? { code: 'win', label: 'W' } : { code: 'loss', label: 'L' };
			if (result === 'tie') return { code: 'tie', label: 'T' };
			return { code: 'pending', label: 'Rd ' + (parseInt(match.Round, 10) || '?') };
		}
		var _mxBid = (matches[0] && matches[0].BracketId) || (participants[0] && participants[0].BracketId);
		var _mxBd = TnConfig.bracketData[_mxBid];
		var _isSwissMx = !!(_mxBd && _mxBd.Bracket && _mxBd.Bracket.Method === 'swiss');
		// Running record per row (W-L-T), so the grid answers "how is each fighter doing".
		var _rec = {};
		participants.forEach(function(p) { _rec[p.ParticipantId] = { w: 0, l: 0, t: 0 }; });
		matches.forEach(function(m) {
			if (!m.Result || (m.Voided && m.Voided !== '0') || m.BracketSide === 'tiebreaker') return;
			var a = m.Participant1Id, b = m.Participant2Id, sd = tnWinnerSide(m.Result);
			// Swiss: a bye is a win in the record, as in the standings (3-0, not 2-0).
			if (_isSwissMx && (!(parseInt(a, 10) > 0) || !(parseInt(b, 10) > 0))) {
				if (parseInt(a, 10) > 0 && _rec[a] && sd === 1) _rec[a].w++;
				else if (parseInt(b, 10) > 0 && _rec[b] && sd === 2) _rec[b].w++;
				return;
			}
			if (!_rec[a] || !_rec[b]) return;
			if (m.Result === 'tie') { _rec[a].t++; _rec[b].t++; }
			else if (sd === 1) { _rec[a].w++; _rec[b].l++; }
			else if (sd === 2) { _rec[b].w++; _rec[a].l++; }
		});

		var wrap = document.createElement('div');
		wrap.className = 'tn-rr-matrix-wrap';
		var table = document.createElement('table');
		table.className = 'tn-rr-matrix';

		var thead = document.createElement('thead');
		var headerRow = document.createElement('tr');
		var cornerTh = document.createElement('th');
		cornerTh.className = 'tn-rr-mx-corner';
		headerRow.appendChild(cornerTh);

		participants.forEach(function(p) {
			var th = document.createElement('th');
			th.className = 'tn-rr-mx-col-header';
			th.appendChild(makeAvatar(p.ParticipantId, true));
			var nameSpan = document.createElement('span');
			// Narrow columns carry the name set sideways, readable without hovering.
			nameSpan.className = 'tn-rr-mx-col-name';
			nameSpan.textContent = displayName(p);
			th.setAttribute('scope', 'col');
			th.setAttribute('aria-label', displayName(p));
			th.appendChild(nameSpan);
			headerRow.appendChild(th);
		});
		var recTh = document.createElement('th');
		recTh.className = 'tn-rr-mx-rec-col';
		recTh.setAttribute('scope', 'col');
		recTh.textContent = 'W-L-T';
		headerRow.appendChild(recTh);
		thead.appendChild(headerRow);
		table.appendChild(thead);

		var tbody = document.createElement('tbody');
		participants.forEach(function(rowP) {
			var row = document.createElement('tr');
			row.dataset.pid = rowP.ParticipantId;

			var rowTh = document.createElement('th');
			rowTh.className = 'tn-rr-mx-player-col';
			rowTh.appendChild(makeAvatar(rowP.ParticipantId, false));
			var rowNameSpan = document.createElement('span');
			rowNameSpan.className = 'tn-rr-mx-player-name';
			rowNameSpan.textContent = displayName(rowP);
			rowTh.appendChild(rowNameSpan);
			row.appendChild(rowTh);

			participants.forEach(function(colP) {
				var td = document.createElement('td');
				if (String(rowP.ParticipantId) === String(colP.ParticipantId)) {
					td.className = 'tn-rr-mx-self';
					td.textContent = '\u2014';
				} else {
					var key = rowP.ParticipantId + '-' + colP.ParticipantId;
					var matchObj = matchLookup[key] || null;
					var res = cellResult(matchObj, rowP.ParticipantId);
					td.className = 'tn-rr-mx-' + res.code;

					var resultSpan = document.createElement('span');
					resultSpan.className = 'tn-rr-mx-result';
					resultSpan.textContent = res.label;
					td.appendChild(resultSpan);

					var tbObj = tbLookup[key] || null;
					if (tbObj && tbObj.Result) {
						var tbr = cellResult(tbObj, rowP.ParticipantId);
						var tbSpan = document.createElement('span');
						tbSpan.className = 'tn-rr-mx-tb tn-rr-mx-tb-' + tbr.code;
						tbSpan.textContent = 'TB ' + tbr.label;
						tbSpan.setAttribute('data-tip', 'Tiebreaker match result (the regular result stays in the cell)');
						td.appendChild(tbSpan);
					}
					if (matchObj && res.code !== 'pending') {
						var bs = boutScore(matchObj, rowP.ParticipantId);
						if (bs) {
							var boutSpan = document.createElement('span');
							boutSpan.className = 'tn-rr-mx-bouts';
							boutSpan.textContent = bs;
							td.appendChild(boutSpan);
						}
					}

					if (TnConfig.canRecordResult && matchObj && matchObj.Participant1Id && matchObj.Participant2Id
						&& !(matchObj.Voided && matchObj.Voided !== '0' && parseInt(matchObj.Voided, 10) !== 0)) {
						td.classList.add('tn-rr-mx-cell-clickable');
						(function(mObj) {
							td.addEventListener('click', function() {
								tnOpenRecordResult(mObj, pMap[mObj.Participant1Id], pMap[mObj.Participant2Id]);
							});
						})(matchObj);
					}
				}
				row.appendChild(td);
			});
			var recTd = document.createElement('td');
			recTd.className = 'tn-rr-mx-rec';
			var rr = _rec[rowP.ParticipantId] || { w: 0, l: 0, t: 0 };
			recTd.textContent = rr.w + '-' + rr.l + '-' + rr.t;
			row.appendChild(recTd);
			tbody.appendChild(row);
		});
		table.appendChild(tbody);
		var mxKey = document.createElement('p');
		mxKey.className = 'tn-rr-mx-key';
		mxKey.innerHTML = 'Read across: each row is one fighter\u2019s result against the column\u2019s fighter. <strong>W</strong> won, <strong>L</strong> lost, <strong>T</strong> tie, <strong>Rd&nbsp;N</strong> not fought yet (scheduled for round N).' + (Object.keys(tbLookup).length ? ' <strong>TB</strong> marks a tiebreaker result; W-L-T counts regular matches only.' : '')
			+ (_isSwissMx ? ' Swiss pairs fighters with similar records, so most pairs never meet; their cells stay blank. A bye counts as a win in W-L-T, as in the standings.' : '');
		container.appendChild(mxKey);
		wrap.appendChild(table);
		container.appendChild(wrap);
	}

	// ── Enhanced standings table (Round Robin) ──
	// Shared W/L/T/played tally for a round-robin bracket. Returns
	// { stats: {pid -> {w,l,t,played}}, completedMatches: n }.
	function computeRRStats(matches, pids) {
		var stats = {};
		pids.forEach(function(pid) { stats[pid] = { w: 0, l: 0, t: 0, played: 0 }; });
		var completedMatches = 0;
		matches.forEach(function(m) {
			if (!m.Result || m.Result === '' || (m.Voided && m.Voided !== '0')) return;
			if (parseInt(m.Counts, 10) > 0) completedMatches++;
			// Tiebreaker matches only split a tie; they are not part of a fighter's record
			// (same rule as the server standings).
			if (m.BracketSide === 'tiebreaker') return;
			var p1 = String(m.Participant1Id), p2 = String(m.Participant2Id);
			if (stats[p1]) stats[p1].played++;
			if (stats[p2]) stats[p2].played++;
			var side = tnWinnerSide(m.Result);
			if (side === 1) {
				if (stats[p1]) stats[p1].w++;
				if (stats[p2]) stats[p2].l++;
			} else if (side === 2) {
				if (stats[p2]) stats[p2].w++;
				if (stats[p1]) stats[p1].l++;
			} else if (m.Result === 'tie') {
				if (stats[p1]) stats[p1].t++;
				if (stats[p2]) stats[p2].t++;
			}
		});
		return { stats: stats, completedMatches: completedMatches };
	}

	// Match total for the RR/Swiss progress readouts: the server's Counts flag
	// (tnMatchCounts), so byes, voids and the bye seat of a Swiss round never count
	// and Swiss rounds still to be paired already do.
	function rrMatchTotal(matches) {
		return tnMatchCounts(matches).total;
	}

	function renderEnhancedStandings(container, matches, pMap, onPlayerClick, precomputed, bracketId) {
		var pids = Object.keys(pMap);
		var totalPossible = rrMatchTotal(matches, pids, bracketId);
		var maxMatchesPerPlayer = pids.length > 1 ? pids.length - 1 : 0;
		var _bdS = bracketId != null ? TnConfig.bracketData[bracketId] : null;
		// Swiss: the generator writes every round up front, so the last drawn round is the total.
		if (_bdS && _bdS.Bracket && _bdS.Bracket.Method === 'swiss') maxMatchesPerPlayer = matches.reduce(function(n, m) { return (m.BracketSide || 'winners') === 'winners' ? Math.max(n, parseInt(m.Round, 10) || 0) : n; }, 0);
		var _rr = precomputed || computeRRStats(matches, pids);
		var stats = _rr.stats;
		var completedMatches = _rr.completedMatches;

		// Ranks, records and tiebreaks come from the server standings (GetStandings);
		// the client only adds the per-fighter progress count.
		var _srvRows = window.tnServerStandings(bracketId);
		if (!_srvRows) {
			var _wait = document.createElement('div');
			_wait.className = 'tn-rr-std-wait tn-muted';
			_wait.textContent = 'Updating standings\u2026';
			container.appendChild(_wait);
			return null;
		}
		var _isSwissStd = !!(_bdS && _bdS.Bracket && _bdS.Bracket.Method === 'swiss');
		var rows = [];
		_srvRows.forEach(function(r) {
			var pid = String(r.ParticipantId);
			if (!pMap[pid]) return;
			var s = stats[pid] || { w: 0, l: 0, t: 0, played: 0 };
			var w = parseInt(r.Wins, 10) || 0, l = parseInt(r.Losses, 10) || 0, t = parseInt(r.Ties, 10) || 0;
			var dec = w + l + t;
			rows.push({
				p: pid, w: w, l: l, t: t, byes: parseInt(r.Byes, 10) || 0, played: s.played,
				pts: (r.Points != null ? Number(r.Points) : (w * 3 + t)),
				pct: dec > 0 ? ((w + 0.5 * t) / dec) : null,
				rank: parseInt(r.Rank, 10) || 0,
				placed: r.Placed !== false && (parseInt(r.Rank, 10) || 0) > 0,
				status: String(r.Status || 'active').toLowerCase(),
				bh: r.Buchholz, sb: r.SonnebornBerger, tbp: parseInt(r.TiebreakPoints, 10) || 0,
				totalPossible: Math.max(maxMatchesPerPlayer, s.played)
			});
		});
		var _anyTbp = rows.some(function(r) { return r.tbp > 0; });
		var _rankCount = {};
		rows.forEach(function(r) { if (r.placed) _rankCount[r.rank] = (_rankCount[r.rank] || 0) + 1; });

		var table = document.createElement('table');
		table.className = 'tn-rr-standings-enhanced';

		var caption = document.createElement('caption');
		caption.innerHTML = '<span style="font-weight:bold">Standings</span><span class="tn-rr-std-caption-progress">' + completedMatches + '/' + totalPossible + ' matches played</span>';
		table.appendChild(caption);

		var thead = document.createElement('thead');
		var hRow = document.createElement('tr');
		var _cols = ['Rank','Player','W','L','T','Pts'];
		if (_isSwissStd) _cols.push('Buch', 'SB');
		if (_anyTbp) _cols.push('TB');
		_cols.push('Win%','Progress');
		var _colTips = { Buch: 'Buchholz: the match points of everyone this fighter met', SB: 'Sonneborn-Berger: points of the opponents beaten, plus half for opponents drawn', TB: 'Tiebreaker match points (only used to split a tie)', Pts: '3 per win, 1 per tie' + (_isSwissStd ? ', a bye counts as a win' : '') };
		_cols.forEach(function(col) {
			var th = document.createElement('th');
			th.textContent = col;
			th.className = 'tn-rr-std-col-' + col.toLowerCase().replace('%','pct');
			if (_colTips[col]) { th.setAttribute('data-tip', _colTips[col]); th.setAttribute('scope', 'col'); }
			hRow.appendChild(th);
		});
		thead.appendChild(hRow);
		table.appendChild(thead);

		var tbody = document.createElement('tbody');
		tbody.className = 'tn-rr-std-clickable';
		var activePlayerId = null;
		var rowEls = {};

		rows.forEach(function(row) {
			var tr = document.createElement('tr');
			tr.dataset.participantId = row.p;
			rowEls[row.p] = tr;

			tr.addEventListener('click', function() {
				if (activePlayerId === row.p) {
					tr.classList.remove('tn-rr-std-active');
					activePlayerId = null;
					if (onPlayerClick) onPlayerClick(null);
				} else {
					if (activePlayerId && rowEls[activePlayerId]) rowEls[activePlayerId].classList.remove('tn-rr-std-active');
					tr.classList.add('tn-rr-std-active');
					activePlayerId = row.p;
					if (onPlayerClick) onPlayerClick(row.p);
				}
			});

			// Rank
			var tdRank = document.createElement('td');
			tdRank.className = 'tn-rr-std-rank';
			// Tied rows share a rank, so they share a medal; the number stays visible.
			// Unplaced rows (disqualified, annulled) carry no rank.
			var _tied = row.placed && (_rankCount[row.rank] || 0) > 1;
			tdRank.setAttribute('data-order', row.placed ? row.rank : 9999);
			tdRank.innerHTML = !row.placed
				? '<span class="tn-rr-std-ranknum tn-muted" data-tip="Not placed">\u2013</span>'
				: (row.rank <= 3 ? '<i class="fas fa-medal tn-rr-std-medal tn-medal-' + row.rank + '" aria-hidden="true"></i> ' : '')
				+ '<span class="tn-rr-std-ranknum">' + (_tied ? 'T-' : '') + row.rank + '</span>'
				+ (_tied ? '<span class="tn-sr-only"> (tied)</span>' : '');
			tr.appendChild(tdRank);

			// Player
			var tdPlayer = document.createElement('td');
			tdPlayer.className = 'tn-rr-std-player';
			var playerWrap = document.createElement('div');
			playerWrap.className = 'tn-rr-std-player-wrap';
			var pInfo = pMap[row.p];
			var dName = pInfo ? (pInfo.Alias || pInfo.Persona || 'Unknown') : 'Unknown';
			var avatar = document.createElement('div');
			avatar.className = 'tn-rr-std-avatar';
			avatar.style.backgroundColor = tnAvatarColor(row.p);
			avatar.textContent = tnInitials(dName);
			var nameWrap = document.createElement('div');
			nameWrap.className = 'tn-rr-std-name-wrap';
			var nameSpan = document.createElement('span');
			nameSpan.className = 'tn-rr-std-name';
			nameSpan.textContent = dName;
			if (row.status === 'withdrawn' || row.status === 'disqualified') {
				var _sp = document.createElement('span');
				_sp.className = 'tn-pstatus-pill tn-pstatus-pill-' + row.status;
				_sp.textContent = row.status === 'withdrawn' ? 'WD' : 'DQ';
				_sp.setAttribute('data-tip', row.status === 'withdrawn' ? 'Withdrawn' : 'Disqualified');
				nameSpan.appendChild(_sp);
			}
			nameWrap.appendChild(nameSpan);
			if (pInfo && pInfo.ParkName) {
				var parkSpan = document.createElement('small');
				parkSpan.className = 'tn-rr-std-park';
				parkSpan.textContent = pInfo.ParkName;
				nameWrap.appendChild(parkSpan);
			}
			playerWrap.appendChild(avatar);
			playerWrap.appendChild(nameWrap);
			tdPlayer.appendChild(playerWrap);
			tr.appendChild(tdPlayer);

			// W / L / T
			var tdW = document.createElement('td'); tdW.className = row.w ? 'tn-rr-std-w' : 'tn-rr-std-zero'; tdW.textContent = row.w; tr.appendChild(tdW);
			var tdL = document.createElement('td'); tdL.className = row.l ? 'tn-rr-std-l' : 'tn-rr-std-zero'; tdL.textContent = row.l; tr.appendChild(tdL);
			var tdT = document.createElement('td'); tdT.className = 'tn-rr-std-t'; tdT.textContent = row.t; tr.appendChild(tdT);

			// Pts
			var tdPts = document.createElement('td'); tdPts.className = 'tn-rr-std-pts'; tdPts.textContent = row.pts; tr.appendChild(tdPts);
			if (_isSwissStd) {
				var tdBh = document.createElement('td'); tdBh.className = 'tn-rr-std-buch'; tdBh.textContent = row.bh != null ? row.bh : '\u2013'; tr.appendChild(tdBh);
				var tdSb = document.createElement('td'); tdSb.className = 'tn-rr-std-sb'; tdSb.textContent = row.sb != null ? (Math.round(Number(row.sb) * 10) / 10) : '\u2013'; tr.appendChild(tdSb);
			}
			if (_anyTbp) { var tdTb = document.createElement('td'); tdTb.className = 'tn-rr-std-tb'; tdTb.textContent = row.tbp; tr.appendChild(tdTb); }

			// Win%
			var tdPct = document.createElement('td'); tdPct.className = 'tn-rr-std-winpct';
			tdPct.textContent = row.pct == null ? '\u2013' : (row.pct * 100).toFixed(1) + '%'; tr.appendChild(tdPct);

			// Progress bar
			var tdProgress = document.createElement('td');
			tdProgress.className = 'tn-rr-std-progress';
			var barOuter = document.createElement('div');
			barOuter.className = 'tn-rr-std-bar';
			var barTrack = document.createElement('div');
			barTrack.className = 'tn-rr-std-bar-track';
			var barFill = document.createElement('div');
			barFill.className = 'tn-rr-std-bar-fill';
			var barPct = row.totalPossible > 0 ? (row.played / row.totalPossible) * 100 : 0;
			barFill.style.width = barPct.toFixed(1) + '%';
			barTrack.appendChild(barFill);
			barOuter.appendChild(barTrack);
			var barText = document.createElement('span');
			barText.className = 'tn-rr-std-bar-text';
			barText.textContent = row.played + '/' + row.totalPossible;
			barOuter.appendChild(barText);
			tdProgress.appendChild(barOuter);
			tr.appendChild(tdProgress);

			tbody.appendChild(tr);
		});
		table.appendChild(tbody);
		container.appendChild(table);
		var _leg = document.createElement('p');
		_leg.className = 'tn-rr-std-legend';
		_leg.textContent = _isSwissStd
			? 'Ranked by match points (3 a win, 1 a tie, a bye counts as a win). Tiebreaks: Buchholz (opponents\u2019 points), Sonneborn-Berger, head-to-head, fought wins, then tiebreaker match points. A bye adds nothing to tiebreaks.'
			: 'Ranked by match points (3 a win, 1 a tie). Level fighters are split by fewest losses, then by tiebreaker match points; head-to-head results are not used. Fighters still level share the place.';
		container.appendChild(_leg);

		container._tnSetActivePlayer = function(pid) {
			if (activePlayerId && rowEls[activePlayerId]) rowEls[activePlayerId].classList.remove('tn-rr-std-active');
			activePlayerId = pid;
			if (pid && rowEls[pid]) rowEls[pid].classList.add('tn-rr-std-active');
		};

		return rows;
	}

	// ── Champion banner for Round Robin ──
	function renderRRChampionBanner(container, stdRows, pMap) {
		if (!stdRows || stdRows.length === 0) return;

		var banner = document.createElement('div');
		banner.className = 'tn-bv-champion-banner';

		var champRow = document.createElement('div');
		champRow.className = 'tn-bv-champion-row';
		var trophyEl = document.createElement('div');
		trophyEl.className = 'tn-bv-champion-trophy';
		trophyEl.innerHTML = '&#x1F3C6;';
		champRow.appendChild(trophyEl);

		var champInfo = document.createElement('div');
		champInfo.className = 'tn-bv-champion-info';
		var champLabel = document.createElement('div');
		champLabel.className = 'tn-bv-champion-label';
		// Declared joint winners (tiebreaker declined) share rank 1 — name them all.
		var champs = stdRows.filter(function(r) { return r.placed && r.rank === 1; });
		if (!champs.length) return;
		var joint = champs.length > 1;
		champLabel.textContent = joint ? 'Joint Champions' : 'Champion';
		champInfo.appendChild(champLabel);

		var champ = champs[0];
		var champData = joint ? null : pMap[champ.p];
		var champName = champs.map(function(r) {
			var cd = pMap[r.p];
			return cd ? (cd.Alias || cd.Persona || 'Unknown') : 'Unknown';
		}).join(', ');
		var champNameEl = document.createElement('div');
		champNameEl.className = 'tn-bv-champion-name';
		champNameEl.textContent = champName;
		champInfo.appendChild(champNameEl);

		if (champData && champData.ParkName) {
			var champPark = document.createElement('div');
			champPark.className = 'tn-bv-champion-park';
			champPark.textContent = champData.ParkName;
			champInfo.appendChild(champPark);
		}
		champRow.appendChild(champInfo);
		banner.appendChild(champRow);

		var podium = document.createElement('div');
		podium.className = 'tn-bv-podium';
		var medals = [
			{ rank: 1, cls: 'tn-bv-podium-1st', label: '1st' },
			{ rank: 2, cls: 'tn-bv-podium-2nd', label: '2nd' },
			{ rank: 3, cls: 'tn-bv-podium-3rd', label: '3rd' }
		];
		// One chip per player at each podium rank, so tied places (e.g. joint 1st)
		// all appear; tied chips are labelled 'T-1st'.
		medals.forEach(function(medal) {
			var tied = stdRows.filter(function(r) { return r.placed && r.rank === medal.rank; });
			tied.forEach(function(player) {
				var card = document.createElement('div');
				card.className = 'tn-bv-podium-card ' + medal.cls;
				var rankBadge = document.createElement('div');
				rankBadge.className = 'tn-bv-podium-rank';
				rankBadge.textContent = (tied.length > 1 ? 'T-' : '') + medal.label;
				card.appendChild(rankBadge);
				var pData = pMap[player.p];
				var pName = pData ? (pData.Alias || pData.Persona || '?') : '?';
				var av = document.createElement('div');
				av.className = 'tn-bv-podium-avatar';
				av.style.backgroundColor = tnAvatarColor(player.p);
				av.textContent = tnInitials(pName);
				card.appendChild(av);
				var nameEl = document.createElement('div');
				nameEl.className = 'tn-bv-podium-name';
				nameEl.textContent = pName;
				card.appendChild(nameEl);
				if (pData && pData.ParkName) {
					var parkEl = document.createElement('div');
					parkEl.className = 'tn-bv-podium-park';
					parkEl.textContent = pData.ParkName;
					card.appendChild(parkEl);
				}
				var statsEl = document.createElement('div');
				statsEl.className = 'tn-bv-podium-stats';
				statsEl.textContent = player.w + 'W-' + player.l + 'L-' + player.t + 'T \u2022 ' + player.pts + ' pts';
				card.appendChild(statsEl);
				podium.appendChild(card);
			});
		});
		banner.appendChild(podium);
		container.insertBefore(banner, container.firstChild);
	}

	// ── Enhance match card for Round Robin (add W-L record) ──
	function enhanceRRMatchCard(box, m, pMap, rrStats) {
		var slots = box.querySelectorAll('.tn-bv-slot');
		[{ pid: parseInt(m.Participant1Id) || 0, idx: 0 }, { pid: parseInt(m.Participant2Id) || 0, idx: 1 }].forEach(function(info) {
			if (!info.pid || info.idx >= slots.length) return;
			var st = rrStats[String(info.pid)];
			if (!st || st.played === 0) return;
			var slot = slots[info.idx];
			var badge = document.createElement('span');
			badge.className = 'tn-rr-card-record';
			badge.textContent = '(' + st.w + '-' + st.l + (st.t > 0 ? '-' + st.t : '') + ')';
			badge.setAttribute('data-tip', st.w + 'W ' + st.l + 'L' + (st.t > 0 ? ' ' + st.t + 'T' : ''));
			var pill = slot.querySelector('.tn-bv-result-pill');
			if (pill) slot.insertBefore(badge, pill);
			else slot.appendChild(badge);
		});
	}

	// ── Round-table renderer (Swiss / Round Robin) — Enhanced ──
	function renderRoundTable(container, matches, pMap, bracketId) {
		// Swiss rows left over when fewer fighters remain than were drawn come back voided
		// and empty: they are not matches, so they are not shown or counted.
		matches = matches.filter(function(m) {
			return !(m.Voided && m.Voided !== '0' && !(parseInt(m.Participant1Id) > 0) && !(parseInt(m.Participant2Id) > 0));
		});
		// Compute shared stats once (reused by renderEnhancedStandings below)
		var pids = Object.keys(pMap);
		var totalPossible = rrMatchTotal(matches, pids, bracketId);
		var _rrComputed = computeRRStats(matches, pids);
		var rrStats = _rrComputed.stats;
		var completedMatches = _rrComputed.completedMatches;

		// Group by round
		var rounds = {};
		var maxRound = 0;
		matches.forEach(function(m) {
			var r = parseInt(m.Round) || 1;
			if (!rounds[r]) rounds[r] = [];
			rounds[r].push(m);
			if (r > maxRound) maxRound = r;
		});

		// Tiebreaker rounds: any round whose matches are all bracket_side='tiebreaker'.
		// Numbered TB1, TB2, ... in order. Regular rounds keep their numeric label.
		var tbRoundIndex = {}; // round_num => 1-based tb index
		var tbCount = 0;
		for (var _rN = 1; _rN <= maxRound; _rN++) {
			var _rms = rounds[_rN] || [];
			if (_rms.length > 0 && _rms.every(function(m) { return m.BracketSide === 'tiebreaker'; })) {
				tbCount++;
				tbRoundIndex[_rN] = tbCount;
			}
		}

		// Header: view toggle
		var headerRow = document.createElement('div');
		headerRow.style.cssText = 'display:flex;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap';
		var viewToggle = document.createElement('div');
		viewToggle.className = 'tn-rr-view-toggle';
		var btnRounds = document.createElement('button');
		btnRounds.className = 'tn-rr-view-toggle-btn active';
		btnRounds.innerHTML = '<i class="fas fa-list" style="margin-right:5px"></i>Rounds';
		var btnMatrix = document.createElement('button');
		btnMatrix.className = 'tn-rr-view-toggle-btn';
		btnMatrix.innerHTML = '<i class="fas fa-th" style="margin-right:5px"></i>Matrix';
		viewToggle.appendChild(btnRounds);
		viewToggle.appendChild(btnMatrix);
		headerRow.appendChild(viewToggle);
		container.appendChild(headerRow);

		// Overall progress bar
		if (totalPossible > 0) {
			var progressWrap = document.createElement('div');
			progressWrap.className = 'tn-rr-progress-wrap';
			var progressBar = document.createElement('div');
			progressBar.className = 'tn-rr-progress-bar';
			var pctComplete = (completedMatches / totalPossible) * 100;
			if (pctComplete < 35) progressBar.classList.add('tn-rr-progress-low');
			var progressFill = document.createElement('div');
			progressFill.className = 'tn-rr-progress-fill';
			progressFill.style.width = pctComplete.toFixed(1) + '%';
			progressBar.appendChild(progressFill);
			var progressLabel = document.createElement('div');
			progressLabel.className = 'tn-rr-progress-label';
			progressLabel.textContent = completedMatches + ' of ' + totalPossible + ' matches complete (' + Math.round(pctComplete) + '%)';
			progressBar.appendChild(progressLabel);
			progressWrap.appendChild(progressBar);
			container.appendChild(progressWrap);
		}

		// Focus banner (hidden initially)
		var focusBanner = document.createElement('div');
		focusBanner.className = 'tn-rr-focus-banner';
		focusBanner.style.display = 'none';
		focusBanner.innerHTML = '<i class="fas fa-filter" style="font-size:12px"></i> Showing matches for <span class="tn-rr-focus-banner-name"></span>';
		var focusClose = document.createElement('button');
		focusClose.className = 'tn-rr-focus-banner-close';
		focusClose.innerHTML = '&times;';
		focusBanner.appendChild(focusClose);
		container.appendChild(focusBanner);

		var standingsContainer = null;
		var focusedPlayer = null;
		// Lazily-cached node lists so we don't re-scan the whole container on
		// every standings row click. Rebuilt only when the view re-renders
		// (this closure is recreated by each renderRoundTable call).
		var _focusMatchEls = null, _focusMatrixRows = null;

		function setPlayerFocus(pid) {
			focusedPlayer = pid;
			if (_focusMatchEls === null) _focusMatchEls = container.querySelectorAll('.tn-bv-match');
			if (_focusMatrixRows === null) _focusMatrixRows = container.querySelectorAll('.tn-rr-matrix tbody tr');
			if (pid) {
				container.classList.add('tn-rr-focus-active');
				var pInfo = pMap[pid];
				focusBanner.querySelector('.tn-rr-focus-banner-name').textContent = pInfo ? (pInfo.Alias || pInfo.Persona || '?') : '?';
				focusBanner.style.display = '';
				// Highlight matching match cards
				_focusMatchEls.forEach(function(card) {
					var mid = card.dataset.matchid;
					var m = matches.find(function(mm) { return String(mm.MatchId) === mid; });
					if (m && (String(m.Participant1Id) === String(pid) || String(m.Participant2Id) === String(pid))) {
						card.classList.add('tn-rr-focus-match');
					} else {
						card.classList.remove('tn-rr-focus-match');
					}
				});
				// Highlight matching matrix rows
				_focusMatrixRows.forEach(function(tr) {
					if (tr.dataset.pid === String(pid)) tr.classList.add('tn-rr-focus-row');
					else tr.classList.remove('tn-rr-focus-row');
				});
				if (standingsContainer && standingsContainer._tnSetActivePlayer) standingsContainer._tnSetActivePlayer(pid);
			} else {
				container.classList.remove('tn-rr-focus-active');
				focusBanner.style.display = 'none';
				container.querySelectorAll('.tn-rr-focus-match').forEach(function(el) { el.classList.remove('tn-rr-focus-match'); });
				container.querySelectorAll('.tn-rr-focus-row').forEach(function(el) { el.classList.remove('tn-rr-focus-row'); });
				if (standingsContainer && standingsContainer._tnSetActivePlayer) standingsContainer._tnSetActivePlayer(null);
			}
		}
		focusClose.onclick = function() { setPlayerFocus(null); };

		// ── Rounds view ──
		var roundsView = document.createElement('div');
		roundsView.className = 'tn-rr-rounds-view';

		var nav = document.createElement('div');
		nav.className = 'tn-bv-round-nav';
		// Open on the round in progress: the first round with a seated, unplayed match.
		// A round the reeve picked this session wins while it still has matches to play.
		function _roundOpen(r) { return (rounds[r] || []).some(function(m) { return !m.Result && !(m.Voided && m.Voided !== '0') && parseInt(m.Participant1Id, 10) > 0 && parseInt(m.Participant2Id, 10) > 0; }); }
		var _liveRound = 0;
		for (var _lr = 1; _lr <= maxRound && !_liveRound; _lr++) if (_roundOpen(_lr)) _liveRound = _lr;
		if (!_liveRound) { for (var _lr2 = maxRound; _lr2 >= 1 && !_liveRound; _lr2--) if ((rounds[_lr2] || []).some(function(m) { return m.Result; })) _liveRound = _lr2; }
		var _savedRound = 0;
		try { _savedRound = parseInt(sessionStorage.getItem('tnRRActiveRound_' + bracketId)) || 0; } catch (e) {}
		var _activeRound = (_savedRound >= 1 && _savedRound <= maxRound && _roundOpen(_savedRound)) ? _savedRound : (_liveRound || 1);

		for (var r = 1; r <= maxRound; r++) {
			(function(round) {
				var btn = document.createElement('button');
				btn.className = 'tn-bv-round-btn' + (round === _activeRound ? ' active' : '');
				var rMatches = rounds[round] || [];
				var _rc = tnMatchCounts(rMatches);
				var rDone = _rc.done;
				if (tbRoundIndex[round]) {
					btn.textContent = 'TB' + tbRoundIndex[round] + ' ';
					btn.classList.add('tn-bv-round-btn-tb');
				} else {
					btn.textContent = 'Round ' + round + ' ';
				}
				var countBadge = document.createElement('span');
				countBadge.className = 'tn-rr-round-count';
				countBadge.textContent = rDone + '/' + _rc.total;
				countBadge.setAttribute('aria-label', rDone + ' of ' + _rc.total + ' matches done');
				btn.appendChild(countBadge);
				btn.dataset.round = round;
				btn.addEventListener('click', function() {
					nav.querySelectorAll('.tn-bv-round-btn').forEach(function(b) { b.classList.remove('active'); });
					btn.classList.add('active');
					roundsView.querySelectorAll('.tn-bv-round-section').forEach(function(s) {
						s.style.display = parseInt(s.dataset.round) === round ? '' : 'none';
					});
					sessionStorage.setItem('tnRRActiveRound_' + bracketId, round);
				});
				nav.appendChild(btn);
			})(r);
		}
		roundsView.appendChild(nav);

		for (var r = 1; r <= maxRound; r++) {
			(function(round) {
				var section = document.createElement('div');
				section.className = 'tn-bv-round-section';
				section.dataset.round = round;
				section.style.display = round === _activeRound ? '' : 'none';

				// Tiebreaker section header
				if (tbRoundIndex[round]) {
					var tbHdr = document.createElement('div');
					tbHdr.className = 'tn-bv-section-hdr tiebreaker-rr';
					var tiedNames = (rounds[round] || []).reduce(function(acc, m) {
						[m.Participant1Id, m.Participant2Id].forEach(function(pid) {
							var p = pMap[pid];
							var nm = p ? (p.Alias || p.Persona || ('#' + pid)) : ('#' + pid);
							if (acc.indexOf(nm) === -1) acc.push(nm);
						});
						return acc;
					}, []);
					tbHdr.innerHTML = '<i class="fas fa-medal"></i> Tiebreaker Round ' + tbRoundIndex[round] +
						' <span style="font-weight:600;opacity:0.8;text-transform:none;letter-spacing:0;font-size:12px;margin-left:6px;">— Mini Round-Robin: ' + tnEsc(tiedNames.join(', ')) + '</span>';
					section.appendChild(tbHdr);
				}

				var body = document.createElement('div');
				body.className = 'tn-rr-round-body';
				var rMatches = (rounds[round] || []).sort(function(a,b) { return (a.Order||0)-(b.Order||0); });
				rMatches.forEach(function(m) {
					var box = buildMatchBox(m, pMap, matches);
					enhanceRRMatchCard(box, m, pMap, rrStats);
					body.appendChild(box);
				});
				section.appendChild(body);
				roundsView.appendChild(section);
			})(r);
		}

		// Mark complete rounds
		var firstIncomplete = -1;
		for (var rc = 1; rc <= maxRound; rc++) {
			var rcMatches = rounds[rc] || [];
			var allDone = rcMatches.length > 0 && rcMatches.every(function(m) { return m.Result && m.Result !== ''; });
			if (allDone) {
				var rcBtn = nav.querySelector('[data-round="' + rc + '"]');
				if (rcBtn) rcBtn.classList.add('tn-rr-complete');
			} else if (firstIncomplete === -1) {
				firstIncomplete = rc;
			}
		}
		if (firstIncomplete > 1) {
			var pulseBtn = nav.querySelector('[data-round="' + firstIncomplete + '"]');
			if (pulseBtn) pulseBtn.classList.add('tn-rr-next-pulse');
		}

		container.appendChild(roundsView);

		// ── Matrix view (hidden by default) ──
		var matrixView = document.createElement('div');
		matrixView.className = 'tn-rr-matrix-view';
		matrixView.style.display = 'none';
		renderMatrixView(matrixView, matches, pMap);
		container.appendChild(matrixView);

		// View toggle wiring
		btnRounds.onclick = function() {
			btnRounds.classList.add('active'); btnMatrix.classList.remove('active');
			roundsView.style.display = ''; matrixView.style.display = 'none';
			sessionStorage.setItem('tnRRView_' + bracketId, 'rounds');
		};
		btnMatrix.onclick = function() {
			btnMatrix.classList.add('active'); btnRounds.classList.remove('active');
			matrixView.style.display = ''; roundsView.style.display = 'none';
			sessionStorage.setItem('tnRRView_' + bracketId, 'matrix');
		};
		// Restore saved view
		var _savedView = sessionStorage.getItem('tnRRView_' + bracketId);
		if (_savedView === 'matrix') { btnMatrix.onclick(); }

		// ── No contest: a finished bracket where nobody holds a place (every fighter
		// annulled or disqualified). Say so instead of showing an empty podium.
		var _bdNc = TnConfig.bracketData[bracketId];
		var _stNc = _bdNc && _bdNc.Bracket ? (_bdNc.Bracket.Status || '') : '';
		if (_stNc === 'complete' || _stNc === 'finalized') {
			var _srvNc = window.tnServerStandings(bracketId);
			if (_srvNc && _srvNc.length && !window.tnPlacedRows(_srvNc).length) {
				var ncBanner = document.createElement('div');
				ncBanner.className = 'tn-bv-nocontest';
				ncBanner.innerHTML = '<i class="fas fa-ban" aria-hidden="true"></i> <strong>No contest.</strong> Every fighter in this bracket was disqualified or withdrawn with their matches annulled, so nobody is placed. To restore their results, reopen the bracket (Reopen bracket above, or in its More menu on the Brackets tab), then set a fighter back to Active.';
				container.insertBefore(ncBanner, container.firstChild);
			}
		}

		// ── Enhanced standings ──
		// Also on a finished bracket with nothing fought (everyone else withdrew), so the
		// remaining fighter is still shown as the winner.
		if (completedMatches > 0 || _stNc === 'complete' || _stNc === 'finalized') {
			standingsContainer = document.createElement('div');
			standingsContainer.className = 'tn-std-scroll orn-scroll-x';
			var stdRows = renderEnhancedStandings(standingsContainer, matches, pMap, function(pid) {
				setPlayerFocus(pid);
			}, _rrComputed, bracketId);
			container.appendChild(standingsContainer);

			// Champion banner (if bracket is complete/finalized)
			var bd0 = TnConfig.bracketData[bracketId];
			var bracketSt = bd0 && bd0.Bracket ? (bd0.Bracket.Status || '') : '';
			// ...but not while a tie for 1st is unresolved (tiebreaker not declined).
			var _tiedFor1st = (stdRows || []).filter(function(r) { return r.placed && r.rank === 1; }).length >= 2
				&& parseInt((bd0 && bd0.Bracket && bd0.Bracket.TiebreakerDeclined) || 0) !== 1;
			if (stdRows && (bracketSt === 'complete' || bracketSt === 'finalized') && !_tiedFor1st) {
				renderRRChampionBanner(container, stdRows, pMap);
			}

			// ── First-place tiebreaker banner ─────────────────────────────────────
			// Show when bracket is complete, 2+ players tied at rank 1, organizer
			// hasn't already declined, and there are no in-progress tiebreaker matches.
			if (TnConfig.canManage && bracketSt === 'complete') {
				var bdTb = TnConfig.bracketData[bracketId];
				var bracketRow = bdTb && bdTb.Bracket ? bdTb.Bracket : {};
				var declined = parseInt(bracketRow.TiebreakerDeclined || 0) === 1;
				// Tied at rank 1 — group by shared rank from renderEnhancedStandings
				var topTied = (function() {
					if (!stdRows || stdRows.length < 2) return [];
					var grp = stdRows.filter(function(r) { return r.placed && r.rank === 1; });
					return grp.length >= 2 ? grp : [];
				})();
				if (!declined && topTied.length >= 2) {
					var tbBanner = document.createElement('div');
					tbBanner.className = 'tn-gf-confirm-banner';
					var nameListPlain = topTied.map(function(s) {
						var pi = pMap[s.p];
						return pi ? (pi.Alias || pi.Persona || ('#' + s.p)) : ('#' + s.p);
					}).join(', ');
					// Only active fighters fight a tiebreaker; a withdrawn or disqualified one in the tie forfeits it.
					var _tbNm = function(s) { var pi = pMap[s.p]; return pi ? (pi.Alias || pi.Persona || ('#' + s.p)) : ('#' + s.p); };
					var _tbOut = topTied.filter(function(s) { var pi = pMap[s.p]; var st = pi ? String(pi.Status || 'active').toLowerCase() : 'active'; return st === 'withdrawn' || st === 'disqualified'; });
					var _tbIn = topTied.filter(function(s) { return _tbOut.indexOf(s) < 0; });
					var _tbSt = _tbOut.map(function(s) { return String(pMap[s.p].Status).toLowerCase(); });
					var _tbOne = _tbOut.length === 1;
					var _tbGone = _tbSt.every(function(x) { return x === 'withdrawn'; }) ? (_tbOne ? ' has withdrawn' : ' have withdrawn')
						: (_tbSt.every(function(x) { return x === 'disqualified'; }) ? (_tbOne ? ' was disqualified' : ' were disqualified') : ' are out');
					var _tbOutNm = _tbOut.map(_tbNm).join(', ');
					var _tbQ = _tbIn.length === 1
						? ' ' + _tbOutNm + _tbGone + ', so a tiebreaker gives ' + _tbNm(_tbIn[0]) + ' first place outright. Run it?'
						: (_tbIn.length === 0 ? ' All of them are out, so no tiebreaker can be fought: accept them as joint winners.'
						: (_tbOut.length ? ' ' + _tbOutNm + _tbGone + ' and ' + (_tbOne ? 'forfeits' : 'forfeit') + ' the tiebreaker. Run a tiebreaker round?' : ' Run a tiebreaker round?'));
					tbBanner.innerHTML =
						'<div class="tn-gf-confirm-text"><i class="fas fa-medal"></i> ' +
							'<strong>' + topTied.length + ' players are tied for 1st place</strong> (<span class="tn-tb-namelist"></span>).' +
							'<span class="tn-tb-q"></span></div>' +
						'<div class="tn-gf-confirm-btns">' +
							(_tbIn.length ? '<button class="tn-gf-confirm-yes"><i class="fas fa-check-circle"></i> ' + (_tbIn.length === 1 ? 'Yes, ' + tnEsc(_tbNm(_tbIn[0])) + ' wins' : 'Yes, Run Tiebreaker') + '</button>' : '') +
							'<button class="tn-gf-confirm-no"><i class="fas fa-handshake"></i> No, Joint Winners</button>' +
						'</div>';
					var nameListSpan = tbBanner.querySelector('.tn-tb-namelist');
					if (nameListSpan) nameListSpan.textContent = nameListPlain;
					var _tbQs = tbBanner.querySelector('.tn-tb-q');
					if (_tbQs) _tbQs.textContent = _tbQ;
					container.insertBefore(tbBanner, container.firstChild);

					var tidRR = TnConfig.tournamentId;
					var refreshTb = function() {
						var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bracketId) : 0;
						Promise.all([
							fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/matches').then(function(r) { return r.json(); }),
							fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tidRR + '/brackets').then(function(r) { return r.json(); })
						]).then(function(results) {
							var mData = results[0], bData = results[1];
							var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bracketId, _rt); // a newer fetch of this bracket writes + paints
							if (_rtCur && mData.status === 0 && TnConfig.bracketData[bracketId]) TnConfig.bracketData[bracketId].Matches = mData.matches || [];
							if (_rtCur && bData.status === 0 && bData.brackets && TnConfig.bracketData[bracketId]) {
								var br = bData.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(bracketId); });
								if (br) TnConfig.bracketData[bracketId].Bracket = br;
							}
							if (_rtCur) tnRenderBracketViz(bracketId);
							// Brackets-tab card (status badge, results) + stats + standings.
							if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bracketId);
						}).catch(function(err) { console.warn('[tn] refresh failed', err); window.tnToast('Saved, but the page could not refresh. It updates when the server answers.', 6000); window.tnResync(); });
					};

					if (tbBanner.querySelector('.tn-gf-confirm-yes')) tbBanner.querySelector('.tn-gf-confirm-yes').onclick = function() {
						var _yb = this; _yb.disabled = true;
						var fd = new FormData();
						fd.append('BracketId', bracketId);
						if (window.tnTagAction) window.tnTagAction(fd);
						fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tidRR + '/roundrobintiebreaker', { method:'POST', body:fd })
							.then(function(r) { return r.json(); })
							.then(function(d) {
								if (d.status === 0) { if (d.note) window.tnToast(d.note, 7000); refreshTb(); }
								// Another reeve may have answered the banner first: show the current state.
								// (stale: 1 = a tiebreaker or joint winners already exist; the message says which.)
								else { window.tnToast(d.error || 'Could not start the tiebreaker.', d.stale ? 7000 : 4000); refreshTb(); }
							}).catch(function() { _yb.disabled = false; window.tnLost('the tiebreaker may or may not have been created', { bids: bracketId }); });
					};

					tbBanner.querySelector('.tn-gf-confirm-no').onclick = function() {
						tnConfirm({
							title: 'Accept joint winners?',
							body: 'Accept <strong>' + topTied.length + '</strong> joint winners at 1st place?' + ((stdRows || []).length > topTied.length ? ' The next ranked player will be at ' + tnOrdinal(topTied.length + 1) + '.' : '') + ' To undo it later, reset one of the matches.',
							confirmLabel: 'Accept',
							danger: true,
							onConfirm: function() {
								var fd = new FormData();
								fd.append('BracketId', bracketId);
								if (window.tnTagAction) window.tnTagAction(fd);
								fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tidRR + '/roundrobindecline', { method:'POST', body:fd })
									.then(function(r) { return r.json(); })
									.then(function(d) {
										if (d.status === 0) refreshTb();
										else { window.tnToast(d.error || 'Could not accept joint winners.', d.stale ? 7000 : 4000); refreshTb(); }
									}).catch(function(err) { window.tnLost('the joint winners may or may not have been accepted', { bids: bracketId }); });
							}
						});
					};
				}
			}
		}
	}


		// Initialize on page load
	document.addEventListener('DOMContentLoaded', function() {
		// Restore bracket collapse state across reloads
		var collKey = 'tnCollapsed_' + TnConfig.tournamentId;
		var collState = JSON.parse(sessionStorage.getItem(collKey) || '{}');
		// With more than three brackets, cards start folded to their headers (status,
		// format, counts) so the tab reads as a list; a card the reeve opened stays open.
		var _cards = document.querySelectorAll('.tn-bracket-card');
		_cards.forEach(function(card) {
			var bid = card.id.replace('tn-bracket-', '');
			var folded = (bid in collState) ? !!collState[bid] : _cards.length > 3;
			card.classList.toggle('tn-collapsed', folded);
		});
		if (typeof tnSyncToggleAllLabel === 'function') tnSyncToggleAllLabel();

		// Restore the last-viewed Run bracket (set by tnRenderBracketViz) before any
		// tab activation reads #tn-bv-bracket-select.
		var _runBid = 0;
		try { _runBid = parseInt(sessionStorage.getItem('tnRunBracket_' + TnConfig.tournamentId), 10) || 0; } catch (e) {}
		if (!_runBid || !TnConfig.bracketData[_runBid]) _runBid = firstBracketId();
		if (_runBid) {
			var _runSel = document.getElementById('tn-bv-bracket-select');
			if (_runSel) _runSel.value = _runBid;
			document.querySelectorAll('#tn-tab-bracketviz .tn-bk-pill').forEach(function(b) {
				b.classList.toggle('tn-bk-pill-active', parseInt(b.dataset.bid) === _runBid);
			});
		}
		window.tnFillPointsCards();

		var tabToOpen = sessionStorage.getItem('tnOpenTab');
		if (tabToOpen) { sessionStorage.removeItem('tnOpenTab'); window._tnTabExplicit = true; tnActivateTab(tabToOpen); }
		// A just-added bracket: jump straight to it (expand + scroll) instead of
		// leaving the user at the top of the Brackets tab.
		var scrollBid = sessionStorage.getItem('tnScrollBracket');
		if (scrollBid) {
			sessionStorage.removeItem('tnScrollBracket');
			// Disable the browser's scroll restoration so it can't yank us back to
			// the top, then (after load) jump to the new bracket — re-asserting
			// across the window where restoration / late reflow may still fire.
			// Restoration is restored only well after everything settles; setting
			// it back to 'auto' at that point does not itself scroll.
			var _prevSR = ('scrollRestoration' in history) ? history.scrollRestoration : null;
			if (_prevSR !== null) history.scrollRestoration = 'manual';
			var _jumpToBracket = function() {
				var card = document.getElementById('tn-bracket-' + scrollBid);
				if (!card) return;
				card.classList.remove('tn-collapsed');
				card.scrollIntoView({block:'start', inline:'nearest'});
			};
			var _runJump = function() {
				[0, 250, 600, 1000].forEach(function(d) { setTimeout(_jumpToBracket, d); });
				if (_prevSR !== null) setTimeout(function() { history.scrollRestoration = _prevSR; }, 2500);
			};
			if (document.readyState === 'complete') _runJump();
			else window.addEventListener('load', _runJump);
		}
		// #63: Defer the BracketViz render (and its lazy match fetch) until the tab is
		// shown — the activation wrapper below, the "default to Run" auto-switch, and a
		// restored tnOpenTab all route through the wrapped tnActivateTab and render then.
		// Rendering eagerly here would fetch match data for About-only spectators who
		// never open the tab. Only render now if BracketViz is already the visible tab.
		var _bvPanel = document.getElementById('tn-tab-bracketviz');
		if (_bvPanel && _bvPanel.style.display !== 'none') {
			if (_runBid) tnRenderBracketViz(_runBid);
		}

		// Restore focus mode across reloads (e.g. mid-tournament refresh)
		if (sessionStorage.getItem('tnFocusMode') === '1') tnSetFocus(true);

		// Esc exits focus mode (only when active, so modals keep their own Esc)
		document.addEventListener('keydown', function(e) {
			if (e.key !== 'Escape' || e.defaultPrevented) return;
			// An Escape that closed a child overlay (modal, sheet, menu, dropdown,
			// open quick-result bar) must not also leave Focus. The capture-phase probe
			// (enhance.js) records whether one was open before any handler ran.
			if (e._tnChildOpen) return;
			var root = document.getElementById('tn-root');
			if (root && root.classList.contains('tn-focus')) { tnSetFocus(false); }
		});
	});

	// Also render when tab is clicked
	var origActivate = window.tnActivateTab;
	// The bracket-viz hover card lives on <body>; a re-render or tab switch never
	// fires the match box's mouseleave, so hide it explicitly.
	var bvContainer = document.getElementById('tn-bv-container');
	if (bvContainer) bvContainer.addEventListener('mouseleave', tnHideTooltip);
	window.tnActivateTab = function(name) {
		tnHideTooltip();
		origActivate(name);
		if (name === 'bracketviz') {
			var sel = document.getElementById('tn-bv-bracket-select');
			var bid = sel ? parseInt(sel.value) : firstBracketId();
			if (bid) tnRenderBracketViz(bid);
		} else if (name === 'brackets' && window._tnCardsDirty && Object.keys(window._tnCardsDirty).length && window.tnRefreshBracketCard) {
			var _dirty = Object.keys(window._tnCardsDirty); window._tnCardsDirty = {};
			window.tnRefreshBracketCard(_dirty);
		} else if (name === 'standings' && window._tnStandingsDirty && typeof tnRefreshStandings === 'function') {
			window._tnStandingsDirty = false;
			tnRefreshStandings(null, true).then(function(ok) { if (!ok) window._tnStandingsDirty = true; });
		}
	};
})();
