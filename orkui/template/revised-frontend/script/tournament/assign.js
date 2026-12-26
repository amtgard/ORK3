// Tournament page: Adding many entrants or teams to a bracket at once.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ============================================================
// Team roster actions: assign-to-brackets modal + remove team.
// Mirrors the individual per-registrant assign IIFE above, but
// filters to TEAM brackets and uses the team assign/unassign and
// removeteam endpoints. Manager-only.
// ============================================================
(function() {
	if (!TnConfig.canManage) return;
	var TEAMASSIGN_OVERLAY = 'tn-teamassign-overlay';
	var _teamAssignTnum = 0;

	// Find a team object in TnConfig.registeredTeams by TeamNumber.
	function teamByTnum(tnum) {
		tnum = parseInt(tnum, 10) || 0;
		var teams = TnConfig.registeredTeams || [];
		for (var i = 0; i < teams.length; i++) {
			if ((parseInt(teams[i].TeamNumber, 10) || 0) === tnum) return teams[i];
		}
		return null;
	}

	// ---- Assign team to brackets modal ----
	window.tnOpenTeamAssignModal = function(tnum) {
		_teamAssignTnum = parseInt(tnum, 10) || 0;
		var t = teamByTnum(_teamAssignTnum);
		if (!t) return;
		tnHideFeedback('tn-teamassign-feedback');

		var sub = document.getElementById('tn-teamassign-subtitle');
		if (sub) sub.innerHTML = 'Assigning <strong>' + tnEsc(t.Name || ('Team #' + _teamAssignTnum)) + '</strong> to team brackets.';

		// Set of bracket ids this team is currently in.
		var current = {};
		(t.Brackets || []).forEach(function(b) { current[parseInt(b.BracketId, 10) || 0] = true; });

		var bd = TnConfig.bracketData || {};
		var rows = '';
		Object.keys(bd).forEach(function(key) {
			var br = (bd[key] && bd[key].Bracket) ? bd[key].Bracket : null;
			if (!br) return;
			if (br.Participants !== 'team') return; // team brackets only
			var bid    = parseInt(br.BracketId, 10) || 0;
			var status = br.Status || 'setup';
			var label  = tnBracketLabel(br) || ('Bracket #' + bid);
			var checked = !!current[bid];

			// Only SETUP team brackets are toggleable; others shown DISABLED.
			var disabled = (status !== 'setup');
			var tip = '';
			var meta = '';
			if (disabled) {
				tip = 'Teams are locked once the bracket starts.';
				meta = '<span class="tn-assign-meta tn-assign-meta-locked">' + tnEsc(status) + '</span>';
			} else {
				meta = '<span class="tn-assign-meta">Setup</span>';
			}

			rows += '<div class="tn-assign-row' + (disabled ? ' tn-assign-disabled' : '') + '"'
				+ (tip ? ' data-tip="' + tnEsc(tip) + '"' : '') + '>'
				+ '<input type="checkbox" id="tn-teamassign-cb-' + bid + '" data-bid="' + bid + '" '
				+ 'data-was="' + (checked ? '1' : '0') + '"'
				+ (checked ? ' checked' : '') + (disabled ? ' disabled' : '') + '>'
				+ '<label for="tn-teamassign-cb-' + bid + '">' + tnEsc(label) + '</label>'
				+ meta
				+ '</div>';
		});

		var list = document.getElementById('tn-teamassign-list');
		if (list) list.innerHTML = rows || '<div class="tn-assign-empty">No team brackets in this tournament yet.</div>';

		tnOpenAsSheet(TEAMASSIGN_OVERLAY, {});
	};

	window.tnSubmitTeamAssign = function(tnum) {
		var btn = document.getElementById('tn-teamassign-submit');
		var tn = parseInt(tnum, 10) || _teamAssignTnum;
		var list = document.getElementById('tn-teamassign-list');
		if (!list) return;

		// Diff checked-vs-was over enabled (setup team) checkboxes only.
		var toAssign = [], toUnassign = [];
		list.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
			if (cb.disabled) return;
			var bid = parseInt(cb.getAttribute('data-bid'), 10) || 0;
			var was = cb.getAttribute('data-was') === '1';
			if (cb.checked && !was) toAssign.push(bid);
			else if (!cb.checked && was) toUnassign.push(bid);
		});

		if (!toAssign.length && !toUnassign.length) {
			tnCloseModal(TEAMASSIGN_OVERLAY);
			return;
		}

		btn.disabled = true;

		// assign/unassign are PER-BRACKET endpoints (bid in URL), so loop brackets.
		function callBracket(action, bid) {
			var fd = new FormData();
			fd.append('TournamentId', TnConfig.tournamentId);
			fd.append('TeamNumbers', JSON.stringify([tn]));
			return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/' + action, { method: 'POST', body: fd })
				.then(function(res) { return res.json(); })
				.then(function(d) { return { bid: bid, action: action, d: d }; });
		}

		var ops = [];
		toAssign.forEach(function(bid)   { ops.push(['assignteams', bid]); });
		toUnassign.forEach(function(bid) { ops.push(['unassignteams', bid]); });

		// Run sequentially so one failure doesn't race the others.
		var errors = [];
		var chain = Promise.resolve();
		ops.forEach(function(op) {
			chain = chain.then(function() {
				return callBracket(op[0], op[1]).then(function(r) {
					if (!r.d || r.d.status !== 0) {
						errors.push((r.d && r.d.error) ? r.d.error : ('Failed to ' + r.action + ' bracket #' + r.bid));
					}
				});
			});
		});

		chain.then(function() {
			if (errors.length) {
				btn.disabled = false;
				tnShowFeedback('tn-teamassign-feedback', errors.join(' '), false);
				return;
			}
			// All succeeded. A full reload rebuilds roster + bracket cards, so skip the
			// interim registered-teams refetch the reload would immediately discard (#58).
			tnShowFeedback('tn-teamassign-feedback', 'Saved.', true);
			setTimeout(function() { window.location.reload(); }, 600);
		}).catch(function(err) {
			console.error('[TeamAssign] failed:', err);
			btn.disabled = false;
			tnShowFeedback('tn-teamassign-feedback', window.tnLostText('the bracket changes may or may not have saved', { reload: true }), false); window.tnResync({ reload: true });
		});
	};

	['tn-teamassign-close', 'tn-teamassign-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(TEAMASSIGN_OVERLAY); });
	});
	var taOv = document.getElementById(TEAMASSIGN_OVERLAY);
	if (taOv) taOv.addEventListener('click', function(e) { if (e.target === taOv) tnCloseModal(TEAMASSIGN_OVERLAY); });
	var taSubmit = document.getElementById('tn-teamassign-submit');
	if (taSubmit) taSubmit.addEventListener('click', function() { tnSubmitTeamAssign(_teamAssignTnum); });

	// ---- Remove team ----
	window.tnRemoveTeam = function(tnum) {
		var t = teamByTnum(tnum);
		if (!t) return;
		var name = t.Name || ('Team #' + tnum);
		tnConfirm({
			danger: true,
			title: 'Remove team',
			body: 'Remove <strong>' + tnEsc(name) + '</strong> from the tournament?',
			confirmLabel: 'Remove',
			cancelLabel: 'Cancel',
			onConfirm: function() {
				var fd = new FormData();
				fd.append('TeamNumber', tnum);
				fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/removeteam', { method: 'POST', body: fd })
					.then(function(res) { return res.json(); })
					.then(function(d) {
						if (d && d.status === 0) {
							TnConfig.registeredTeams = (TnConfig.registeredTeams || []).filter(function(x) {
								return (parseInt(x.TeamNumber, 10) || 0) !== (parseInt(tnum, 10) || 0);
							});
							tnRenderTeamsRoster();
							tnRenderTeamActions();
						} else {
							// Surface server error (e.g. in a started bracket) without removing.
							tnConfirm({
								title: 'Cannot remove',
								body: tnEsc((d && d.error) ? d.error : 'This team could not be removed.'),
								confirmLabel: 'OK',
								alertOnly: true
							});
						}
					})
					.catch(function(err) {
						console.error('[RemoveTeam] fetch failed:', err);
						tnConfirm({ title: 'No reply from the server', body: window.tnLostText('the team may or may not have been removed'), confirmLabel: 'OK', alertOnly: true });
						window.tnResync();
					});
			}
		});
	};
})();

