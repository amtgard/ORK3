// Tournament page: Toasts, undo, lost replies, and telling this tab's own changes from other people's.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// A reply that never came back (network error, timeout, unreadable reply) says nothing
// about whether the change was saved: never report it as a failure. tnLostText words it
// and tnResync repaints from the server as soon as it answers again.
// opts: bids (brackets to repaint, besides the one on screen), reload (the change only
// shows in server-rendered parts of the page).
window.tnResync = (function() {
	var want = null, timer = null, busy = false, tries = 0, waits = [1500, 3000, 5000, 10000, 20000, 30000];
	function getJson(path) {
		var ac = new AbortController(), to = setTimeout(function() { ac.abort(); }, 8000);
		return fetch(TnConfig.uir + 'TournamentAjax/' + path, { credentials: 'same-origin', cache: 'no-store', signal: ac.signal })
			.then(function(r) { return r.json(); })
			.finally(function() { clearTimeout(to); });
	}
	function schedule(ms) { clearTimeout(timer); timer = setTimeout(run, ms); }
	function run() {
		if (!want || busy) return;
		busy = true;
		getJson('tournament/' + TnConfig.tournamentId + '/brackets')
			.then(function(d) {
				if (!d || d.status !== 0) throw new Error('no brackets');
				busy = false;
				var w = want; want = null;
				apply(w, d.brackets || []);
			})
			.catch(function() {
				busy = false;
				if (++tries > 40) { want = null; return; }
				schedule(waits[Math.min(tries - 1, waits.length - 1)]);
			});
	}
	function apply(w, brackets) {
		// Our unanswered writes must not be skipped as "own echoes" by the live sync.
		window.TnOwnActions = {};
		if (w.reload) {
			try { sessionStorage.setItem('tnLostNotice', '1'); } catch (e) {}
			window.location.reload();
			return;
		}
		brackets.forEach(function(br) {
			var bd = TnConfig.bracketData[parseInt(br.BracketId, 10)];
			if (bd) bd.Bracket = br;
		});
		var sel = document.getElementById('tn-bv-bracket-select');
		var cur = sel ? (parseInt(sel.value, 10) || 0) : 0;
		if (cur) w.bids[cur] = true;
		Object.keys(w.bids).forEach(function(k) {
			var b = parseInt(k, 10) || 0;
			if (!b || !TnConfig.bracketData[b]) return;
			if (b === cur && typeof window.tnRefreshAndRender === 'function') { window.tnRefreshAndRender(b); return; }
			Promise.all([getJson('bracket/' + b + '/matches'), getJson('bracket/' + b + '/participants')]).then(function(r) {
				if (r[0] && r[0].status === 0 && TnConfig.bracketData[b].Matches !== undefined) TnConfig.bracketData[b].Matches = r[0].matches || [];
				if (r[1] && r[1].status === 0) TnConfig.bracketData[b].Participants = r[1].participants || [];
				if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(b);
			}).catch(function(err) { console.warn('[tn] resync failed', err); });
		});
		if (window.tnRefreshRoster) window.tnRefreshRoster();
		if (TnConfig.canManage && typeof window.tnRenderTeamsRoster === 'function') {
			getJson('tournament/' + TnConfig.tournamentId + '/registeredteams').then(function(r) {
				if (r && r.status === 0 && r.teams) { TnConfig.registeredTeams = r.teams; window.tnRenderTeamsRoster(); }
			}).catch(function(err) { console.warn('[tn] resync teams failed', err); });
		}
		if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
	}
	window.addEventListener('online', function() { if (want) { tries = 0; schedule(300); } });
	return function(opts) {
		opts = opts || {};
		if (!want) want = { bids: {}, reload: false };
		[].concat(opts.bids || []).forEach(function(b) { if (parseInt(b, 10) > 0) want.bids[parseInt(b, 10)] = true; });
		if (opts.reload) want.reload = true;
		tries = 0;
		// A reload waits long enough for the message to be read.
		schedule(want.reload ? 4000 : 800);
	};
})();
// what: a clause such as 'the bracket may or may not have been finished'.
window.tnLostText = function(what, opts) {
	return 'No reply from the server: ' + what + '. ' + (opts && opts.reload ? 'The page reloads' : 'The page updates') + ' when the server answers; check it before trying again.';
};
// Toast that message and repaint.
window.tnLost = function(what, opts) {
	window.tnToast(window.tnLostText(what, opts), 8000, { assertive: true });
	window.tnResync(opts);
};
document.addEventListener('DOMContentLoaded', function() {
	try {
		if (!sessionStorage.getItem('tnLostNotice')) return;
		sessionStorage.removeItem('tnLostNotice');
	} catch (e) { return; }
	window.tnToast('The server is answering again. This page shows what it has saved: check it before trying again.', 8000);
});

