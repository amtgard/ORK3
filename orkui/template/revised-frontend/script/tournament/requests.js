// Tournament page: talking to the server. Requests, reloading a bracket, and timed polling.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// path: under TournamentAjax/, or a full 'SomeController/...' route. 'tournament/<action>' is
// about this page's tournament (its id is filled in). Both return a promise of the JSON reply;
// it rejects when no readable reply came back, which for a write means "may or may not have
// saved" (see tnLost).
(function() {
	function url(path) {
		if (/^[A-Z]/.test(path)) return TnConfig.uir + path;
		return TnConfig.uir + 'TournamentAjax/' + path.replace(/^tournament\//, 'tournament/' + TnConfig.tournamentId + '/');
	}
	// A session that ended (it expired, or this account signed in on too many devices) answers the
	// first request with the sign-in page and later ones with 'Not logged in'. Either way nothing
	// was saved: say so, instead of 'may or may not have saved'.
	var asked = false;
	function signedOut() {
		if ((TnConfig.canManage || TnConfig.canRecordResult) && !asked) {
			asked = true;
			tnConfirm({
				title: 'You have been signed out',
				body: 'Nothing you do on this page is saved until you sign in again. Everything recorded before this is safe.',
				confirmLabel: 'Sign in', cancelLabel: 'Not now', safe: true,
				onConfirm: function() { location.href = TnConfig.uir + 'Login&return=' + encodeURIComponent('Tournament/profile/' + TnConfig.tournamentId); },
				onClose: function() { asked = false; }
			});
		}
		return { status: 5, signedOut: true, error: 'You have been signed out, so that was not saved. Sign in again, then repeat it.' };
	}
	function reply(r) {
		if (r.redirected && /[?&]Route=Login\b/.test(r.url)) return signedOut();
		return r.json().then(function(d) { return d && d.status === 5 && d.error === 'Not logged in' ? signedOut() : d; });
	}
	// opts: signal, cache (as for fetch)
	window.tnGet = function(path, opts) {
		return fetch(url(path), opts || {}).then(reply);
	};
	// fields: a plain object. opts: signal; tag (send an ActionId, so the live sync knows this
	// change as ours. Call tnOwnAction directly when the id is needed afterwards).
	window.tnPost = function(path, fields, opts) {
		var fd = new FormData(), o = { method: 'POST', body: fd };
		Object.keys(fields || {}).forEach(function(k) { fd.append(k, fields[k]); });
		if (opts && opts.tag) fd.append('ActionId', tnOwnAction());
		if (opts && opts.signal) o.signal = opts.signal;
		return fetch(url(path), o).then(reply);
	};
})();

// Per-bracket request order: a pull takes a token up front and only the newest may write its
// matches and paint, so an older reply landing late can't undo a newer one (e.g. drop the Grand
// Final reset banner). An outdated reply still counts while Matches has never loaded, so a
// failed newer pull can't strand the bracket on 'Loading bracket…'.
var _tnBvReqSeq = {};
window.tnBvReqBegin = function(bid) { bid = parseInt(bid, 10) || 0; return (_tnBvReqSeq[bid] = (_tnBvReqSeq[bid] || 0) + 1); };
window.tnBvReqCurrent = function(bid, tok) {
	bid = parseInt(bid, 10) || 0;
	var b = TnConfig.bracketData && TnConfig.bracketData[bid];
	return tok === _tnBvReqSeq[bid] || !!(b && b.Matches === undefined);
};

// The bracket on the Run tab (0 when there is none).
window.tnRunBid = function() {
	var sel = document.getElementById('tn-bv-bracket-select');
	return sel ? (parseInt(sel.value, 10) || 0) : 0;
};

// Reload a bracket into TnConfig.bracketData: its matches and settings, and its scores when it
// is a Points bracket.
// opts.people: also its fighters. opts.list: a promise of the tournament's bracket list, to
// share one request between several brackets. opts.add: take in a bracket this page has not
// seen yet.
// Resolves to { current, matches }: current is false when a newer pull has overtaken this one
// (that one writes and paints); matches is false when the server refused them. Rejects when
// the server can't be reached (err.tnOvertaken: a newer pull is already under way).
window.tnPullBracket = function(bid, opts) {
	bid = parseInt(bid, 10) || 0;
	opts = opts || {};
	var tok = tnBvReqBegin(bid), all = TnConfig.bracketData;
	var points = !!(all[bid] && all[bid].Bracket && all[bid].Bracket.Method === 'points');
	function ok(d) { return !!(d && d.status === 0); }
	function optional(p) { return p.catch(function() { return null; }); }   // keep what is stored
	return Promise.all([
		tnGet('bracket/' + bid + '/matches'),
		opts.list || tnGet('tournament/brackets'),
		opts.people ? optional(tnGet('bracket/' + bid + '/participants')) : null,
		points ? optional(tnGet('bracket/' + bid + '/pointstandings')) : null
	]).then(function(r) {
		var current = tnBvReqCurrent(bid, tok);
		var row = ok(r[1]) && (r[1].brackets || []).find(function(b) { return parseInt(b.BracketId, 10) === bid; });
		if (row && !all[bid] && opts.add) all[bid] = { Bracket: row, Participants: [] };
		var b = all[bid];
		if (b) {
			if (current && ok(r[0])) b.Matches = r[0].matches || [];
			if (current && row) b.Bracket = row;
			// The newer pull may not ask for these, so they are kept either way.
			if (ok(r[2])) b.Participants = r[2].participants || [];
			if (ok(r[3])) b.PointStandings = r[3].standings || [];
		}
		return { current: current, matches: ok(r[0]) };
	}, function(err) {
		err.tnOvertaken = !tnBvReqCurrent(bid, tok);
		throw err;
	});
};

// After a saved change: reload the bracket, repaint the Run view, then run `then` (default: bring
// the Brackets-tab card, header numbers and standings into step). Never rejects.
window.tnRepullAndPaint = function(bid, then) {
	return tnPullBracket(bid).then(function(r) {
		if (r.current && parseInt(bid, 10) === tnRunBid()) tnRenderBracketViz(bid);
		(then || tnAfterResultRecorded)(bid);
	}).catch(function(err) {
		console.warn('[tn] refresh failed', err);
		window.tnToast('Saved, but the page could not refresh. It updates when the server answers.', 6000);
		window.tnResync({ bids: bid });
	});
};

// Run `tick` on a timer while this tab is visible, and at once when it comes back into view.
// every(): the wait in ms. Returns a function that restarts the wait (after every() changed).
window.tnPoll = function(tick, every) {
	var timer = null;
	function schedule() {
		clearTimeout(timer);
		if (document.hidden) return;
		timer = setTimeout(function() { tick(); schedule(); }, every());
	}
	document.addEventListener('visibilitychange', function() {
		if (!document.hidden) tick();
		schedule();
	});
	schedule();
	return schedule;
};