// ---- Assign Participants (bulk) Modal — bracket-level ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-assignparts-overlay';
	var _bid = 0;

	function el(id) { return document.getElementById(id); }

	// Build warrior/award pills for a registrant (mirrors tnRenderRoster / tnParticipantPills).
	function regPills(r) {
		var pills = '';
		var wc = parseInt(r.WarriorCount, 10) || 0;
		if (wc > 0) {
			pills += '<span class="tn-pill tn-pill-warrior" data-tip="Order of the Warrior x' + wc + '">' + Math.min(wc, 10) + '</span>';
		}
		if (r.IsWarlord) pills += '<span class="tn-pill tn-pill-warlord" data-tip="Warlord">W</span>';
		if (r.IsKnightSword) pills += '<span class="tn-pill tn-pill-knight" data-tip="Knight of the Sword">K</span>';
		return pills ? '<span style="display:inline-flex;gap:3px;vertical-align:middle">' + pills + '</span>' : '';
	}

	function rowMatches(row, term) {
		if (!term) return true;
		var hay = (row.getAttribute('data-search') || '');
		return hay.indexOf(term) !== -1;
	}

	function applyFilter() {
		var term = ((el('tn-assignparts-filter') || {}).value || '').trim().toLowerCase();
		var list = el('tn-assignparts-list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row').forEach(function(row) {
			if (rowMatches(row, term)) row.classList.remove('tn-assignparts-hidden');
			else row.classList.add('tn-assignparts-hidden');
		});
	}

	window.tnOpenAssignParticipantsModal = function(bid) {
		_bid = parseInt(bid, 10) || 0;
		tnHideFeedback('tn-assignparts-feedback');
		var filter = el('tn-assignparts-filter');
		if (filter) filter.value = '';

		var br = (TnConfig.bracketData && TnConfig.bracketData[_bid] && TnConfig.bracketData[_bid].Bracket) ? TnConfig.bracketData[_bid].Bracket : null;
		var label = tnBracketLabel(br) || ('Bracket #' + _bid);
		var sub = el('tn-assignparts-subtitle');
		if (sub) sub.innerHTML = 'Select participants for <strong>' + tnEsc(label) + '</strong>.';

		var regs = TnConfig.registrants || [];
		var list = el('tn-assignparts-list');
		if (!list) return;

		if (!regs.length) {
			list.innerHTML = '<div class="tn-assignparts-empty">No participants registered yet. '
				+ '<a onclick="tnActivateTab(\'participants\')">Register participants first</a>.</div>';
			tnOpenAsSheet(OVERLAY, {});
			return;
		}

		var rows = '';
		regs.forEach(function(r) {
			var pnum = parseInt(r.ParticipantNumber, 10) || 0;
			if (!pnum) return;
			var withdrawn = (r.Status === 'withdrawn');
			// Pre-check if this registrant is already in THIS bracket; withdrawn default unchecked.
			var inBracket = false;
			(r.Brackets || []).forEach(function(b) { if ((parseInt(b.BracketId, 10) || 0) === _bid) inBracket = true; });
			var checked = inBracket && !withdrawn;

			var alias = r.Alias || ('#' + pnum);
			var persona = r.Persona || '';
			var park = r.ParkName || '';
			var subBits = [];
			if (persona) subBits.push(tnEsc(persona));
			if (park) subBits.push(tnEsc(park));
			var subLine = subBits.join(' \u00b7 ');

			var search = (alias + ' ' + persona + ' ' + park).toLowerCase();

			rows += '<label class="tn-assignparts-row' + (withdrawn ? ' tn-assignparts-wd' : '') + '" '
				+ 'data-search="' + tnEsc(search) + '">'
				+ '<input type="checkbox" data-pnum="' + pnum + '" data-was="' + (checked ? '1' : '0') + '"' + (checked ? ' checked' : '') + '>'
				+ '<span class="tn-assignparts-main">'
				+ '<span class="tn-assignparts-alias">' + tnEsc(alias)
				+ (withdrawn ? ' <span class="tn-reg-wd-badge">Withdrawn</span>' : '')
				+ regPills(r) + '</span>'
				+ (subLine ? '<span class="tn-assignparts-sub">' + subLine + '</span>' : '')
				+ '</span>'
				+ '</label>';
		});
		list.innerHTML = rows || '<div class="tn-assignparts-empty">No participants registered yet.</div>';
		applyFilter();
		tnOpenAsSheet(OVERLAY, {});
	};

	window.tnSubmitAssignParticipants = function() {
		var btn = el('tn-assignparts-submit');
		var list = el('tn-assignparts-list');
		if (!list) return;

		var addArr = [], removeArr = [];
		list.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
			var pnum = parseInt(cb.getAttribute('data-pnum'), 10) || 0;
			if (!pnum) return;
			var was = cb.getAttribute('data-was') === '1';
			if (cb.checked && !was) addArr.push(pnum);
			else if (!cb.checked && was) removeArr.push(pnum);
		});

		if (!addArr.length && !removeArr.length) {
			tnCloseModal(OVERLAY);
			return;
		}

		if (btn) btn.disabled = true;
		var base = TnConfig.uir + 'TournamentAjax/bracket/' + _bid + '/';

		var errors = [];
		// Assign and unassign are independent operations — run them in parallel and
		// collect failures from each, so a failure in one does not silently drop the
		// other (e.g. an unchecked-bracket removal isn't lost when an add fails).
		function call(action, arr, failMsg) {
			if (!arr.length) return Promise.resolve(null);
			var fd = new FormData();
			fd.append('TournamentId', TnConfig.tournamentId);
			fd.append('ParticipantNumbers', JSON.stringify(arr));
			return fetch(base + action, { method: 'POST', body: fd })
				.then(function(res) { return res.json(); })
				.then(function(d) { if (!d || d.status !== 0) errors.push((d && d.error) ? d.error : failMsg); })
				.catch(function() { errors.push('No reply from the server: this change may or may not have saved. Close this and reload the page to check.'); window.tnResync({ bids: _bid }); });
		}

		Promise.all([
			call('assign', addArr, 'Failed to assign participants.'),
			call('unassign', removeArr, 'Failed to remove participants.')
		])
			.then(function() {
				if (errors.length) {
					if (btn) btn.disabled = false;
					tnShowFeedback('tn-assignparts-feedback', errors.join(' '), false);
					return;
				}
				// Success. A full reload rebuilds roster chips + bracket card list, so
				// skip the interim registrants refetch the reload would discard (#58).
				tnShowFeedback('tn-assignparts-feedback', 'Saved!', true);
				try { sessionStorage.setItem('tnOpenTab', 'brackets'); sessionStorage.setItem('tnScrollBracket', _bid); } catch (e) {}
				setTimeout(function() { window.location.reload(); }, 500);
			})
			.catch(function(err) {
				console.error('[AssignParts] failed:', err);
				if (btn) btn.disabled = false;
				tnShowFeedback('tn-assignparts-feedback', window.tnLostText('the changes may or may not have saved', { reload: true }), false); window.tnResync({ reload: true });
			});
	};

	var filterEl = el('tn-assignparts-filter');
	if (filterEl) filterEl.addEventListener('input', applyFilter);

	var selectAll = el('tn-assignparts-selectall');
	if (selectAll) selectAll.addEventListener('click', function() {
		var list = el('tn-assignparts-list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row:not(.tn-assignparts-hidden) input[type=checkbox]').forEach(function(cb) { cb.checked = true; });
	});
	var clearBtn = el('tn-assignparts-clear');
	if (clearBtn) clearBtn.addEventListener('click', function() {
		var list = el('tn-assignparts-list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row:not(.tn-assignparts-hidden) input[type=checkbox]').forEach(function(cb) { cb.checked = false; });
	});

	['tn-assignparts-close', 'tn-assignparts-cancel'].forEach(function(id) {
		var e = el(id);
		if (e) e.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});
	var ov = el(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });
	var submit = el('tn-assignparts-submit');
	if (submit) submit.addEventListener('click', tnSubmitAssignParticipants);
})();

