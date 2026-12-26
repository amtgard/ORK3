// Tournament page: Live updates, for spectators and for the people running the tournament.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// Signed-in people who can run brackets here. Everyone else only watches.
var tnRunsTournament = !!(!TnConfig.spectator && TnConfig.loggedIn
	&& (TnConfig.canManage || TnConfig.isOrganizerReeve || TnConfig.isBracketRunner));

// ============================================================
// Live sync. Every change on the server has a number (seq). The page asks for the newest
// number, and when it has moved, for the changes since the last one it applied; then it reloads
// only the brackets those name. Spectators and reeves share the loop. Reeves also poll faster,
// skip the echoes of their own changes, and are told what other people changed.
// The cursor only advances once every reload has succeeded, so a failed one is tried again.
// ============================================================
// Called after every local save; they only do something on pages that run the tournament.
window.tnCollabNudge = window.tnCollabBumpSeq = function() {};
(function() {
	if (!TnConfig.spectator && !tnRunsTournament) return;

	var cursor = null, inFlight = false, nudgeUntil = 0;
	var status = tnRunsTournament ? liveChip() : spectatorBar();

	function anyActive() {
		var bd = TnConfig.bracketData || {};
		for (var k in bd) { if (bd[k] && bd[k].Bracket && bd[k].Bracket.Status === 'active') return true; }
		// A Quick Bracket draft on screen is live too: peers fill seats seconds apart.
		var cur = tnRunBid(), box = document.getElementById('tn-bv-container');
		return !!(cur && window.TnQuickBracket && window.TnQuickBracket.isDraftBracket(cur)
			&& box && box.offsetParent !== null && box.querySelector('.tn-qb-toolbar'));
	}

	// ---- What the person sees of the sync: { busy, done, ok, failed } ----
	function spectatorBar() {
		var bar = document.getElementById('tn-spectator-bar');
		var dismiss = document.getElementById('tn-spectator-dismiss');
		var el = document.getElementById('tn-spectator-sync');
		if (dismiss && bar) dismiss.addEventListener('click', function() { bar.classList.add('tn-spectator-hidden'); });
		function flash(msg) {
			if (!el) return;
			el.textContent = msg;
			el.classList.add('tn-spectator-flash');
			setTimeout(function() { el.classList.remove('tn-spectator-flash'); }, 2500);
		}
		return {
			busy: function() { flash('Updating…'); }, done: function() { flash('Updated just now'); },
			ok: function() {}, failed: function() {}
		};
	}
	// "Live" in the stats line under the hero (floating over the page it covered the bracket on
	// phones); "Reconnecting…" after three failed polls in a row. Only shown while a bracket is
	// running, or while the connection is down.
	function liveChip() {
		var chip = document.createElement('div'), sep = null, failures = 0;
		chip.id = 'tn-collab-chip';
		chip.className = 'tn-collab-chip';
		chip.setAttribute('role', 'status');
		chip.setAttribute('aria-live', 'polite');
		chip.setAttribute('data-tip', 'Results from other reeves appear here as they are recorded.');
		chip.innerHTML = '<span class="tn-collab-dot"></span><span></span>';
		var line = document.querySelector('.tn-statline');
		if (line) {
			sep = document.createElement('span');
			sep.className = 'tn-stat-sep';
			sep.setAttribute('aria-hidden', 'true');
			sep.innerHTML = '&middot;';
			line.appendChild(sep);
			line.appendChild(chip);
		} else {
			chip.classList.add('tn-collab-chip-float');
			document.body.appendChild(chip);
		}
		function show(live) {
			chip.style.display = (anyActive() || !live) ? '' : 'none';
			if (sep) sep.style.display = chip.style.display;
			chip.firstChild.style.background = live ? '#38a169' : '#dd6b20';
			if (chip.lastChild.textContent !== (live ? 'Live' : 'Reconnecting…')) chip.lastChild.textContent = live ? 'Live' : 'Reconnecting…';
		}
		show(true);
		return {
			busy: function() {}, done: function() {},
			ok: function() { failures = 0; show(true); },
			failed: function() { if (++failures >= 3) show(false); }
		};
	}

	// ---- Reloading what changed ----
	// bids: { bracketId: true when its fighters can have changed }.
	function reload(bids) {
		var ids = Object.keys(bids).map(Number).filter(Boolean);
		if (!ids.length) return Promise.resolve();
		var list = tnGet('tournament/brackets');
		return Promise.all(ids.map(function(bid) {
			// A result alone does not change who is in a running bracket: no need to ask.
			var b = TnConfig.bracketData[bid] && TnConfig.bracketData[bid].Bracket;
			var people = bids[bid] || !b || !b.Status || b.Status === 'setup';
			return tnPullBracket(bid, { list: list, people: people, add: true }).then(function(r) {
				// Overtaken by a newer pull, which paints; but it may have come without the fighters.
				if (bid === tnRunBid() && (r.current || people)) paint(bid);
			});
		})).then(function() {
			tnMarkStandingsDirty();
			tnReloadLeaderboard();
			// Brackets-tab cards (status, roster menus, placements), now or when that tab opens,
			// so a stale card cannot offer actions on a finished bracket.
			tnCardsChanged(ids);
		}).catch(function(err) {
			console.warn('[tn] live reload failed', err);
			tnShowStaleWarning();
			throw err;
		});
	}
	function reloadAll() {
		var all = {};
		Object.keys(TnConfig.bracketData || {}).forEach(function(bid) { all[bid] = true; });
		return reload(all);
	}

	// Repaint the bracket on screen without taking an entry in progress away from the person.
	function paint(bid) {
		var typing = document.activeElement;
		if (tnQrEntryOpen()) {
			if (tnQrOpenMatchChanged(bid)) {
				// The buttons under their finger are for a match that changed: close them.
				tnRenderBracketViz(bid);
				tnToast('The match you had open changed on another device. Check the fighters and record again.', 5000);
			} else {
				window._tnPendingRerenderBid = bid;   // painted by poll() once the entry closes
			}
		} else if (window.TnQuickBracket && window.TnQuickBracket.holdRepaint(bid)) {
			// Quick Bracket editor open: it repaints once when it closes.
		} else if (typing && typing.closest && typing.closest('#tn-bv-container .tn-points-wrap')) {
			// Scoring in the points grid: patch the other scores in place. If the grid changed
			// shape, repaint when they leave the cell, after its own save has landed.
			if (tnPointsPatch(bid)) return;
			typing.addEventListener('blur', function() {
				(function whenSaved() {
					if (document.querySelector('#tn-bv-container [data-tn-saving="1"]')) setTimeout(whenSaved, 150);
					else tnRenderBracketViz(bid);
				})();
			}, { once: true });
		} else {
			tnPointsSafeRender(bid);
		}
	}

	// ---- Applying the changes since the cursor ----
	function applyChanges(data) {
		if (data.resync) return reloadAll();
		var events = (data.events || []).filter(function(ev) {
			// A fight whose reply was lost shows up here: it was saved.
			if (ev.Type === 'ironman_win') tnIronmanSettlePending(ev);
			if (ev.Type === 'ironman_correct' && ev.Payload) tnIronmanForgetFixes(parseInt(ev.BracketId, 10) || 0, parseInt(ev.Payload.match_id, 10) || 0);
			return !tnIsOwnAction(ev.ActionId, parseInt(ev.Seq, 10) || 0);   // an echo is already on screen
		});
		var bids = {}, details = false;
		events.forEach(function(ev) {
			if (ev.BracketId) bids[ev.BracketId] = bids[ev.BracketId] || tnIsRosterEvent(ev.Type);
			else if (ev.Type === 'tournament_updated') details = true;
		});
		var tell = tnRunsTournament ? othersChanged(events, Object.keys(bids)) : function() {};
		return Promise.all([reload(bids), details ? reloadSettings() : null]).then(tell);
	}

	// Bracket names, formats and statuses only (tournament details changed).
	function reloadSettings() {
		return tnGet('tournament/brackets').then(function(d) {
			(d && d.status === 0 && d.brackets || []).forEach(function(row) {
				var id = parseInt(row.BracketId, 10);
				if (TnConfig.bracketData[id]) TnConfig.bracketData[id].Bracket = row;
				else TnConfig.bracketData[id] = { Bracket: row, Participants: [] };
			});
		}).catch(function() { /* the names stay as they are until the next change */ });
	}

	// For reeves: refresh the parts of the page outside the brackets, and return a function
	// that says what someone else changed, to run once the brackets are reloaded.
	function othersChanged(events, bids) {
		// A change by this same account in another tab still reloads, but is not announced.
		var me = parseInt(TnConfig.currentUserId, 10) || 0;
		var theirs = events.filter(function(ev) { return !me || parseInt(ev.ActorId, 10) !== me; });
		function any(types) { return events.some(function(ev) { return types.indexOf(ev.Type) >= 0; }); }

		if (any(['participant_placed', 'participant_removed', 'registration_status', 'roster_changed'])) tnRefreshRoster();
		if (any(['roster_changed']) && TnConfig.canManage) {
			tnGet('tournament/registeredteams')
				.then(function(r) { if (r && r.status === 0 && r.teams) { TnConfig.registeredTeams = r.teams; tnRenderTeamsRoster(); } })
				.catch(function() {});
		}
		if (any(['standings_points'])) {
			events.forEach(function(ev) {
				if (ev.Type === 'standings_points' && ev.Payload && Array.isArray(ev.Payload.points)) TnConfig.standingsPoints = ev.Payload.points;
			});
			tnMarkStandingsDirty();
			tnReloadLeaderboard();
		}
		// A bracket added elsewhere has no card or tab here (the page is built on the server).
		theirs.forEach(function(ev) {
			if (ev.Type !== 'bracket_added' || !ev.BracketId || document.getElementById('tn-bracket-' + ev.BracketId)) return;
			tnToast((ev.ActorName || 'Another organizer') + ' added a bracket. Tap to reload and see it.', 10000, { onClick: function() { window.location.reload(); } });
		});

		return function() {
			if (!bids.length || !theirs.length) return;
			var bid = parseInt(bids[0], 10);
			var pill = document.querySelector('.tn-bk-pill[data-bid="' + bid + '"]');
			var name = 'Bracket ' + bid;
			if (pill) {
				var label = pill.cloneNode(true), badge = label.querySelector('.tn-presence-badge');
				if (badge) badge.remove();
				name = label.textContent.trim();
			}
			var who = theirs.reduce(function(n, ev) { return ev.ActorName || n; }, '');
			var elsewhere = bids.length === 1 && bid !== tnRunBid();
			tnToast((who ? who + ' updated ' : 'Updated ') + name + (elsewhere && pill ? ' — tap to view' : ''), 3200,
				elsewhere && pill ? { onClick: function() { tnGoToBracket(bid); } } : null);
		};
	}

	// ---- The loop ----
	function poll() {
		var owed = parseInt(window._tnPendingRerenderBid, 10) || 0;
		if (owed && !tnQrEntryOpen()) {
			window._tnPendingRerenderBid = null;
			if (owed === tnRunBid()) tnRenderBracketViz(owed);
		}
		if (inFlight) return;
		inFlight = true;
		tnGet('tournament/seq').then(function(d) {
			status.ok();
			if (!d || d.status !== 0) return;
			if (cursor === null) { cursor = d.seq; return; }
			var work;
			// The server lost its count (cache flush, restart): start over from what it holds.
			if (d.resync || d.reset || d.seq < cursor) {
				status.busy();
				work = reloadAll().then(function() { cursor = d.seq; });
			} else if (d.seq > cursor) {
				status.busy();
				work = tnGet('tournament/changes&since=' + cursor).then(function(c) {
					if (!c || c.status !== 0) throw new Error('no changes reply');
					return applyChanges(c).then(function() { cursor = c.seq; tnPruneOwnActions(cursor); });
				});
			}
			return work && work.then(status.done);
		}).catch(function(err) {
			console.warn('[tn] live sync failed', err);
			status.failed();
		}).finally(function() { inFlight = false; });
	}

	poll();   // sets the cursor, in a background tab too
	var restart = tnPoll(poll, function() {
		if (Date.now() < nudgeUntil) return 750;
		return anyActive() ? (tnRunsTournament ? 1000 : 5000) : (tnRunsTournament ? 5000 : 20000);
	});
	if (!tnRunsTournament) return;

	// After a local change: poll faster for a moment.
	window.tnCollabNudge = function() { nudgeUntil = Date.now() + 4000; restart(); };
	// Every local write that returns its seq (results, resets, ironman wins, point scores) lands
	// here, so it is also where the standings become stale. The cursor steps over our own event
	// only when that is the very next one: jumping further would skip someone else's change that
	// was saved at the same moment. Otherwise poll soon; our own echo is filtered out.
	window.tnCollabBumpSeq = function(seq) {
		tnMarkStandingsDirty();
		if (typeof seq !== 'number') return;
		if (seq === (cursor || 0) + 1) cursor = seq;
		else if (seq > (cursor || 0)) tnCollabNudge();
	};
})();


// ============================================================
// #36 — Reeve presence ("others here" badges)
// Reeve-only. On an ~8s heartbeat AND on bracket switch, POST the current selected
// bracket to /presence and render a subtle FA5 eye-icon "+N" badge of the OTHER
// reeves on each bracket switcher pill and the mobile deck header. Self is excluded
// via TnConfig.currentUserId; when own id is unknown we badge only 2+ present.
// ============================================================
(function() {
	if (!tnRunsTournament) return;

	var selfId = parseInt(TnConfig.currentUserId, 10) || 0;
	var lastPresence = [];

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
			renderBadge(deckHeader, byBid[tnRunBid()]);
		}
	}

	function heartbeat() {
		tnPost('tournament/presence', { BracketId: tnRunBid() })
			.then(function(d) { if (d && d.status === 0) { lastPresence = d.presence || []; render(); } })
			.catch(function() { /* presence is best-effort — silent on failure */ });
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

	if (!document.hidden) heartbeat();
	tnPoll(heartbeat, function() { return 8000; });
})();
