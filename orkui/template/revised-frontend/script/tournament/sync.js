// Tournament page: Live updates, for spectators and for the people running the tournament.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ============================================================
// Feature 1 — Spectator Mode: adaptive version polling
// ============================================================
(function() {
	if (!TnConfig.spectator) return;

	var bar     = document.getElementById('tn-spectator-bar');
	var dismiss = document.getElementById('tn-spectator-dismiss');
	var syncEl  = document.getElementById('tn-spectator-sync');
	if (dismiss && bar) {
		dismiss.addEventListener('click', function() {
			bar.classList.add('tn-spectator-hidden');
		});
	}

	// #33: spectators ride the SAME GetSeq/GetChanges cursor the reeve loop uses —
	// a seq bump fetches the delta feed and refetches ONLY the named bracket(s),
	// instead of refetching every bracket on any version change. Read-only: no
	// ActionId is minted and no toasts are shown.
	var clientSeq = null;
	var timer = null;
	var paused = document.hidden;   // a tab opened in the background starts paused
	var inFlight = false;

	function anyActive() {
		var bd = TnConfig.bracketData || {};
		for (var k in bd) {
			if (bd[k] && bd[k].Bracket && bd[k].Bracket.Status === 'active') return true;
		}
		return false;
	}

	function flashSync(msg) {
		if (!syncEl) return;
		syncEl.textContent = msg;
		syncEl.classList.add('tn-spectator-flash');
		setTimeout(function() { syncEl.classList.remove('tn-spectator-flash'); }, 2500);
	}

	// A Points bracket's per-cell standings live outside the matches payload, so pull
	// them too. Non-fatal: on failure (or for other methods) the stored ones stay.
	function wantPointStandings(bid) {
		var b = TnConfig.bracketData[bid] && TnConfig.bracketData[bid].Bracket;
		if (!b || b.Method !== 'points') return Promise.resolve(null);
		return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/pointstandings')
			.then(function(r) { return r.json(); }).catch(function() { return null; });
	}

	// Refresh all brackets' data and re-render the currently-shown bracket viz.
	// Mirrors the post-result refresh path (Promise.all matches + brackets).
	function refreshAll() {
		var bd = TnConfig.bracketData || {};
		var bids = Object.keys(bd);
		if (!bids.length) return Promise.resolve();
		var toks = {};
		bids.forEach(function(bid) { toks[bid] = window.tnBvReqBegin ? window.tnBvReqBegin(bid) : 0; });
		var isCur = function(bid) { return !window.tnBvReqCurrent || window.tnBvReqCurrent(bid, toks[bid]); };
		var calls = [
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/brackets').then(function(r) { return r.json(); })
		];
		bids.forEach(function(bid) {
			calls.push(
				fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches')
					.then(function(r) { return r.json(); })
					.then(function(md) { return { bid: bid, md: md }; })
			);
		});
		var points = Promise.all(bids.map(function(bid) {
			return wantPointStandings(bid).then(function(ps) {
				if (ps && ps.status === 0 && TnConfig.bracketData[bid] && isCur(bid)) {
					TnConfig.bracketData[bid].PointStandings = ps.standings || [];
				}
			});
		}));
		var people = Promise.all(bids.map(function(bid) {
			return window.tnSyncParticipants(bid, true).then(function(pd) {
				if (pd && pd.status === 0 && TnConfig.bracketData[bid] && isCur(bid)) TnConfig.bracketData[bid].Participants = pd.participants || [];
			});
		}));
		return Promise.all([Promise.all(calls), points, people]).then(function(both) {
			var res = both[0];
			var brResp = res[0];
			if (brResp && brResp.status === 0 && brResp.brackets) {
				brResp.brackets.forEach(function(br) {
					var id = parseInt(br.BracketId);
					if (TnConfig.bracketData[id] && (toks[id] === undefined || isCur(id))) TnConfig.bracketData[id].Bracket = br;
				});
			}
			for (var i = 1; i < res.length; i++) {
				var item = res[i];
				if (item.md && item.md.status === 0 && TnConfig.bracketData[item.bid] && isCur(item.bid)) {
					TnConfig.bracketData[item.bid].Matches = item.md.matches;
				}
			}
			if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
			window.tnCardsChanged(bids);
			// Re-render the currently-selected bracket viz, if present.
			var sel = document.getElementById('tn-bv-bracket-select');
			var curBid = sel ? parseInt(sel.value) : 0;
			if (curBid && TnConfig.bracketData[curBid] && isCur(curBid) && typeof tnRenderBracketViz === 'function'
				&& !(window.TnQuickBracket && window.TnQuickBracket.holdRepaint(curBid))) {
				tnRenderBracketViz(curBid);
			}
			// Refresh the standings leaderboard if that fn exists.
			if (typeof tnReloadLeaderboard === 'function') tnReloadLeaderboard();
		}).catch(function(err) {
			console.warn('[tn-spectator] refresh failed', err);
			if (window.tnShowStaleWarning) tnShowStaleWarning();
			// #25: reject so the caller does NOT advance lastVersion or flash "Updated"
			// on a failed refresh — the next poll retries the same version.
			throw err;
		});
	}

	// Refetch a SINGLE bracket's matches + meta and re-render it if it's on screen.
	// Mirrors refreshAll's per-bracket logic but for just one id (the delta target).
	function refetchBracket(bid, rosterChanged) {
		bid = parseInt(bid);
		if (!bid) return Promise.resolve();
		var tok = window.tnBvReqBegin ? window.tnBvReqBegin(bid) : 0;
		return Promise.all([
			fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches').then(function(r) { return r.json(); }),
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/brackets').then(function(r) { return r.json(); }),
			// Quick Bracket draft: Participants (seat map) is the whole state, so peers pull it too.
			window.tnSyncParticipants(bid, rosterChanged)
		]).then(function(res) {
			var md = res[0], bd = res[1], pd = res[2];
			// A newer fetch of this bracket supersedes this response.
			if (TnConfig.bracketData[bid] && window.tnBvReqCurrent && !window.tnBvReqCurrent(bid, tok)) return;
			if (bd && bd.status === 0 && bd.brackets) {
				var br = bd.brackets.find(function(b) { return parseInt(b.BracketId) === bid; });
				if (br) {
					if (!TnConfig.bracketData[bid]) TnConfig.bracketData[bid] = { Bracket: br, Participants: [] };
					else TnConfig.bracketData[bid].Bracket = br;
				}
			}
			if (md && md.status === 0 && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].Matches = md.matches;
			if (pd && pd.status === 0 && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].Participants = pd.participants || [];
			return wantPointStandings(bid).then(function(ps) { paint(ps, tok); });
		});

		// Store any points standings, then repaint what's on screen.
		function paint(ps, tok) {
			if (TnConfig.bracketData[bid] && window.tnBvReqCurrent && !window.tnBvReqCurrent(bid, tok)) return;
			if (ps && ps.status === 0 && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].PointStandings = ps.standings || [];
			if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
			window.tnCardsChanged([bid]);
			var sel = document.getElementById('tn-bv-bracket-select');
			var curBid = sel ? parseInt(sel.value) : 0;
			if (bid === curBid && typeof tnRenderBracketViz === 'function'
				&& !(window.TnQuickBracket && window.TnQuickBracket.holdRepaint(bid))) tnRenderBracketViz(bid);
			if (typeof tnReloadLeaderboard === 'function') tnReloadLeaderboard();
		}
	}

	// Apply a /changes payload: refetch only the brackets the events name. A resync
	// flag (or a below-cursor seq) falls back to refreshAll. Advance the cursor ONLY
	// after every refetch fulfills so a failed refetch retries the same delta.
	function applyDeltas(data) {
		if (data.resync) { return refreshAll().then(function() { clientSeq = data.seq; }); }
		var events = data.events || [];
		var toRefetch = {};
		events.forEach(function(ev) { if (ev.BracketId) toRefetch[ev.BracketId] = toRefetch[ev.BracketId] || window.tnIsRosterEvent(ev.Type); });
		var bids = Object.keys(toRefetch);
		if (!bids.length) { clientSeq = data.seq; return Promise.resolve(); }
		return Promise.all(bids.map(function(b) { return refetchBracket(parseInt(b), toRefetch[b]); }))
			.then(function() { clientSeq = data.seq; });
	}

	function poll() {
		if (paused || inFlight) return;   // skip this tick if a cycle is still in flight
		inFlight = true;
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/seq')
			.then(function(r) { return r.json(); })
			.then(function(d) {
				if (!d || d.status !== 0) return;
				if (clientSeq === null) { clientSeq = d.seq; return; }
				// Server reset/lost its seq (memcache flush, restart) — resync fully.
				if (d.resync || d.reset || d.seq < clientSeq) {
					flashSync('Updating…');
					return refreshAll().then(function() { clientSeq = d.seq; flashSync('Updated just now'); });
				}
				if (d.seq > clientSeq) {
					flashSync('Updating…');
					return fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/changes&since=' + clientSeq)
						.then(function(r) { return r.json(); })
						.then(function(cd) {
							// #33 fallback: a failed /changes leaves the cursor in place so
							// the next tick retries the same delta rather than skipping it.
							if (cd && cd.status === 0) return applyDeltas(cd).then(function() { flashSync('Updated just now'); });
						});
				}
			})
			.catch(function(err) { console.warn('[tn-spectator] seq poll failed', err); })
			.finally(function() { inFlight = false; });
	}

	function schedule() {
		if (timer) clearTimeout(timer);
		if (paused) return;
		var interval = anyActive() ? 5000 : 20000;
		timer = setTimeout(function() { poll(); schedule(); }, interval);
	}

	document.addEventListener('visibilitychange', function() {
		if (document.hidden) {
			paused = true;
			if (timer) { clearTimeout(timer); timer = null; }
		} else {
			paused = false;
			poll();       // immediate refresh on return
			schedule();
		}
	});

	// Seed the baseline seq cursor then begin the loop.
	fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/seq')
		.then(function(r) { return r.json(); })
		.then(function(d) { if (d && d.status === 0) clientSeq = d.seq; })
		.catch(function() {})
		.finally(function() { schedule(); });
})();