// ---- Assign Teams (bulk) Modal — bracket-level (team brackets) ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-assignteams-overlay';
	var _bid = 0;

	function el(id) { return document.getElementById(id); }

	// Team warrior-level pill (mirrors tnRenderTeamsRoster name-cell pill).
	function teamPill(t) {
		var wl = parseInt(t.WarriorLevel, 10) || 0;
		return '<span class="tn-pill tn-pill-team-wl" data-tip="Team warrior level: members’ Warrior levels added up">Lv ' + wl + '</span>';
	}

	function rowMatches(row, term) {
		if (!term) return true;
		var hay = (row.getAttribute('data-search') || '');
		return hay.indexOf(term) !== -1;
	}

	function applyFilter() {
		var term = ((el('tn-assignteams-filter') || {}).value || '').trim().toLowerCase();
		var list = el('tn-assignteams-list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row').forEach(function(row) {
			if (rowMatches(row, term)) row.classList.remove('tn-assignparts-hidden');
			else row.classList.add('tn-assignparts-hidden');
		});
	}

	window.tnOpenAssignTeamsModal = function(bid) {
		_bid = parseInt(bid, 10) || 0;
		tnHideFeedback('tn-assignteams-feedback');
		var filter = el('tn-assignteams-filter');
		if (filter) filter.value = '';

		var br = (TnConfig.bracketData && TnConfig.bracketData[_bid] && TnConfig.bracketData[_bid].Bracket) ? TnConfig.bracketData[_bid].Bracket : null;
		var label = tnBracketLabel(br) || ('Bracket #' + _bid);
		var sub = el('tn-assignteams-subtitle');
		if (sub) sub.innerHTML = 'Select teams for <strong>' + tnEsc(label) + '</strong>.';

		var teams = TnConfig.registeredTeams || [];
		var list = el('tn-assignteams-list');
		if (!list) return;

		if (!teams.length) {
			list.innerHTML = '<div class="tn-assignparts-empty">No teams registered yet. '
				+ '<a onclick="tnCloseModal(\'' + OVERLAY + '\');tnParticipantsSubtab(\'teams\')">Create a team first</a>.</div>';
			tnOpenAsSheet(OVERLAY, {});
			return;
		}

		var rows = '';
		teams.forEach(function(t) {
			var tnum = parseInt(t.TeamNumber, 10) || 0;
			if (!tnum) return;
			var members = t.Members || [];
			// Pre-check if this team is already assigned to THIS bracket.
			var inBracket = false;
			(t.Brackets || []).forEach(function(b) { if ((parseInt(b.BracketId, 10) || 0) === _bid) inBracket = true; });
			var checked = inBracket;

			var name = t.Name || ('Team #' + tnum);
			var mc = members.length;
			var subLine = mc + (mc === 1 ? ' member' : ' members');

			var search = (name).toLowerCase();

			rows += '<label class="tn-assignparts-row" data-search="' + tnEsc(search) + '">'
				+ '<input type="checkbox" data-tnum="' + tnum + '" data-was="' + (checked ? '1' : '0') + '"' + (checked ? ' checked' : '') + '>'
				+ '<span class="tn-assignparts-main">'
				+ '<span class="tn-assignparts-alias">' + tnEsc(name) + ' ' + teamPill(t) + '</span>'
				+ '<span class="tn-assignparts-sub">' + subLine + '</span>'
				+ '</span>'
				+ '</label>';
		});
		list.innerHTML = rows || '<div class="tn-assignparts-empty">No teams registered yet.</div>';
		applyFilter();
		tnOpenAsSheet(OVERLAY, {});
	};

	window.tnSubmitAssignTeams = function() {
		var btn = el('tn-assignteams-submit');
		var list = el('tn-assignteams-list');
		if (!list) return;

		var addArr = [], removeArr = [];
		list.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
			var tnum = parseInt(cb.getAttribute('data-tnum'), 10) || 0;
			if (!tnum) return;
			var was = cb.getAttribute('data-was') === '1';
			if (cb.checked && !was) addArr.push(tnum);
			else if (!cb.checked && was) removeArr.push(tnum);
		});

		if (!addArr.length && !removeArr.length) {
			tnCloseModal(OVERLAY);
			return;
		}

		if (btn) btn.disabled = true;
		var base = TnConfig.uir + 'TournamentAjax/bracket/' + _bid + '/';

		var errors = [];
		// Assign and unassign are independent operations — run them in parallel and
		// collect failures from each, so a failure in one does not silently drop the other.
		function call(action, arr, failMsg) {
			if (!arr.length) return Promise.resolve(null);
			var fd = new FormData();
			fd.append('TournamentId', TnConfig.tournamentId);
			fd.append('TeamNumbers', JSON.stringify(arr));
			return fetch(base + action, { method: 'POST', body: fd })
				.then(function(res) { return res.json(); })
				.then(function(d) { if (!d || d.status !== 0) errors.push((d && d.error) ? d.error : failMsg); })
				.catch(function() { errors.push('No reply from the server: this change may or may not have saved. Close this and reload the page to check.'); window.tnResync({ bids: _bid }); });
		}

		Promise.all([
			call('assignteams', addArr, 'Failed to assign teams.'),
			call('unassignteams', removeArr, 'Failed to remove teams.')
		])
			.then(function() {
				if (errors.length) {
					if (btn) btn.disabled = false;
					tnShowFeedback('tn-assignteams-feedback', errors.join(' '), false);
					return;
				}
				// Success. A full reload rebuilds team roster chips + bracket card team
				// list, so skip the interim registeredteams refetch reload discards (#58).
				tnShowFeedback('tn-assignteams-feedback', 'Saved!', true);
				try { sessionStorage.setItem('tnOpenTab', 'brackets'); sessionStorage.setItem('tnScrollBracket', _bid); } catch (e) {}
				setTimeout(function() { window.location.reload(); }, 500);
			})
			.catch(function(err) {
				console.error('[AssignTeams] failed:', err);
				if (btn) btn.disabled = false;
				tnShowFeedback('tn-assignteams-feedback', window.tnLostText('the changes may or may not have saved', { reload: true }), false); window.tnResync({ reload: true });
			});
	};

	var filterEl = el('tn-assignteams-filter');
	if (filterEl) filterEl.addEventListener('input', applyFilter);

	var selectAll = el('tn-assignteams-selectall');
	if (selectAll) selectAll.addEventListener('click', function() {
		var list = el('tn-assignteams-list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row:not(.tn-assignparts-hidden) input[type=checkbox]').forEach(function(cb) { cb.checked = true; });
	});
	var clearBtn = el('tn-assignteams-clear');
	if (clearBtn) clearBtn.addEventListener('click', function() {
		var list = el('tn-assignteams-list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row:not(.tn-assignparts-hidden) input[type=checkbox]').forEach(function(cb) { cb.checked = false; });
	});

	['tn-assignteams-close', 'tn-assignteams-cancel'].forEach(function(id) {
		var e = el(id);
		if (e) e.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});
	var ov = el(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });
	var submit = el('tn-assignteams-submit');
	if (submit) submit.addEventListener('click', tnSubmitAssignTeams);
})();