window.tnToast = function(msg, ms, opts) {
	var wrap = document.getElementById('tn-toast-wrap');
	if (!wrap) { wrap = document.createElement('div'); wrap.id = 'tn-toast-wrap'; wrap.className = 'tn-toast-wrap'; wrap.setAttribute('role', 'status'); wrap.setAttribute('aria-live', 'polite'); wrap.setAttribute('aria-atomic', 'false'); document.body.appendChild(wrap); }
	var t = document.createElement('div');
	t.className = 'tn-toast';
	t.textContent = msg;
	// Errors announce assertively: role=alert on the toast node overrides the
	// polite wrap for this message only (#77). Auto-classified so the ~40 error
	// call sites don't each need an opts flag; opts.assertive forces it.
	var _isErr = (opts && opts.assertive) || /\b(error|fail(ed)?|network|timed out|could not|unable|not saved|not recorded)\b/i.test(msg || '');
	// Optional tap affordance (the wrap is pointer-events:none, so opt the toast back in).
	if (opts && typeof opts.onClick === 'function') {
		t.style.pointerEvents = 'auto';
		t.style.cursor = 'pointer';
		t.setAttribute('role', 'button');
		t.setAttribute('tabindex', '0');
		var act = function() { try { opts.onClick(); } finally { if (t.parentNode) t.parentNode.removeChild(t); } };
		t.addEventListener('click', act);
		t.addEventListener('keydown', function(e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); act(); } });
	} else if (_isErr) {
		t.setAttribute('role', 'alert');   // assertive announcement for errors (#77)
	}
	// Stack new toasts ABOVE existing ones: the wrap is bottom-anchored, so appending
	// pushed a live toast (e.g. "tap to undo") upward and slid the new one under the
	// user's finger — a tap meant for Undo hit a collab "tap to view" toast instead
	// and jumped the Run view to the other bracket.
	wrap.insertBefore(t, wrap.firstChild);
	requestAnimationFrame(function() { t.classList.add('tn-toast-show'); });
	setTimeout(function() {
		t.classList.remove('tn-toast-show');
		setTimeout(function() { if (t.parentNode) t.parentNode.removeChild(t); }, 220);
	}, ms || 3200);
	return function() { if (t.parentNode) t.parentNode.removeChild(t); };   // take it down early
};

// #35: shared match-reset POST used by the "Undo" result toast. Mints + registers a
// fresh ActionId exactly like the #29 desktop reset handler so the undo echoes back
// as a recognized own-action (no spurious "someone reset" toast), keeps the collab
// cursor ahead of the returned seq, and refetches the affected bracket.
window.tnResetMatchAjax = function(matchId, bid) {
	var tid = TnConfig.tournamentId;
	var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
	if (window.tnRegisterAction) window.tnRegisterAction(actionId);
	if (window.tnCollabNudge) window.tnCollabNudge();
	var rfd = new FormData();
	rfd.append('ActionId', actionId);
	return fetch(TnConfig.uir + 'TournamentAjax/match/' + matchId + '/' + tid + '/reset', { method: 'POST', body: rfd })
		.then(function(r) { return r.json(); })
		.then(function(d) {
			if (d && d.status === 0) {
				if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
				var sel = document.getElementById('tn-bv-bracket-select');
				var cur = parseInt(bid) || (sel ? parseInt(sel.value) : 0);
				if (cur && TnConfig.bracketData[cur]) {
					var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(cur) : 0;
					return Promise.all([
						fetch(TnConfig.uir + 'TournamentAjax/bracket/' + cur + '/matches').then(function(r) { return r.json(); }),
						fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r) { return r.json(); })
					]).then(function(res) {
						var md = res[0], bd2 = res[1];
						var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(cur, _rt); // a newer fetch of this bracket writes + paints
						if (_rtCur && md && md.status === 0) TnConfig.bracketData[cur].Matches = md.matches;
						if (_rtCur && bd2 && bd2.status === 0 && bd2.brackets) {
							var br = bd2.brackets.find(function(b) { return parseInt(b.BracketId) === parseInt(cur); });
							if (br) TnConfig.bracketData[cur].Bracket = br;
						}
						if (_rtCur && typeof window.tnRenderBracketViz === 'function') window.tnRenderBracketViz(cur);
					}).catch(function(err) { console.warn('[tn] undo refresh failed', err); if (window.tnShowStaleWarning) tnShowStaleWarning(); });
				}
			} else if (window.tnToast) {
				window.tnToast((d && d.error) ? d.error : 'Undo failed.');
			}
		})
		.catch(function() { window.tnLost('the result may or may not have been undone', { bids: bid }); });
};