// ============================================================
// Reeve live collaboration — seq heartbeat + per-bracket delta sync
// ============================================================
(function() {
	// Reeves only; spectators already have their own version loop.
	if (TnConfig.spectator || !TnConfig.loggedIn) return;
	if (!(TnConfig.canManage || TnConfig.isOrganizerReeve || TnConfig.isBracketRunner)) return;

	var clientSeq = null;
	var timer = null;
	var paused = document.hidden;   // a tab opened in the background starts paused
	var nudgeUntil = 0;
	var inFlight = false;

	// #27: persistent live-sync indicator. Flips to "Reconnecting…" after N consecutive
	// seq-poll failures (counted in the poll .catch) and back to "Live" on the next
	// successful poll, so a silently-dead heartbeat is visible instead of console-only.
	var seqFailures = 0;
	var RECONNECT_AFTER = 3;
	var syncChip = null, syncChipDot = null, syncChipText = null;
	(function() {
		syncChip = document.createElement('div');
		syncChip.id = 'tn-collab-chip';
		syncChip.setAttribute('role', 'status');
		syncChip.setAttribute('aria-live', 'polite');
		// Sits in the stats line under the hero instead of floating over the page,
		// where it covered the bracket zoom controls and content on phones.
		syncChip.className = 'tn-collab-chip';
		syncChip.setAttribute('data-tip', 'Results from other reeves appear here as they are recorded.');
		syncChipDot = document.createElement('span');
		syncChipDot.className = 'tn-collab-dot';
		syncChipDot.style.background = '#38a169';
		syncChipText = document.createElement('span');
		syncChipText.textContent = 'Live';
		syncChip.appendChild(syncChipDot);
		syncChip.appendChild(syncChipText);
		var _statline = document.querySelector('.tn-statline');
		if (_statline) { var _sep = document.createElement('span'); _sep.className = 'tn-stat-sep'; _sep.setAttribute('aria-hidden', 'true'); _sep.innerHTML = '&middot;'; _statline.appendChild(_sep); _statline.appendChild(syncChip); }
		else if (document.body) { syncChip.classList.add('tn-collab-chip-float'); document.body.appendChild(syncChip); }
		// Only claim "Live" while a bracket is actually running.
		if (!anyActive()) { syncChip.style.display = 'none'; if (syncChip.previousElementSibling && syncChip.previousElementSibling.classList.contains('tn-stat-sep')) syncChip.previousElementSibling.style.display = 'none'; }
	})();
	function setSyncState(live) {
		if (!syncChip) return;
		var _on = anyActive() || !live;
		syncChip.style.display = _on ? '' : 'none';
		if (syncChip.previousElementSibling && syncChip.previousElementSibling.classList.contains('tn-stat-sep')) syncChip.previousElementSibling.style.display = _on ? '' : 'none';
		if (live) {
			syncChipDot.style.background = '#38a169';
			syncChipText.textContent = 'Live';
		} else {
			syncChipDot.style.background = '#dd6b20';
			syncChipText.textContent = 'Reconnecting…';
		}
	}

	function anyActive() {
		var bd = TnConfig.bracketData || {};
		for (var k in bd) { if (bd[k] && bd[k].Bracket && bd[k].Bracket.Status === 'active') return true; }
		// A Quick Bracket draft on screen is live too: peers fill seats seconds apart.
		var sel = document.getElementById('tn-bv-bracket-select');
		var cur = sel ? parseInt(sel.value, 10) : 0;
		var box = document.getElementById('tn-bv-container');
		return !!(cur && window.TnQuickBracket && window.TnQuickBracket.isDraftBracket(cur)
			&& box && box.offsetParent !== null && box.querySelector('.tn-qb-toolbar'));
	}

	// Refetch a single bracket's matches + meta, then re-render if it's on screen.
	function refetchBracket(bid, rosterChanged) {
		if (!bid) return Promise.resolve();
		bid = parseInt(bid);
		var tid = TnConfig.tournamentId;
		var tok = window.tnBvReqBegin ? window.tnBvReqBegin(bid) : 0;
		return Promise.all([
			fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches').then(function(r) { return r.json(); }),
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r) { return r.json(); }),
			// Quick Bracket draft: Participants (seat map) is the whole state, so peers pull it too.
			window.tnSyncParticipants(bid, rosterChanged)
		]).then(function(res) {
			var md = res[0], bd = res[1], pd = res[2];
			// A newer fetch of this bracket supersedes this response (it writes + paints).
			var _stale = !!(TnConfig.bracketData[bid] && window.tnBvReqCurrent && !window.tnBvReqCurrent(bid, tok));
			if (!_stale) {
				// #26: a delta may reference a bracket another reeve just created. Seed a new
				// entry from the bracket list instead of bailing into a dead-end no-op.
				if (bd && bd.status === 0 && bd.brackets) {
					var br = bd.brackets.find(function(b) { return parseInt(b.BracketId) === bid; });
					if (br) {
						if (!TnConfig.bracketData[bid]) TnConfig.bracketData[bid] = { Bracket: br, Participants: [] };
						else TnConfig.bracketData[bid].Bracket = br;
					}
				}
				if (md && md.status === 0 && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].Matches = md.matches;
				if (pd && pd.status === 0 && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].Participants = pd.participants || [];
			}
			if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
			// Re-render / leaderboard step, run after the optional points-standings fetch.
			var _after = function() {
				var sel = document.getElementById('tn-bv-bracket-select');
				var curBid = sel ? parseInt(sel.value) : 0;
				if (bid === curBid && typeof tnRenderBracketViz === 'function') {
					if (window.tnQrEntryOpen && window.tnQrEntryOpen() && window.tnQrOpenMatchChanged && window.tnQrOpenMatchChanged(bid)) {
						// The match under the open quick-result bar changed on another device: its
						// buttons are stale, so close it and repaint rather than invite a wrong result.
						tnRenderBracketViz(bid);
						if (window.tnToast) window.tnToast('The match you had open changed on another device. Check the fighters and record again.', 5000);
					} else if (window.tnQrEntryOpen && window.tnQrEntryOpen()) {
						// Local user has an open quick-result bar on the on-screen bracket —
						// deferring avoids destroying their in-progress entry. The poll loop
						// flushes _tnPendingRerenderBid once the bar is closed.
						window._tnPendingRerenderBid = bid;
					} else if (window.TnQuickBracket && window.TnQuickBracket.holdRepaint(bid)) {
						// Quick Bracket editor open on this draft: the data above is stored; the
						// repaint is withheld and happens once when the editor closes.
					} else if (document.activeElement && document.activeElement.closest && document.activeElement.closest('#tn-bv-container .tn-points-wrap')) {
						// A scorer is typing in the points grid: patch peers' scores in place; if the
						// grid changed shape, repaint once they leave the cell.
						if (!(window.tnPointsPatch && window.tnPointsPatch(bid))) {
							var _ae = document.activeElement;
							_ae.addEventListener('blur', function onBlur() {
							_ae.removeEventListener('blur', onBlur);
							// Let the cell's own save land first, so the repaint shows it.
							var _try = function() { if (document.querySelector('#tn-bv-container [data-tn-saving="1"]')) { setTimeout(_try, 150); return; } tnRenderBracketViz(bid); };
							setTimeout(_try, 50);
						});
						}
					} else {
						window.tnPointsSafeRender(bid);
					}
				}
				if (typeof tnReloadLeaderboard === 'function') tnReloadLeaderboard();
					// Keep the Brackets-tab card (status, roster menus, placements) in step with the
					// other device too, so a stale card cannot offer actions on a finished bracket.
					// Off-screen cards are refreshed when the Brackets tab is next opened.
					window.tnCardsChanged([bid]);
				};
			// #19: a Points bracket's per-cell standings live outside the matches payload,
			// so a peer's point_score/points_round change would otherwise never show. Pull
			// fresh standings before re-rendering (non-fatal if the endpoint is unavailable).
			// Done even when superseded: the newer fetch (e.g. tnRefreshAndRender) doesn't
			// pull point standings, and _after only repaints from the store (newest data).
			var _isPts = TnConfig.bracketData[bid] && TnConfig.bracketData[bid].Bracket && TnConfig.bracketData[bid].Bracket.Method === 'points';
			if (_isPts) {
				return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/pointstandings')
					.then(function(r) { return r.json(); })
					.then(function(ps) { if (ps && ps.status === 0 && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].PointStandings = ps.standings || []; })
					.catch(function() { /* non-fatal: keep prior standings */ })
					.then(_after);
			}
			// Superseded, non-points: the newer fetch writes + paints the matches.
			if (!_stale) _after();
		}).catch(function(err) {
			console.warn('[tn-collab] bracket refetch failed', err);
			if (window.tnShowStaleWarning) tnShowStaleWarning();
			// #25: reject so Promise.all in applyDeltas / fullResync rejects and the seq
			// cursor is left in place rather than advanced past an unsynced change.
			throw err;
		});
	}

	// Full resync: refetch every known bracket (used when the delta feed reports resync).
	function fullResync() {
		var bids = Object.keys(TnConfig.bracketData || {});
		if (!bids.length) return Promise.resolve();
		return Promise.all(bids.map(function(b) { return refetchBracket(parseInt(b), true); }));
	}

	// #10: light bracket-list refresh — pulls the brackets list and refreshes each
	// bracket's meta (status/method/name → pills) WITHOUT refetching every bracket's
	// matches. Used when the server emits a tournament-scoped 'tournament_updated'.
	function lightBracketListRefresh() {
		return fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/brackets')
			.then(function(r) { return r.json(); })
			.then(function(bd) {
				if (bd && bd.status === 0 && bd.brackets) {
					bd.brackets.forEach(function(br) {
						var id = parseInt(br.BracketId);
						if (TnConfig.bracketData[id]) TnConfig.bracketData[id].Bracket = br;
						else TnConfig.bracketData[id] = { Bracket: br, Participants: [] };
					});
				}
			})
			.catch(function() { /* non-fatal: pills just stay as-is until next sync */ });
	}

	function applyDeltas(data) {
		if (data.resync) { return fullResync().then(function() { clientSeq = data.seq; }); }
		var events = data.events || [];
		var bracketsToRefetch = {};
		var lastActor = '';
		var tournamentTouched = false;
		// Backstop for the ActionId registry: a change made by this same account (e.g.
		// in a tab whose registry was lost) still refetches, but isn't toasted as a peer's.
		var selfId = parseInt(TnConfig.currentUserId, 10) || 0;
		var peerTouched = false;
		var rosterTouched = false;
		var teamsTouched = false, pointsTouched = false, newBracketBy = '';
		events.forEach(function(ev) {
			// An ironman fight whose reply was lost shows up here: it was saved.
			if (ev.Type === 'ironman_win' && window.tnIronmanSettlePending) window.tnIronmanSettlePending(ev);
			if (ev.Type === 'ironman_correct' && ev.Payload && window.tnIronmanForgetFixes) window.tnIronmanForgetFixes(parseInt(ev.BracketId, 10) || 0, parseInt(ev.Payload.match_id, 10) || 0);
			if (window.tnIsOwnAction && window.tnIsOwnAction(ev.ActionId, parseInt(ev.Seq, 10) || 0)) return; // echo — already applied locally
			var _isPeer = !selfId || parseInt(ev.ActorId, 10) !== selfId;
			if (_isPeer) peerTouched = true;
			// A peer's placement/removal can add a registrant or change their brackets.
			if (ev.Type === 'participant_placed' || ev.Type === 'participant_removed' || ev.Type === 'registration_status' || ev.Type === 'roster_changed') rosterTouched = true;
			// Setup changes (TD-F7): team edits, standings points, a bracket added elsewhere.
			if (ev.Type === 'roster_changed') teamsTouched = true;
			if (ev.Type === 'standings_points') {
				if (ev.Payload && Array.isArray(ev.Payload.points)) TnConfig.standingsPoints = ev.Payload.points;
				pointsTouched = true;
			}
			if (ev.Type === 'bracket_added' && _isPeer && ev.BracketId && !document.getElementById('tn-bracket-' + ev.BracketId)) {
				newBracketBy = ev.ActorName || 'Another organizer';
			}
			// #10: a bracket-scoped event ('bracket_updated' etc.) refetches that
			// bracket; a tournament-scoped 'tournament_updated' (no bracket id) does
			// a light bracket-list refresh instead of a per-bracket refetch.
			if (ev.BracketId) bracketsToRefetch[ev.BracketId] = bracketsToRefetch[ev.BracketId] || window.tnIsRosterEvent(ev.Type);
			else if (ev.Type === 'tournament_updated') tournamentTouched = true;
			if (_isPeer && ev.ActorName) lastActor = ev.ActorName;
		});
		var bids = Object.keys(bracketsToRefetch);
		if (rosterTouched && window.tnRefreshRoster) window.tnRefreshRoster();
		if (teamsTouched && TnConfig.canManage && typeof window.tnRenderTeamsRoster === 'function') {
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/registeredteams')
				.then(function(r) { return r.json(); })
				.then(function(r) { if (r && r.status === 0 && r.teams) { TnConfig.registeredTeams = r.teams; window.tnRenderTeamsRoster(); } })
				.catch(function() {});
		}
		if (pointsTouched) {
			if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
			if (typeof tnReloadLeaderboard === 'function') tnReloadLeaderboard();
		}
		// A bracket added on another device has no card or tab here: the page is built on the
		// server, so offer a reload rather than leave this screen silently out of date.
		if (newBracketBy && window.tnToast) {
			window.tnToast(newBracketBy + ' added a bracket. Tap to reload and see it.', 10000, { onClick: function() { window.location.reload(); } });
		}
		// #25: no work to do (all echoes) is a successful sync — advance the cursor.
		// When there IS work, advance ONLY after every refetch fulfills so a failed
		// refetch leaves the cursor in place (and skips the success toast).
		if (!bids.length && !tournamentTouched) { clientSeq = data.seq; if (window.tnPruneOwnActions) window.tnPruneOwnActions(clientSeq); return Promise.resolve(); }
		var work = bids.map(function(b) { return refetchBracket(parseInt(b)); });
		if (tournamentTouched) work.push(lightBracketListRefresh());
		return Promise.all(work).then(function() {
			clientSeq = data.seq;
			if (window.tnPruneOwnActions) window.tnPruneOwnActions(clientSeq);
			// A tournament-only change (no bracket refetch) has no per-bracket toast.
			if (!bids.length) return;
			if (!window.tnToast || !peerTouched) return;
			// Give the toast a bracket label + a jump affordance when the changed
			// bracket isn't the one currently on screen.
			var changedBid = parseInt(bids[0]);
			var pill = document.querySelector('.tn-bk-pill[data-bid="' + changedBid + '"]');
			// Read the pill label WITHOUT the #36 presence badge that may be appended to it.
			var bname = 'Bracket ' + changedBid;
			if (pill) {
				var _pc = pill.cloneNode(true);
				var _pb = _pc.querySelector('.tn-presence-badge');
				if (_pb) _pb.parentNode.removeChild(_pb);
				bname = _pc.textContent.trim();
			}
			var inp = document.getElementById('tn-bv-bracket-select');
			var curBid = inp ? parseInt(inp.value) : 0;
			var offscreen = (bids.length === 1 && changedBid && changedBid !== curBid);
			var msg = (lastActor ? (lastActor + ' updated ') : 'Updated ') + bname + (offscreen ? ' — tap to view' : '');
			// #26: only offer the jump affordance when there is actually a pill/tab to
			// jump to — a bracket just seeded from a peer has no UI target yet.
			var opts = (offscreen && pill && typeof window.tnGoToBracket === 'function')
				? { onClick: function() { window.tnGoToBracket(changedBid); } }
				: null;
			window.tnToast(msg, 3200, opts);
		});
	}

	function poll() {
		// Flush any re-render deferred while the user had a quick-result bar open,
		// now that it's closed (see refetchBracket / #71).
		if (window._tnPendingRerenderBid && !(window.tnQrEntryOpen && window.tnQrEntryOpen())) {
			var pend = window._tnPendingRerenderBid;
			window._tnPendingRerenderBid = null;
			var psel = document.getElementById('tn-bv-bracket-select');
			var pcur = psel ? parseInt(psel.value) : 0;
			if (parseInt(pend) === pcur && typeof tnRenderBracketViz === 'function') tnRenderBracketViz(pend);
		}
		if (paused || inFlight) return;   // skip this tick if a cycle is still in flight
		inFlight = true;
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/seq')
			.then(function(r) { return r.json(); })
			.then(function(d) {
				// #27: a response arrived — the heartbeat is alive again.
				seqFailures = 0; setSyncState(true);
				if (!d || d.status !== 0) return;
				if (clientSeq === null) { clientSeq = d.seq; return; }
				// Self-heal: server reset/lost its seq (memcache flush, restart) — it now
				// reports a value below our cursor. Rather than stall silently, resync.
				if (d.reset || d.seq < clientSeq) {
					return fullResync().then(function() { clientSeq = d.seq; });
				}
				if (d.seq > clientSeq) {
					return fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/changes&since=' + clientSeq)
						.then(function(r) { return r.json(); })
						.then(function(cd) { if (cd && cd.status === 0) return applyDeltas(cd); });
				}
			})
			.catch(function(err) {
				console.warn('[tn-collab] seq poll failed', err);
				// #27: count consecutive failures; surface "Reconnecting…" once past the
				// threshold so a stalled heartbeat isn't invisible.
				seqFailures++;
				if (seqFailures >= RECONNECT_AFTER) setSyncState(false);
			})
			.finally(function() { inFlight = false; });
	}

	function schedule() {
		if (timer) clearTimeout(timer);
		if (paused) return;
		var interval = (Date.now() < nudgeUntil) ? 750 : (anyActive() ? 1000 : 5000);
		timer = setTimeout(function() { poll(); schedule(); }, interval);
	}

	// Other client code calls this after a local edit to poll faster briefly.
	window.tnCollabNudge = function() { nudgeUntil = Date.now() + 4000; schedule(); };
	// Allow optimistic handlers to keep our cursor ahead of our own writes.
	// Every seq-returning local write (results, resets, ironman wins, point scores)
	// lands here, so it's also where the standings become stale.
	// Only step the cursor over our own event when it is the very next one: if a
	// peer's event with a lower seq is still unfetched (two saves at once), jumping to
	// our seq would make the poll skip the peer's event for good (recscore 3). In that
	// case keep the cursor and poll soon; our own event is filtered by tnIsOwnAction.
	window.tnCollabBumpSeq = function(seq) {
		if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
		if (typeof seq !== 'number') return;
		if (seq === (clientSeq || 0) + 1) clientSeq = seq;
		else if (seq > (clientSeq || 0) && window.tnCollabNudge) window.tnCollabNudge();
	};

	document.addEventListener('visibilitychange', function() {
		if (document.hidden) { paused = true; if (timer) { clearTimeout(timer); timer = null; } }
		else { paused = false; poll(); schedule(); }
	});

	// Seed cursor, then start.
	fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/seq')
		.then(function(r) { return r.json(); })
		.then(function(d) { if (d && d.status === 0) clientSeq = d.seq; })
		.catch(function() {})
		.finally(function() { schedule(); });
})();