// ---- Add Team Modal (team brackets) ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-addteam-overlay';
	var _teamMembers = [];   // [{MundaneId, Persona}]
	var _addedTeams  = 0;
	var _teamTimer;

	window.tnOpenAddTeamModal = function(bracketId, tournamentId) {
		_teamMembers = [];
		_addedTeams  = 0;
		document.getElementById('tn-addteam-bracket-id').value    = bracketId;
		document.getElementById('tn-addteam-tournament-id').value = tournamentId;
		document.getElementById('tn-addteam-name').value          = '';
		document.getElementById('tn-addteam-members').innerHTML   = '';
		tnHideFeedback('tn-addteam-feedback');
		// Show step 1, hide step 2
		document.getElementById('tn-addteam-step1').style.display  = '';
		document.getElementById('tn-addteam-step2').style.display  = 'none';
		document.getElementById('tn-addteam-next').style.display   = '';
		document.getElementById('tn-addteam-submit').style.display = 'none';
		document.getElementById('tn-teamquickadd-section').style.display = 'none';
		tnTeamAcClose();
		// Mobile: bottom sheet; desktop: legacy centered overlay (unchanged).
		tnOpenAsSheet(OVERLAY, {});
		setTimeout(function(){ document.getElementById('tn-addteam-name').focus(); }, 50);
	};

	// Collect mundane IDs already on teams in this bracket
	function tnGetAssignedMundaneIds(bracketId) {
		var assigned = {};
		var bd = TnConfig.bracketData[bracketId];
		if (bd && bd.Participants) {
			bd.Participants.forEach(function(p) {
				if (p.MundaneId > 0) assigned[p.MundaneId] = true;
				if (p.IsTeam && p.Members) p.Members.forEach(function(m){ if (m.MundaneId > 0) assigned[m.MundaneId] = true; });
			});
		}
		return assigned;
	}

	// Build quick-add list for team members (individuals from other brackets, minus already-assigned)
	function tnBuildTeamQuickAdd(bracketId) {
		var section = document.getElementById('tn-teamquickadd-section');
		var panel   = document.getElementById('tn-teamquickadd-list');
		if (!section || !panel) return;
		panel.innerHTML = '';

		var assigned = tnGetAssignedMundaneIds(bracketId);
		// Also exclude members already added to this team
		_teamMembers.forEach(function(m) { assigned[m.MundaneId] = true; });

		var candidates = [];
		var seen = {};
		for (var bid in TnConfig.bracketData) {
			var bData = TnConfig.bracketData[bid];
			if (!bData || !bData.Participants) continue;
			bData.Participants.forEach(function(p) {
				if (p.MundaneId > 0 && !assigned[p.MundaneId] && !seen[p.MundaneId]) {
					seen[p.MundaneId] = true;
					candidates.push(p);
				}
			});
		}

		if (candidates.length === 0) { section.style.display = 'none'; return; }
		section.style.display = '';

		candidates.forEach(function(p) {
			var row = document.createElement('div');
			row.className = 'tn-quickadd-row';
			row.dataset.mid = p.MundaneId;
			var nameEl = document.createElement('span');
			nameEl.className = 'tn-quickadd-name';
			nameEl.textContent = p.Persona || p.Alias || '—';
			var btn = document.createElement('button');
			btn.className = 'tn-btn tn-btn-outline tn-btn-sm';
			btn.style.cssText = 'padding:2px 10px;flex-shrink:0';
			btn.innerHTML = '<i class="fas fa-plus"></i> Add';
			btn.addEventListener('click', function() {
				tnAddTeamMember(p.MundaneId, p.Persona || p.Alias || '');
				row.classList.add('tn-quickadd-done');
				btn.innerHTML = '<i class="fas fa-check"></i>';
				btn.disabled = true;
			});
			row.appendChild(nameEl);
			row.appendChild(btn);
			panel.appendChild(row);
		});
	}

	function tnAddTeamMember(mundaneId, persona) {
		if (!mundaneId || mundaneId <= 0) return;
		// Deduplicate
		for (var i = 0; i < _teamMembers.length; i++) {
			if (_teamMembers[i].MundaneId == mundaneId) return;
		}
		_teamMembers.push({MundaneId: parseInt(mundaneId), Persona: persona});
		tnRenderTeamMembers();
		tnShowFeedback('tn-addteam-feedback', _teamMembers.length + ' member' + (_teamMembers.length !== 1 ? 's' : '') + ' added', true);
		// Disable matching quick-add row
		var qaRows = document.querySelectorAll('#tn-teamquickadd-list .tn-quickadd-row');
		qaRows.forEach(function(r) {
			if (r.dataset.mid == mundaneId) {
				r.classList.add('tn-quickadd-done');
				var b = r.querySelector('button');
				if (b) { b.innerHTML = '<i class="fas fa-check"></i>'; b.disabled = true; }
			}
		});
	}

	function tnRemoveTeamMember(mundaneId) {
		_teamMembers = _teamMembers.filter(function(m) { return m.MundaneId != mundaneId; });
		tnRenderTeamMembers();
		// Re-enable matching quick-add row
		var qaRows = document.querySelectorAll('#tn-teamquickadd-list .tn-quickadd-row');
		qaRows.forEach(function(r) {
			if (r.dataset.mid == mundaneId) {
				r.classList.remove('tn-quickadd-done');
				var b = r.querySelector('button');
				if (b) { b.innerHTML = '<i class="fas fa-plus"></i> Add'; b.disabled = false; }
			}
		});
	}

	function tnRenderTeamMembers() {
		var container = document.getElementById('tn-addteam-members');
		container.innerHTML = '';
		if (_teamMembers.length === 0) {
			container.innerHTML = '<div class="tn-muted" style="font-size:12px;padding:4px 0">No members added yet</div>';
			return;
		}
		_teamMembers.forEach(function(m) {
			var tag = document.createElement('span');
			tag.className = 'tn-team-member-tag';
			tag.innerHTML = '<i class="fas fa-user" style="font-size:12px"></i> ' + tnEsc(m.Persona);
			var x = document.createElement('button');
			x.className = 'tn-team-member-remove';
			x.innerHTML = '&times;';
			x.setAttribute('data-tip', 'Remove');
			x.addEventListener('click', function() { tnRemoveTeamMember(m.MundaneId); });
			tag.appendChild(x);
			container.appendChild(tag);
		});
	}

	// Autocomplete for team member search
	var teamPlayerInput = document.getElementById('tn-addteam-player-text');
	var teamResultsEl   = document.getElementById('tn-addteam-player-results');

	function tnTeamAcClose() {
		if (!teamResultsEl) return;
		teamResultsEl.classList.remove('kn-ac-open');
		teamResultsEl.innerHTML = '';
	}

	function tnTeamAcRender(players) {
		teamResultsEl.innerHTML = '';
		var bracketId = document.getElementById('tn-addteam-bracket-id').value;
		var assigned = tnGetAssignedMundaneIds(bracketId);
		_teamMembers.forEach(function(m) { assigned[m.MundaneId] = true; });

		var filtered = (players || []).filter(function(pl) {
			var mid = pl.MundaneId || pl.mundane_id || 0;
			return mid > 0 && !assigned[mid];
		});

		if (!filtered.length) {
			teamResultsEl.innerHTML = '<div class="kn-ac-item kn-ac-empty">No players found</div>';
			if (teamPlayerInput) tnFixedAcPosition(teamPlayerInput, teamResultsEl);
			teamResultsEl.classList.add('kn-ac-open');
			return;
		}
		filtered.forEach(function(pl) {
			var item = document.createElement('div');
			item.className = 'kn-ac-item';
			item.tabIndex = -1;
			var label = tnEsc(pl.Persona || pl.Name || '');
			var sub   = pl.KAbbr ? (' <span class="tn-muted" style="font-size:12px">(' + tnEsc(pl.KAbbr) + (pl.PAbbr ? ':' + tnEsc(pl.PAbbr) : '') + ')</span>') : '';
			item.innerHTML = label + sub;
			item.addEventListener('mousedown', function(e) {
				e.preventDefault();
				var mid  = pl.MundaneId || pl.mundane_id || 0;
				var name = pl.Persona || pl.Name || '';
				tnAddTeamMember(mid, name);
				teamPlayerInput.value = '';
				tnTeamAcClose();
				teamPlayerInput.focus();
			});
			teamResultsEl.appendChild(item);
		});
		if (teamPlayerInput) tnFixedAcPosition(teamPlayerInput, teamResultsEl);
		teamResultsEl.classList.add('kn-ac-open');
	}

	if (teamPlayerInput && teamResultsEl) {
		teamPlayerInput.addEventListener('input', function() {
			var term = this.value.trim();
			clearTimeout(_teamTimer);
			if (term.length < 2) { tnTeamAcClose(); return; }
			_teamTimer = setTimeout(function() {
				if (!(TnConfig.searchKingdomId > 0)) { tnTeamAcClose(); return; }
				fetch(TnConfig.uir + 'KingdomAjax/playersearch/' + TnConfig.searchKingdomId + '&q=' + encodeURIComponent(term))
					.then(function(r) { return r.json(); })
					.then(function(data) { tnTeamAcRender(data); })
					.catch(function() { tnTeamAcClose(); });
			}, 280);
		});
		teamPlayerInput.addEventListener('blur', function() { setTimeout(tnTeamAcClose, 200); });
	}

	// Next button: advance from step 1 (team name) to step 2 (add members)
	document.getElementById('tn-addteam-next').addEventListener('click', function() {
		var name = document.getElementById('tn-addteam-name').value.trim();
		if (!name) { tnShowFeedback('tn-addteam-feedback', 'Team name is required.', false); return; }
		document.getElementById('tn-addteam-step1').style.display  = 'none';
		document.getElementById('tn-addteam-step2').style.display  = '';
		document.getElementById('tn-addteam-next').style.display   = 'none';
		document.getElementById('tn-addteam-submit').style.display = '';
		document.getElementById('tn-addteam-label').textContent = name;
		tnHideFeedback('tn-addteam-feedback');
		tnRenderTeamMembers();
		var bracketId = document.getElementById('tn-addteam-bracket-id').value;
		tnBuildTeamQuickAdd(bracketId);
		setTimeout(function(){ if (teamPlayerInput) teamPlayerInput.focus(); }, 50);
	});

	// Submit: create team participant with Members array
	document.getElementById('tn-addteam-submit').addEventListener('click', function() {
		var btn          = this;
		var teamName     = document.getElementById('tn-addteam-name').value.trim();
		var bracketId    = document.getElementById('tn-addteam-bracket-id').value;
		var tournamentId = document.getElementById('tn-addteam-tournament-id').value;

		if (!teamName) { tnShowFeedback('tn-addteam-feedback', 'Team name is required.', false); return; }
		if (_teamMembers.length === 0) { tnShowFeedback('tn-addteam-feedback', 'Add at least one member to the team.', false); return; }

		btn.disabled = true;
		var fd = new FormData();
		fd.append('Alias', teamName);
		fd.append('MundaneId', 0);
		fd.append('TournamentId', tournamentId);
		fd.append('Members', JSON.stringify(_teamMembers));

		fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/addparticipant', {method:'POST', body:fd})
			.then(function(r){ return r.json(); })
			.then(function(d){
				btn.disabled = false;
				if (d && d.status === 0) {
					// Hide submit immediately so a fast double-click can't resubmit the
					// (now-cleared) roster during the step-1 reset + refocus window.
					document.getElementById('tn-addteam-submit').style.display = 'none';
					_addedTeams++;
					if (window.tnRefreshRoster) window.tnRefreshRoster();
					tnShowFeedback('tn-addteam-feedback', 'Team "' + tnEsc(teamName) + '" saved! (' + _addedTeams + ' team' + (_addedTeams !== 1 ? 's' : '') + ' added) — add another or close when done.', true);
					// Update local bracketData so assigned IDs are tracked for subsequent adds
					if (TnConfig.bracketData[bracketId]) {
						if (!TnConfig.bracketData[bracketId].Participants) TnConfig.bracketData[bracketId].Participants = [];
						// Push a single team-shaped entry matching the server return shape so
						// tnGetAssignedMundaneIds()/tnBuildTeamQuickAdd() see the team correctly.
						TnConfig.bracketData[bracketId].Participants.push({
							IsTeam: true,
							ParticipantId: d.participantId || 0,
							Alias: teamName,
							MundaneId: 0,
							Members: _teamMembers.map(function(m) { return {MundaneId: m.MundaneId, Persona: m.Persona}; })
						});
					}
					// Reset for next team
					_teamMembers = [];
					document.getElementById('tn-addteam-name').value = '';
					document.getElementById('tn-addteam-members').innerHTML = '';
					document.getElementById('tn-addteam-step1').style.display  = '';
					document.getElementById('tn-addteam-step2').style.display  = 'none';
					document.getElementById('tn-addteam-next').style.display   = '';
					document.getElementById('tn-addteam-submit').style.display = 'none';
					document.getElementById('tn-teamquickadd-section').style.display = 'none';
					setTimeout(function(){ document.getElementById('tn-addteam-name').focus(); }, 50);
				} else {
					tnShowFeedback('tn-addteam-feedback', (d && d.error) ? d.error : 'Failed to save team.', false);
				}
			})
			.catch(function(){
				btn.disabled = false;
				tnShowFeedback('tn-addteam-feedback', window.tnLostText('the team may or may not have been added', { bids: bracketId }), false); window.tnResync({ bids: bracketId });
			});
	});

	// Close/cancel handlers — reload if teams were added
	var teamOv = document.getElementById(OVERLAY);
	if (teamOv) {
		teamOv.addEventListener('click', function(e) {
			if (e.target === teamOv) {
				tnCloseModal(OVERLAY);
				if (_addedTeams > 0) { _addedTeams = 0; window.location.reload(); }
			}
		});
	}
	['tn-addteam-close','tn-addteam-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() {
			tnCloseModal(OVERLAY);
			if (_addedTeams > 0) { _addedTeams = 0; window.location.reload(); }
		});
	});
})();
