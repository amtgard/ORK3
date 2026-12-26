// Tournament page: Actions on a running bracket: finish, reopen, end a Swiss early, the ironman clock and fights.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ── Shared bracket actions (ironman clock, finish, reopen, undo) ──
// One refresh after any of these: the Run view, the Brackets-tab card and standings.
window.tnBracketChanged = function(bid) {
	if (typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(bid);
	else if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(bid);
};
// Seconds left on a shared ironman clock, on the server's clock. The skew between this
// device and the server is measured once (a brackets fetch timed on arrival).
window.tnIronmanRemaining = function(t) {
	if (!t) return 0;
	if (t.State !== 'running') return Number(t.RemainingSeconds) || 0;
	if (window._tnSrvSkew == null && !window._tnSkewBusy) {
		window._tnSkewBusy = true;
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/brackets', { credentials: 'same-origin' })
			.then(function(r) { return r.json(); })
			.then(function(d) {
				var arrived = Date.now() / 1000;
				(d && d.brackets || []).some(function(b) {
					if (b.Timer && b.Timer.ServerNow) { window._tnSrvSkew = arrived - Number(b.Timer.ServerNow); return true; }
					return false;
				});
				if (window._tnSrvSkew == null) window._tnSrvSkew = 0;
				(d && d.brackets || []).forEach(function(b) {
					var bd = TnConfig.bracketData[parseInt(b.BracketId, 10)];
					if (bd && bd.Bracket) bd.Bracket.Timer = b.Timer;
				});
			})
			.catch(function() { window._tnSrvSkew = 0; });
	}
	var skew = window._tnSrvSkew || 0;
	var endAt = Number(t.ServerNow) + Number(t.RemainingSeconds);
	return endAt - (Date.now() / 1000 - skew);
};
// POST one clock operation: start | pause | resume | addtime | reset | end | expire.
window.tnIronmanTimerOp = function(bid, op, btn, extra, quiet) {
	if (btn) btn.disabled = true;
	var fd = new FormData();
	fd.append('TournamentId', TnConfig.tournamentId);
	fd.append('Op', op);
	if (extra && extra.Seconds) fd.append('Seconds', extra.Seconds);
	if (window.tnTagAction) window.tnTagAction(fd);
	if (window.tnCollabNudge) window.tnCollabNudge();
	return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/ironmantimer', { method: 'POST', body: fd, credentials: 'same-origin' })
		.then(function(r) { return r.json(); })
		.then(function(d) {
			if (btn) btn.disabled = false;
			if (d && d.status === 0) {
				if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
				var bd = TnConfig.bracketData[bid];
				if (bd && bd.Bracket && d.timer !== undefined) bd.Bracket.Timer = d.timer;
				if (d.finalized) { window.tnToast(op === 'expire' ? 'Time is up. The ironman is finished.' : 'Ironman finished.'); }
				window.tnBracketChanged(bid);
				return true;
			}
			// Another device may already have moved the clock: show the current state.
			if (!quiet) window.tnToast((d && d.error) || 'Could not change the clock.');
			window.tnBracketChanged(bid);
			return false;
		})
		.catch(function() { if (btn) btn.disabled = false; if (quiet) window.tnResync({ bids: bid }); else window.tnLost(op === 'end' ? 'the ironman may or may not have been finished' : 'the clock may or may not have changed', { bids: bid }); });
};
// Finish an ironman (timed: End Early; untimed: Finish) after an in-page confirm.
window.tnIronmanFinish = function(bid, early) {
	bid = parseInt(bid, 10) || 0;
	var bd = TnConfig.bracketData[bid] || {};
	var n = (bd.Matches || []).filter(function(m) { return m.Result; }).length;
	tnConfirm({
		title: early ? 'End the ironman early?' : 'Finish the ironman?',
		body: 'Fighting stops and the current standings (' + n + ' fight' + (n === 1 ? '' : 's') + ' recorded) become the final results. You can reopen the bracket later if a fight needs correcting.',
		confirmLabel: early ? 'End now' : 'Finish',
		danger: !!early,
		onConfirm: function() { window.tnIronmanTimerOp(bid, 'end'); }
	});
};
// Reopen a finished Points or Ironman bracket (results kept) for corrections.
window.tnReopenBracket = function(bid) {
	bid = parseInt(bid, 10) || 0;
	var bd = TnConfig.bracketData[bid] || {};
	var _rm = bd.Bracket ? bd.Bracket.Method : '';
	var isPts = _rm === 'points';
	tnConfirm({
		title: 'Reopen this bracket?',
		body: isPts
			? 'Scoring unlocks so scores can be corrected. Every score is kept; the standings stop being final until you finalize again.'
			: _rm === 'ironman'
				? 'Fights can be recorded or undone again. Every fight is kept; the standings stop being final until you finish again.'
				: 'Results can be reset and fighters set back to Active again. Every result is kept; the standings stop being final until the bracket finishes again.',
		confirmLabel: 'Reopen',
		onConfirm: function() {
			var fd = new FormData();
			fd.append('BracketId', bid);
			if (window.tnTagAction) window.tnTagAction(fd);
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/reopenbracket', { method: 'POST', body: fd, credentials: 'same-origin' })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					if (!d || d.status !== 0) { window.tnToast((d && d.error) || 'Could not reopen the bracket.'); window.tnBracketChanged(bid); return; }
					window.tnToast('Bracket reopened.');
					window.tnBracketChanged(bid);
				})
				.catch(function() { window.tnLost('the bracket may or may not have been reopened', { bids: bid }); });
		}
	});
};
// Swiss "End after this round": which round becomes the last. Mirrors the server
// (EndSwissAfterRound): the latest paired round with a fought result; a freshly paired
// round nobody has fought yet is dropped. total = rounds drawn now.
window.tnSwissEndPlan = function(bd) {
	var paired = 0, total = 0, fought = {};
	((bd && bd.Matches) || []).forEach(function(m) {
		if ((m.BracketSide || 'winners') !== 'winners') return;
		var r = parseInt(m.Round, 10) || 0;
		total = Math.max(total, r);
		if (m.Voided && m.Voided !== '0' && parseInt(m.Voided, 10) !== 0) return;
		var a = parseInt(m.Participant1Id, 10) > 0, b = parseInt(m.Participant2Id, 10) > 0;
		if (a || b) paired = Math.max(paired, r);
		if (m.Result && a && b && parseInt(m.AutoResolved, 10) !== 1) fought[r] = true;
	});
	var last = (paired > 1 && !fought[paired]) ? paired - 1 : paired;
	return { last: last, total: total, dropPaired: paired > last };
};
// Ask, then end a running Swiss after the round in play (later rounds are removed).
window.tnEndSwissEarly = function(bid) {
	bid = parseInt(bid, 10) || 0;
	var bd = TnConfig.bracketData[bid] || {};
	var plan = window.tnSwissEndPlan(bd);
	var _cfgR = parseInt((bd.Bracket && bd.Bracket.Rings) || 1, 10) || 1; // the rounds set up (Re-generate restores them)
	if (!plan.last) { window.tnToast('No round is paired yet.'); return; }
	var gone = plan.total > plan.last
		? (plan.total - plan.last === 1 ? 'Round ' + plan.total + ' is removed' : 'Rounds ' + (plan.last + 1) + '\u2013' + plan.total + ' are removed')
			+ (plan.dropPaired ? ' (round ' + (plan.last + 1) + ' is paired, but nobody has fought in it yet).' : '.')
		: '';
	tnConfirm({
		title: 'End this Swiss after round ' + plan.last + '?',
		body: '<p style="margin:0 0 8px">No more rounds are paired: round ' + plan.last + ' is the last. ' + tnEsc(gone) + '</p>'
			+ '<p style="margin:0">Once round ' + plan.last + ' is finished, Finish the bracket to record the standings (a tie for first asks: tiebreaker or joint winners). The removed rounds cannot be brought back: Reopen does not restore them, and Re-generate draw erases every result and draws ' + (_cfgR > 1 ? 'all ' + _cfgR + ' rounds' : 'the automatic number of rounds') + ' again from round 1.</p>',
		confirmLabel: 'End after round ' + plan.last,
		danger: true,
		onConfirm: function() {
			var fd = new FormData();
			fd.append('BracketId', bid);
			if (window.tnTagAction) window.tnTagAction(fd);
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/endswiss', { method: 'POST', body: fd, credentials: 'same-origin' })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					if (!d || d.status !== 0) { window.tnToast((d && d.error) || 'Could not end the Swiss.', 6000); window.tnBracketChanged(bid); return; }
					if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
					window.tnToast(d.note || ('This Swiss ends after round ' + plan.last + '.'), 7000);
					window.tnBracketChanged(bid);
				})
				.catch(function() { window.tnLost('the Swiss may or may not have been ended', { bids: bid }); });
		}
	});
};
// Finish a running drawn bracket that has nothing left to fight (e.g. reopened, then
// nothing changed). Same completebracket route as the elimination waive paths.
window.tnFinishBracket = function(bid) {
	bid = parseInt(bid, 10) || 0;
	if (!bid) return;
	var _fm = (TnConfig.bracketData[bid] && TnConfig.bracketData[bid].Bracket && TnConfig.bracketData[bid].Bracket.Method) || '';
	tnConfirm({
		title: 'Finish this bracket?',
		body: 'Nothing is left to fight. Finishing records the final standings.'
			+ ((_fm === 'round-robin' || _fm === 'swiss') ? ' If fighters are tied for first, you then choose: run a tiebreaker or accept joint winners.' : '')
			+ ' You can reopen the bracket later to correct a result.',
		confirmLabel: 'Finish',
		onConfirm: function() {
			var fd = new FormData();
			fd.append('BracketId', bid);
			if (window.tnTagAction) window.tnTagAction(fd);
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/completebracket', { method: 'POST', body: fd, credentials: 'same-origin' })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					if (!d || d.status !== 0) { window.tnToast((d && d.error) || 'Could not finish the bracket.', 5000); window.tnBracketChanged(bid); return; }
					if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
					// Tied for first: the bracket is complete, not finalized; the banner asks.
					if (d.tied && d.tied.length) { window.tnToast(d.note || 'Tied for first: choose a tiebreaker or joint winners.', 7000); window.tnBracketChanged(bid); return; }
					window.tnToast('Bracket finished.');
					window.tnBracketChanged(bid);
				})
				.catch(function() { window.tnLost('the bracket may or may not have been finished', { bids: bid }); });
		}
	});
};
// ---- Ironman: record one fight (the pad: a ring's fighter tiles and its quick entry) ----
// The request carries the ring as this screen shows it (LastFightNum = number of the
// ring's latest fight, 0 = none): if another scorer recorded the ring meanwhile the
// server refuses it as stale, so one real fight is never saved twice. A retry after a
// timeout reuses the same ActionId (and LastFightNum) only while the ring still looks the
// same, so a save that did land is answered as a duplicate instead of a second win; once
// the ring shows a newer fight, a tap is a new fight (TnIronman.retryStillValid).
// No loser is sent: an ironman records winners only.
// Resolves with the server reply (status 0 or a refusal); rejects on network/timeout.
window._tnImPendingRetry = window._tnImPendingRetry || {};
// The fight this screen saved last on each ring (bid_ring => { fn, fid, t }).
window._tnImOwnLast = window._tnImOwnLast || {};
// The ring's latest fight as this screen shows it: [fight number, match id] (0 = none).
// A fight this screen has just saved counts even when a list fetched before it lands after
// it (match ids only grow), so the next tap is not refused as stale; a stale refusal, an
// undo or an erase forgets it.
window.tnIronmanRingLastFight = function(bid, ring) {
	var bd = TnConfig.bracketData[bid];
	var lf = window.TnIronman.ringLastFight((bd && bd.Matches) || [], ring);
	var own = window._tnImOwnLast[bid + '_' + ring];
	if (own && own.fid > lf[1] && Date.now() - own.t < 60000) return [own.fn, own.fid];
	return lf;
};
window.tnIronmanForgetOwn = function(bid, ring) {
	Object.keys(window._tnImOwnLast).forEach(function(k) {
		if (k === bid + '_' + ring || (!ring && k.indexOf(bid + '_') === 0)) delete window._tnImOwnLast[k];
	});
};
// The pad's recorder (TnIronman.createPad), one per page so a save queued on a ring
// outlives a repaint of the view.
window.tnIronmanPad = function() {
	if (!window._tnImPad) window._tnImPad = window.TnIronman.createPad();
	return window._tnImPad;
};
// Reload one bracket's fights (before a ring's next save, after a lost reply).
window.tnIronmanReloadFights = function(bid) {
	return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches', { credentials: 'same-origin', cache: 'no-store' })
		.then(function(r) { return r.json(); })
		.then(function(d) { if (d && d.status === 0 && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].Matches = d.matches || []; });
};
// Record one fight from the pad. Never blocks a tap: it is queued behind the ring's save in
// flight, if any, and sent once that one has answered (TnIronman.createPad). h: { onDone(reply),
// onLost(err) }. Resolves 'ok' | 'refused' | 'lost'.
window.tnIronmanRecord = function(bid, ring, winnerId, h) {
	h = h || {};
	// The ring as the scorer saw it when tapping: a tap made after the screen showed a lost
	// save's fight is a new fight, never a retry of that save (tnIronmanPending).
	var tapSeen = window.tnIronmanRingLastFight(bid, ring);
	return window.tnIronmanPad().record({
		key: bid + '_' + ring,
		send: function() { return window.tnIronmanSend(bid, ring, winnerId, tapSeen); },
		reload: function() { return window.tnIronmanReloadFights(bid); },
		onDone: h.onDone,
		onLost: h.onLost
	});
};
// A fight whose reply was lost (timeout / network), per bracket, ring and winner, kept
// until the server gives a definite answer, the change feed shows it saved, or the ring
// changes on screen.
// tapSeen: the ring's latest fight as the screen showed it when this tap was made.
window.tnIronmanPending = function(bid, ring, winnerId, tapSeen) {
	var key = bid + '_' + ring + '_' + winnerId;
	var p = window._tnImPendingRetry[key];
	if (!p) return null;
	if (window._tnImSeenWins[p.actionId]) { delete window._tnImPendingRetry[key]; return null; } // the feed showed it saved
	if (window.TnIronman.retryStillValid(p, window.tnIronmanRingLastFight(bid, ring), Date.now())) return p;
	// The ring moved on by exactly that save (it landed; the reply was lost) and the tap was
	// made before the screen showed it: the scorer is re-tapping that save, so it goes again
	// with its id and the server answers "already saved", never a second win. A tap made
	// after the screen showed the saved fight is a new fight.
	var bd = TnConfig.bracketData[bid];
	var tappedBefore = !tapSeen || (tapSeen[0] === p.last && tapSeen[1] === p.lastId);
	if (tappedBefore && Date.now() - p.t < window.TnIronman.RETRY_MS && window.TnIronman.retryLanded(p, (bd && bd.Matches) || [], ring)) return p;
	delete window._tnImPendingRetry[key];
	return null;
};
// ironman_win ActionIds the change feed has shown (id => time seen): such a save landed, so a
// reply lost later for it never leaves a retry behind.
window._tnImSeenWins = window._tnImSeenWins || {};
window.tnIronmanSettledText = function(bid, ring, winnerId) {
	var bd = TnConfig.bracketData[parseInt(bid, 10)] || {};
	var who = ((bd.Participants || []).filter(function(x) { return (parseInt(x.ParticipantId, 10) || 0) === winnerId; })[0]) || {};
	var multi = !!(bd.Bracket && (parseInt(bd.Bracket.Rings, 10) || 1) > 1);
	return 'The fight that had no reply was saved: ' + (who.Alias || who.Persona || 'the winner') + ' won' + (multi ? ' on ring ' + ring : '') + '.';
};
// The change feed shows a fight whose reply was lost: it was saved. Say so, so the scorer
// doesn't record it again, and forget the retry.
window.tnIronmanSettlePending = function(ev) {
	if (!ev || !ev.ActionId) return;
	var now = Date.now();
	window._tnImSeenWins[ev.ActionId] = now;
	Object.keys(window._tnImSeenWins).forEach(function(k) { if (now - window._tnImSeenWins[k] > window.TnIronman.RETRY_MS) delete window._tnImSeenWins[k]; });
	Object.keys(window._tnImPendingRetry).forEach(function(key) {
		var p = window._tnImPendingRetry[key];
		if (!p || p.actionId !== ev.ActionId) return;
		delete window._tnImPendingRetry[key];
		window.tnToast(window.tnIronmanSettledText(ev.BracketId, p.ring, p.winnerId), 7000);
	});
};
// Taps refused (stale: queued behind a save or sent from a screen another scorer moved on;
// or the clock stopped, the bracket finished...): one message naming every tap not saved,
// and one repaint, once the refusals stop.
window._tnImStale = window._tnImStale || {};
window.tnIronmanRefusedNote = function(bid, ring, winnerId, d) {
	var n = window._tnImStale[bid] || (window._tnImStale[bid] = { msgs: [], undone: false, taps: [] });
	var msg = (d && d.error) || (d && d.stale ? 'Another scorer just recorded this ring. Check who holds it, then record again.' : 'The fight was not saved.');
	if (n.msgs.indexOf(msg) < 0) n.msgs.push(msg);
	n.undone = n.undone || !!(d && d.undone);
	var bd = TnConfig.bracketData[bid] || {};
	var who = ((bd.Participants || []).filter(function(x) { return (parseInt(x.ParticipantId, 10) || 0) === winnerId; })[0]) || {};
	var multi = (parseInt((bd.Bracket && bd.Bracket.Rings) || 1, 10) || 1) > 1;
	n.taps.push((who.Alias || who.Persona || 'a fighter') + ' won' + (multi ? ' (ring ' + ring + ')' : ''));
	clearTimeout(n.timer);
	n.timer = setTimeout(function() {
		delete window._tnImStale[bid];
		window.tnToast(n.msgs.join(' ') + ' Not saved: ' + n.taps.join(', ') + '.', n.undone || n.taps.length > 1 ? 9000 : 6000, { assertive: true });
		if (typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(bid);
	}, 400);
};
window.tnIronmanSend = function(bid, ring, winnerId, tapSeen) {
	bid = parseInt(bid, 10) || 0; ring = parseInt(ring, 10) || 1; winnerId = parseInt(winnerId, 10) || 0;
	var key = bid + '_' + ring + '_' + winnerId;
	var lf = window.tnIronmanRingLastFight(bid, ring);
	var last = lf[0], lastId = lf[1];
	var pend = window.tnIronmanPending(bid, ring, winnerId, tapSeen);
	var actionId;
	if (pend) {
		// The same fight, retried: same ActionId and the ring as it looked then, so the
		// server answers "already saved" (or "since undone") instead of saving it twice.
		actionId = pend.actionId; last = pend.last; lastId = pend.lastId;
	} else {
		actionId = window.tnNewActionId ? window.tnNewActionId() : '';
	}
	if (window.tnRegisterAction) window.tnRegisterAction(actionId);
	if (window.tnCollabNudge) window.tnCollabNudge();
	var fd = new FormData();
	fd.append('WinnerId', winnerId);
	fd.append('TournamentId', TnConfig.tournamentId);
	fd.append('RingNumber', ring);
	fd.append('LastFightNum', last);
	fd.append('LastFightId', lastId);
	fd.append('ActionId', actionId);
	var _ac = new AbortController();
	var _to = setTimeout(function() { _ac.abort(); }, 9000);
	return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/ironmanwin', { method: 'POST', body: fd, signal: _ac.signal })
		.then(function(r) { return r.json(); })
		.then(function(d) {
			// A definite answer: the lost-reply retry for this fight is resolved.
			delete window._tnImPendingRetry[key];
			if (d && d.status === 0) {
				if (typeof d.seq === 'number' && d.seq > 0 && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
				if (d.Duplicate) window.tnToast('That fight was already saved (#' + (parseInt(d.FightNum, 10) || '?') + '): nothing was recorded twice.', 5000);
				// The ring's new latest fight, until the matches refetch brings the real row:
				// the next tap on this ring must carry this fight number and id.
				var bd = TnConfig.bracketData[bid];
				var fn = parseInt(d.FightNum, 10) || 0;
				var fid = parseInt(d.FightId, 10) || 0;
				if (fn && fid && !d.Duplicate) window._tnImOwnLast[bid + '_' + ring] = { fn: fn, fid: fid, t: Date.now() };
				if (bd && fn && !(bd.Matches || []).some(function(m) { return (parseInt(m.Order, 10) || 0) === fn && (parseInt(m.RingNumber, 10) || 1) === ring; })) {
					bd.Matches = (bd.Matches || []).concat([{ MatchId: 'local-' + fn, _fightId: fid, BracketId: bid, Order: fn, Match: fn, Round: 1, RingNumber: ring,
						Participant1Id: winnerId, Participant2Id: 0, Result: '1-wins', Voided: 0, Counts: 1, BracketSide: 'winners', _local: 1 }]);
				}
				return d;
			}
			if (d && d.stale) {
				// Another scorer changed this ring (or this fight was undone since): say so
				// once for every tap refused in a row, and show the ring as it is now.
				window.tnIronmanForgetOwn(bid, ring);
				window.tnIronmanRefusedNote(bid, ring, winnerId, d);
			}
			return d || { status: 1, error: 'No answer from the server.' };
		})
		.catch(function(err) {
			// The fight may have been saved before the reply was lost: remember the action so
			// a retry of the same fight is deduplicated by the server. If the change feed has
			// already shown it saved, there is nothing to retry: say so.
			if (window._tnImSeenWins[actionId]) {
				delete window._tnImPendingRetry[key];
				window.tnToast(window.tnIronmanSettledText(bid, ring, winnerId), 7000);
				if (err && typeof err === 'object') err.tnSettled = true; // the pad says nothing more
			} else if (!window._tnImPendingRetry[key]) {
				window._tnImPendingRetry[key] = { winnerId: winnerId, ring: ring, last: last, lastId: lastId, actionId: actionId, t: Date.now() };
			}
			if (window.tnUnregisterAction) window.tnUnregisterAction(actionId);
			throw err;
		})
		.finally(function() { clearTimeout(_to); });
};
window._tnImUndoPending = window._tnImUndoPending || {};
// Take back the latest fight on one ring. FightNum is the fight the reeve saw last; if
// another fight landed since, the server refuses (stale) and the view repaints.
window.tnIronmanUndo = function(bid, ring, fightNum, btn) {
	if (btn) btn.disabled = true;
	var fd = new FormData();
	fd.append('TournamentId', TnConfig.tournamentId);
	fd.append('RingNumber', ring);
	fd.append('FightNum', fightNum);
	// Same fight retried after a lost reply: same ActionId, so the server answers "already undone".
	var key = bid + '_' + ring + '_' + fightNum + '_' + window.tnIronmanRingLastFight(bid, ring)[1];
	var actionId = window._tnImUndoPending[key] || window.tnNewActionId();
	window.tnRegisterAction(actionId);
	fd.append('ActionId', actionId);
	if (window.tnCollabNudge) window.tnCollabNudge();
	fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/ironmanundo', { method: 'POST', body: fd, credentials: 'same-origin' })
		.then(function(r) { return r.json(); })
		.then(function(d) {
			if (btn) btn.disabled = false;
			delete window._tnImUndoPending[key];
			window.tnIronmanForgetOwn(bid, ring);
			if (d && d.status === 0) {
				if (typeof d.seq === 'number' && d.seq > 0 && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
				window.tnToast(d.duplicate ? 'Fight #' + fightNum + ' was already undone. Nothing else was taken back.' : 'Fight undone.', d.duplicate ? 6000 : 3200);
			} else {
				window.tnToast((d && d.error) || 'Could not undo the fight.', 5000);
			}
			window.tnBracketChanged(bid);
		})
		.catch(function() {
			if (btn) btn.disabled = false;
			window._tnImUndoPending[key] = actionId;
			window.tnUnregisterAction(actionId);
			window.tnLost('fight #' + fightNum + ' may or may not have been undone', { bids: bid });
		});
};

// Undo confirm text: honest about what an undo does to the order of fights.
window.tnIronmanUndoBody = function(bid, lastFight, winnerName, ringFightNum) {
	var bd = TnConfig.bracketData[bid] || {};
	var ord = parseInt(lastFight && lastFight.Order, 10) || 0;
	var later = (bd.Matches || []).some(function(m) { return m.Result && (parseInt(m.Order, 10) || 0) > ord; });
	return '<strong>' + tnEsc(winnerName) + '</strong> won fight #' + ringFightNum + '. Undoing it takes that win back and the ring goes back to whoever held it before.'
		+ '<br><br>Wrong winner? Use <strong>Change winner</strong> on the fight instead: it keeps its place in the log.'
		+ (later ? ' Fights have been recorded on other rings since this one: a fight recorded again after an undo counts as the newest fight, after those, which can change streaks.' : '');
};
// "Change winner" of a past fight: pick who really won (in-page dialog), keep its place.
window.tnIronmanChangeWinner = function(bid, m, ringFightNum, ringLabel, btn) {
	var bd = TnConfig.bracketData[bid] || {};
	var cur = parseInt(m.Participant1Id, 10) || 0;
	var nm = function(p) { return (p && (p.Alias || p.Persona)) || '?'; };
	var people = (bd.Participants || []).slice().sort(function(a, b) {
		return ((parseInt(a.ParticipantNumber, 10) || parseInt(a.Seed, 10) || 0) - (parseInt(b.ParticipantNumber, 10) || parseInt(b.Seed, 10) || 0));
	});
	var curP = people.filter(function(p) { return (parseInt(p.ParticipantId, 10) || 0) === cur; })[0];
	var picked = 0;
	var opts = '<option value="">Pick the fighter who won</option>';
	people.forEach(function(p) {
		var pid = parseInt(p.ParticipantId, 10) || 0;
		if (!pid || pid === cur) return;
		var num = parseInt(p.ParticipantNumber, 10) || parseInt(p.Seed, 10) || 0;
		var st = String(p.Status || 'active').toLowerCase();
		opts += '<option value="' + pid + '"' + (pid === picked ? ' selected' : '') + '>' + (num ? '#' + num + ' ' : '') + tnEsc(nm(p))
			+ ((st === 'withdrawn' || st === 'disqualified') ? ' (' + st + ')' : '') + '</option>';
	});
	tnConfirm({
		title: 'Change the winner of fight #' + ringFightNum + (ringLabel ? ' on ring ' + ringLabel : '') + '?',
		body: 'The log says <strong>' + tnEsc(nm(curP)) + '</strong> won. Who actually won?'
			+ '<div class="tn-field tn-im-fix-wrap"><select class="tn-im-fix-select" aria-label="Fighter who won">' + opts + '</select></div>'
			+ '<p class="tn-im-fix-note">The fight keeps its number and place, and every streak is counted again in the order the fights happened.</p>',
		confirmLabel: 'Change winner',
		onConfirm: function() {
			if (!picked) { window.tnToast('Nothing changed: pick the fighter who won.', 5000); return; }
			window.tnIronmanCorrect(bid, parseInt(m._fightId || m.MatchId, 10) || 0, picked, cur, btn);
		}
	});
	var sel = document.querySelector('#tn-confirm-body .tn-im-fix-select');
	if (sel) {
		sel.addEventListener('change', function() { picked = parseInt(sel.value, 10) || 0; });
		setTimeout(function() { sel.focus(); }, 0);
	}
};
window._tnImFixPending = window._tnImFixPending || {};
window.tnIronmanCorrect = function(bid, matchId, winnerId, seenWinnerId, btn) {
	if (!matchId || !winnerId) return;
	if (btn) btn.disabled = true;
	var key = bid + '_' + matchId + '_' + winnerId + '_' + seenWinnerId;
	// Reuse a lost-reply id only for the same change, within 10 minutes, while nothing else
	// changed that fight since (any later change of it, here or seen from another device,
	// drops the old id): otherwise the server would answer "already saved" for a new change.
	var pend = window._tnImFixPending[key];
	var actionId = (pend && Date.now() - pend.t < 600000) ? pend.id : window.tnNewActionId();
	if (pend && pend.id !== actionId) delete window._tnImFixPending[key];
	window.tnRegisterAction(actionId);
	var fd = new FormData();
	fd.append('TournamentId', TnConfig.tournamentId);
	fd.append('MatchId', matchId);
	fd.append('WinnerId', winnerId);
	fd.append('SeenWinnerId', seenWinnerId);
	fd.append('ActionId', actionId);
	if (window.tnCollabNudge) window.tnCollabNudge();
	var _ac = new AbortController();
	var _to = setTimeout(function() { _ac.abort(); }, 9000);
	fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/ironmancorrect', { method: 'POST', body: fd, credentials: 'same-origin', signal: _ac.signal })
		.then(function(r) { return r.json(); })
		.then(function(d) {
			if (btn) btn.disabled = false;
			delete window._tnImFixPending[key];
			// This fight just changed: no older lost-reply change of it may reuse its id.
			if (d && d.status === 0 && !d.duplicate) window.tnIronmanForgetFixes(bid, matchId);
			if (d && d.status === 0) {
				if (typeof d.seq === 'number' && d.seq > 0 && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
				window.tnToast(d.duplicate ? 'That change was already saved.' : 'Winner changed. Streaks and standings are counted again.', 4000);
			} else {
				window.tnToast((d && d.error) || 'Could not change the winner.', 7000, { assertive: true });
			}
			if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
			window.tnBracketChanged(bid);
		})
		.catch(function() {
			if (btn) btn.disabled = false;
			window._tnImFixPending[key] = { id: actionId, t: Date.now() };
			window.tnUnregisterAction(actionId);
			window.tnLost('the winner may or may not have been changed', { bids: bid });
		})
		.finally(function() { clearTimeout(_to); });
};
// Drop lost-reply "Change winner" retries of one fight (it changed since).
window.tnIronmanForgetFixes = function(bid, matchId) {
	var pre = bid + '_' + matchId + '_';
	Object.keys(window._tnImFixPending).forEach(function(k) { if (k.indexOf(pre) === 0) delete window._tnImFixPending[k]; });
};