// ============================================================
// #36 — Reeve presence ("others here" badges)
// Reeve-only. On an ~8s heartbeat AND on bracket switch, POST the current selected
// bracket to /presence and render a subtle FA5 eye-icon "+N" badge of the OTHER
// reeves on each bracket switcher pill and the mobile deck header. Self is excluded
// via TnConfig.currentUserId; when own id is unknown we badge only 2+ present.
// ============================================================
(function() {
	if (TnConfig.spectator || !TnConfig.loggedIn) return;
	if (!(TnConfig.canManage || TnConfig.isOrganizerReeve || TnConfig.isBracketRunner)) return;

	var HEARTBEAT_MS = 8000;
	var selfId = parseInt(TnConfig.currentUserId, 10) || 0;
	var timer = null, paused = document.hidden;   // a background tab starts paused
	var lastPresence = [];

	function currentBid() {
		var sel = document.getElementById('tn-bv-bracket-select');
		return sel ? (parseInt(sel.value, 10) || 0) : 0;
	}

	// Group presence by bracket id, tracking total present + others (excluding self).
	function othersByBracket(presence) {
		var byBid = {};
		(presence || []).forEach(function(p) {
			var bid = parseInt(p.BracketId, 10) || 0;
			if (!bid) return;
			if (!byBid[bid]) byBid[bid] = { total: 0, others: 0, names: [] };
			byBid[bid].total++;
			if (selfId > 0 && parseInt(p.ReeveId, 10) === selfId) return;
			byBid[bid].others++;
			byBid[bid].names.push(p.Name || 'Reeve');
		});
		return byBid;
	}

	// How many to show: exact "others" when we know our own id, else only badge a
	// crowd of 2+ (we can't tell which entry is us). Never badge 0.
	function badgeCount(info) {
		if (!info) return 0;
		return selfId > 0 ? info.others : (info.total >= 2 ? info.total : 0);
	}

	function renderBadge(host, info) {
		if (!host) return;
		var existing = host.querySelector('.tn-presence-badge');
		var n = badgeCount(info);
		if (n <= 0) { if (existing) existing.parentNode.removeChild(existing); return; }
		var names = (info && info.names && info.names.length) ? info.names.join(', ') : '';
		var tip = n + ' other reeve' + (n === 1 ? '' : 's') + ' here' + (names ? ': ' + names : '');
		if (!existing) {
			existing = document.createElement('span');
			existing.className = 'tn-presence-badge';
			host.appendChild(existing);
		}
		existing.innerHTML = '<i class="fas fa-eye"></i>+' + n;
		existing.setAttribute('data-tip', tip);
	}

	function render() {
		var byBid = othersByBracket(lastPresence);
		// Bracket switcher pills (Run Tournament tab).
		var pills = document.querySelectorAll('#tn-tab-bracketviz .tn-bk-pill[data-bid]');
		Array.prototype.forEach.call(pills, function(pill) {
			var bid = parseInt(pill.getAttribute('data-bid'), 10) || 0;
			renderBadge(pill, byBid[bid]);
		});
		// Mobile deck header for the active bracket (the deck is mobile-only).
		if (window.TnMobile && TnMobile.isMobile()) {
			var deckHeader = document.querySelector('#tn-nextup .tn-nu-header');
			renderBadge(deckHeader, byBid[currentBid()]);
		}
	}

	function heartbeat() {
		var fd = new FormData();
		fd.append('BracketId', currentBid());
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/presence', { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.then(function(d) { if (d && d.status === 0) { lastPresence = d.presence || []; render(); } })
			.catch(function() { /* presence is best-effort — silent on failure */ });
	}

	function schedule() {
		if (timer) clearTimeout(timer);
		if (paused) return;
		timer = setTimeout(function() { heartbeat(); schedule(); }, HEARTBEAT_MS);
	}

	// Re-POST immediately when the reeve switches brackets via the pills, so the
	// server sees the new bracket and peers' badges update without an 8s wait.
	document.addEventListener('click', function(ev) {
		var pill = ev.target.closest && ev.target.closest('#tn-tab-bracketviz .tn-bk-pill[data-bid]');
		if (pill) setTimeout(heartbeat, 0);
	});
	// Re-apply badges after a view-mode flip (the deck header is rebuilt).
	var root = document.getElementById('tn-root');
	if (root) root.addEventListener('tn:viewmodechange', function() { setTimeout(render, 0); });

	document.addEventListener('visibilitychange', function() {
		if (document.hidden) { paused = true; if (timer) { clearTimeout(timer); timer = null; } }
		else { paused = false; heartbeat(); schedule(); }
	});

	if (!paused) heartbeat();
	schedule();
})();