// #35: one helper every record-result success path shares — shows "Result recorded"
// and, when the just-recorded match can actually be reset, offers a tap-to-Undo that
// reuses tnResetMatchAjax. Call AFTER the post-result refresh so the resettability
// test sees current downstream state. Accepts a matchId (+ optional bracket id).
window.tnResultRecordedToast = function(matchId, bid) {
	var resettable = false, b = parseInt(bid) || 0;
	if (!b) { var _bsel = document.getElementById('tn-bv-bracket-select'); b = _bsel ? (parseInt(_bsel.value) || 0) : 0; }
	if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(b);
	if (!window.tnToast) return;
	try {
		var mo = (b && TnConfig.bracketData[b] && TnConfig.bracketData[b].Matches)
			? TnConfig.bracketData[b].Matches.find(function(m) { return parseInt(m.MatchId) === parseInt(matchId); })
			: null;
		if (mo) {
			if (mo.BracketId == null) mo.BracketId = b;
			resettable = (typeof window.tnIsMatchResettable === 'function') ? window.tnIsMatchResettable(mo) : true;
		}
	} catch (e) {}
	if (resettable && matchId) {
		window.tnToast('Result recorded — tap to undo', 6000, { onClick: function() { window.tnResetMatchAjax(matchId, b); } });
	} else {
		window.tnToast('Result recorded', 2500);
	}
};

// Registry of action_ids this client originated. Used to drop our own changes when
// they echo back in the delta feed. Entries are pruned by seq progression, not wall
// clock: an id is dropped once the delta cursor has moved past the seq that echoed
// it (tnPruneOwnActions), so a tab backgrounded for minutes still recognises its own
// write when polling resumes. Ids that never echo (write lost) age out after 30min.
window.TnOwnActions = window.TnOwnActions || {};
window.tnRegisterAction = function(id) { if (id) window.TnOwnActions[id] = { t: Date.now(), seq: 0 }; };
window.tnIsOwnAction = function(id, seq) {
	if (!id) return false;
	// A reset that reopens a finalized bracket also emits 'bracket_reopened' under
	// the derived id '<id>:reopen' (the server's action_id key is unique per tournament).
	id = String(id).replace(/:reopen$/, '');
	var e = window.TnOwnActions[id];
	if (!e) return false;
	if (typeof seq === 'number' && seq > e.seq) e.seq = seq;
	return true;
};
window.tnPruneOwnActions = function(cursorSeq) {
	var now = Date.now();
	for (var k in window.TnOwnActions) {
		var e = window.TnOwnActions[k];
		if ((e.seq && typeof cursorSeq === 'number' && e.seq < cursorSeq) || (!e.seq && now - e.t > 1800000)) delete window.TnOwnActions[k];
	}
};
window.tnNewActionId = function() {
	return 'a-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
};
// Mint + register a fresh ActionId and append it to a write's FormData (#30).
window.tnTagAction = function(fd) {
	var id = window.tnNewActionId();
	window.tnRegisterAction(id);
	fd.append('ActionId', id);
	return id;
};
// Drop a previously-registered own-action id (e.g. after a local write failed/aborted)
// so that when the server-committed change echoes back it is treated as new (#28).
window.tnUnregisterAction = function(id) { if (id && window.TnOwnActions) delete window.TnOwnActions[id]; };
// A tie is only a valid, non-stranding result in non-elimination formats. In
// single/double/ironman elimination a committed tie leaves the bracket unable to
// advance, so the Tie option and every tie auto-resolution are suppressed there (#13).
// Ties are legitimate only where they don't strand advancement: round-robin, swiss
// (half-point standings, re-paired each round) and points. Single/double/ironman
// elimination MUST have a winner, so a tie there would leave nobody to advance.
// Live sync: a bracket's fighters, fetched when they can have changed (null otherwise / on
// failure). A bracket in setup always can; a running one when the change says so (a late
// entrant, a withdrawal, a new draw), so a result alone costs no extra request.
window.tnSyncParticipants = function(bid, rosterChanged) {
	var b = TnConfig.bracketData[bid] && TnConfig.bracketData[bid].Bracket;
	if (!rosterChanged && b && b.Status && b.Status !== 'setup') return Promise.resolve(null);
	return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/participants')
		.then(function(r) { return r.json(); }).catch(function() { return null; });
};
// Someone else changed these brackets: refresh their Brackets-tab cards now if that tab is
// open, else the next time it opens.
window.tnCardsChanged = function(bids) {
	var tab = document.getElementById('tn-tab-brackets');
	if (tab && tab.offsetParent) { bids.forEach(function(b) { window.tnAfterResultRecorded(b); }); return; }
	window._tnCardsDirty = window._tnCardsDirty || {};
	bids.forEach(function(b) { window._tnCardsDirty[b] = true; });
};
window.tnIsRosterEvent = function(type) {
	return !/^(match_result|match_reset|ironman_|point_score|points_round|bracket_completed|bracket_finalized)/.test(String(type || ''));
};
window.tnMethodAllowsTie = function(method) { return method === 'round-robin' || method === 'swiss' || method === 'points'; };
