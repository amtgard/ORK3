// Tournament page: Adding many entrants or teams to a bracket at once.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ---- shared by the assign dialogs (one entrant in roster.js, one team and the bulk ones here) ----
// One bracket in the "Assign to brackets" list. meta is HTML.
function tnAssignRowHtml(o) {
	return '<div class="tn-assign-row' + (o.locked ? ' tn-assign-disabled' : '') + '"'
		+ (o.tip ? ' data-tip="' + tnEsc(o.tip) + '"' : '') + '>'
		+ '<input type="checkbox" id="' + o.cbId + '" data-bid="' + o.bid + '" '
		+ 'data-was="' + (o.checked ? '1' : '0') + '"'
		+ (o.checked ? ' checked' : '') + (o.locked ? ' disabled' : '') + '>'
		+ '<label for="' + o.cbId + '">' + tnEsc(o.label) + '</label>'
		+ o.meta
		+ '</div>';
}
// What was ticked or unticked since the list was drawn: { add, remove }, the ids held in attr.
function tnTickedChanges(list, attr) {
	var changes = { add: [], remove: [] };
	list.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
		var id = parseInt(cb.getAttribute(attr), 10) || 0;
		if (cb.disabled || !id) return;
		var was = cb.getAttribute('data-was') === '1';
		if (cb.checked && !was) changes.add.push(id);
		else if (!cb.checked && was) changes.remove.push(id);
	});
	return changes;
}
// Put one entrant in, or take them out of, each bracket in changes, one request after the
// other. key: ParticipantNumbers | TeamNumbers; suffix: '' | 'teams'. Resolves to the refusals;
// rejects, with the rest unsent, when a request gets no reply.
function tnAssignToBrackets(key, number, suffix, changes) {
	var errors = [], chain = Promise.resolve();
	function queue(action, bid) {
		chain = chain.then(function() {
			var fd = { TournamentId: TnConfig.tournamentId };
			fd[key] = JSON.stringify([number]);
			return tnPost('bracket/' + bid + '/' + action, fd);
		}).then(function(d) {
			if (!d || d.status !== 0) errors.push((d && d.error) ? d.error : ('Failed to ' + action + ' bracket #' + bid));
		});
	}
	changes.add.forEach(function(bid) { queue('assign' + suffix, bid); });
	changes.remove.forEach(function(bid) { queue('unassign' + suffix, bid); });
	return chain.then(function() { return errors; });
}
// Save the ticked and unticked rows of one bracket. Adding and removing are independent: run
// both and report each failure, so one does not hide the other. key: ParticipantNumbers | TeamNumbers.
function tnSaveAssignment(o) {
	var errors = [];
	if (o.btn) o.btn.disabled = true;
	function call(action, arr, failMsg) {
		if (!arr.length) return null;
		var fd = { TournamentId: TnConfig.tournamentId };
		fd[o.key] = JSON.stringify(arr);
		return tnPost('bracket/' + o.bid + '/' + action, fd)
			.then(function(d) { if (!d || d.status !== 0) errors.push((d && d.error) ? d.error : failMsg); })
			.catch(function() { errors.push('No reply from the server: this change may or may not have saved. Close this and reload the page to check.'); window.tnResync({ bids: o.bid }); });
	}
	Promise.all([
		call('assign' + o.suffix, o.add, 'Failed to assign ' + o.what + '.'),
		call('unassign' + o.suffix, o.remove, 'Failed to remove ' + o.what + '.')
	]).then(function() {
		if (errors.length) {
			if (o.btn) o.btn.disabled = false;
			tnShowFeedback(o.feedback, errors.join(' '), false);
			return;
		}
		// A full reload rebuilds the roster chips and the bracket cards.
		tnShowFeedback(o.feedback, 'Saved!', true);
		try { sessionStorage.setItem('tnOpenTab', 'brackets'); sessionStorage.setItem('tnScrollBracket', o.bid); } catch (e) {}
		setTimeout(function() { window.location.reload(); }, 500);
	});
}

// Wire a bulk picker's filter, Select all, Clear and submit; ids are o.prefix + '-filter' etc.
// o.attr: where a row keeps its number. o.bid(): the bracket. o.key, o.suffix, o.what: as for
// tnSaveAssignment. Returns { applyFilter }.
function tnWireAssignPicker(o) {
	var overlay = o.prefix + '-overlay', feedback = o.prefix + '-feedback';
	function el(name) { return document.getElementById(o.prefix + '-' + name); }

	function applyFilter() {
		var term = ((el('filter') || {}).value || '').trim().toLowerCase();
		var list = el('list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row').forEach(function(row) {
			row.classList.toggle('tn-assignparts-hidden', (row.getAttribute('data-search') || '').indexOf(term) === -1);
		});
	}
	function tickShown(checked) {
		var list = el('list');
		if (!list) return;
		list.querySelectorAll('.tn-assignparts-row:not(.tn-assignparts-hidden) input[type=checkbox]').forEach(function(cb) { cb.checked = checked; });
	}
	function submit() {
		var list = el('list');
		if (!list) return;
		var changes = tnTickedChanges(list, o.attr);
		if (!changes.add.length && !changes.remove.length) {
			tnCloseModal(overlay);
			return;
		}
		tnSaveAssignment({ btn: el('submit'), bid: o.bid(), key: o.key, suffix: o.suffix, what: o.what, add: changes.add, remove: changes.remove, feedback: feedback });
	}

	if (el('filter'))    el('filter').addEventListener('input', applyFilter);
	if (el('selectall')) el('selectall').addEventListener('click', function() { tickShown(true); });
	if (el('clear'))     el('clear').addEventListener('click', function() { tickShown(false); });
	if (el('submit'))    el('submit').addEventListener('click', submit);
	tnWireDialog(overlay, o.prefix);
	return { applyFilter: applyFilter };
}

// ---- One team: assign to brackets, remove ----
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

			rows += tnAssignRowHtml({ cbId: 'tn-teamassign-cb-' + bid, bid: bid, label: label, checked: !!current[bid], tip: tip, meta: meta, locked: disabled });
		});

		var list = document.getElementById('tn-teamassign-list');
		if (list) list.innerHTML = rows || '<div class="tn-assign-empty">No team brackets in this tournament yet.</div>';

		tnOpenAsSheet(TEAMASSIGN_OVERLAY, {});
	};

	function submitTeamAssign() {
		var btn = document.getElementById('tn-teamassign-submit');
		var list = document.getElementById('tn-teamassign-list');
		if (!list) return;

		var changes = tnTickedChanges(list, 'data-bid');
		if (!changes.add.length && !changes.remove.length) {
			tnCloseModal(TEAMASSIGN_OVERLAY);
			return;
		}

		btn.disabled = true;
		tnAssignToBrackets('TeamNumbers', _teamAssignTnum, 'teams', changes).then(function(errors) {
			if (errors.length) {
				btn.disabled = false;
				tnShowFeedback('tn-teamassign-feedback', errors.join(' '), false);
				return;
			}
			// A full reload rebuilds the roster and the bracket cards.
			tnShowFeedback('tn-teamassign-feedback', 'Saved.', true);
			setTimeout(function() { window.location.reload(); }, 600);
		}).catch(function(err) {
			console.error('[TeamAssign] failed:', err);
			btn.disabled = false;
			tnShowFeedback('tn-teamassign-feedback', window.tnLostText('the bracket changes may or may not have saved', { reload: true }), false);
			window.tnResync({ reload: true });
		});
	}

	tnWireDialog(TEAMASSIGN_OVERLAY, 'tn-teamassign');
	var taSubmit = document.getElementById('tn-teamassign-submit');
	if (taSubmit) taSubmit.addEventListener('click', submitTeamAssign);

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
				tnPost('tournament/removeteam', { TeamNumber: tnum })
					.then(function(d) {
						if (d && d.status === 0) {
							TnConfig.registeredTeams = (TnConfig.registeredTeams || []).filter(function(x) {
								return (parseInt(x.TeamNumber, 10) || 0) !== (parseInt(tnum, 10) || 0);
							});
							tnRenderTeamsRoster();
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

	var picker = tnWireAssignPicker({ prefix: 'tn-assignparts', attr: 'data-pnum', bid: function() { return _bid; }, key: 'ParticipantNumbers', suffix: '', what: 'participants' });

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
				+ '<a onclick="tnCloseModal(\'' + OVERLAY + '\');tnActivateTab(\'participants\');tnParticipantsSubtab(\'individuals\')">Register participants first</a>.</div>';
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
				+ tnAwardPills(r) + '</span>'
				+ (subLine ? '<span class="tn-assignparts-sub">' + subLine + '</span>' : '')
				+ '</span>'
				+ '</label>';
		});
		list.innerHTML = rows || '<div class="tn-assignparts-empty">No participants registered yet.</div>';
		picker.applyFilter();
		tnOpenAsSheet(OVERLAY, {});
	};
})();

// ---- Assign Teams (bulk) Modal — bracket-level (team brackets) ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-assignteams-overlay';
	var _bid = 0;

	function el(id) { return document.getElementById(id); }

	var picker = tnWireAssignPicker({ prefix: 'tn-assignteams', attr: 'data-tnum', bid: function() { return _bid; }, key: 'TeamNumbers', suffix: 'teams', what: 'teams' });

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
				+ '<a onclick="tnCloseModal(\'' + OVERLAY + '\');tnActivateTab(\'participants\');tnParticipantsSubtab(\'teams\')">Create a team first</a>.</div>';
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
				+ '<span class="tn-assignparts-alias">' + tnEsc(name) + ' ' + tnTeamLevelPill(t.WarriorLevel) + '</span>'
				+ '<span class="tn-assignparts-sub">' + subLine + '</span>'
				+ '</span>'
				+ '</label>';
		});
		list.innerHTML = rows || '<div class="tn-assignparts-empty">No teams registered yet.</div>';
		picker.applyFilter();
		tnOpenAsSheet(OVERLAY, {});
	};
})();

// ---- Add Team Modal (team brackets) ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-addteam-overlay';
	var _teamMembers = [];   // [{MundaneId, Persona}]
	var _addedTeams  = 0;

	window.tnOpenAddTeamModal = function(bracketId, tournamentId) {
		_addedTeams  = 0;
		document.getElementById('tn-addteam-bracket-id').value    = bracketId;
		document.getElementById('tn-addteam-tournament-id').value = tournamentId;
		tnHideFeedback('tn-addteam-feedback');
		playerSearch.close();
		tnOpenAsSheet(OVERLAY, {});
		showNameStep();
	};

	// Step 1 for a new team: no members, and the name to type.
	function showNameStep() {
		_teamMembers = [];
		document.getElementById('tn-addteam-name').value = '';
		document.getElementById('tn-addteam-members').innerHTML = '';
		document.getElementById('tn-addteam-step1').style.display  = '';
		document.getElementById('tn-addteam-step2').style.display  = 'none';
		document.getElementById('tn-addteam-next').style.display   = '';
		document.getElementById('tn-addteam-submit').style.display = 'none';
		document.getElementById('tn-teamquickadd-section').style.display = 'none';
		setTimeout(function(){ document.getElementById('tn-addteam-name').focus(); }, 50);
	}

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
			var name = p.Persona || p.Alias || '';
			var row = tnQuickAddRow(name, function() { tnAddTeamMember(p.MundaneId, name); });
			row.dataset.mid = p.MundaneId;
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
		renderMembers();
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
		renderMembers();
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

	function renderMembers() {
		tnRenderTeamMembers(document.getElementById('tn-addteam-members'), _teamMembers, tnRemoveTeamMember);
	}

	// Autocomplete for team member search
	var teamPlayerInput = document.getElementById('tn-addteam-player-text');
	var teamResultsEl   = document.getElementById('tn-addteam-player-results');

	var playerSearch = tnPlayerSearch({
		input: teamPlayerInput, list: teamResultsEl,
		skip: function(mid) {
			return tnGetAssignedMundaneIds(document.getElementById('tn-addteam-bracket-id').value)[mid]
				|| _teamMembers.some(function(m) { return +m.MundaneId === +mid; });
		},
		pick: function(mid, name) {
			tnAddTeamMember(mid, name);
			teamPlayerInput.value = '';
			teamPlayerInput.focus();
		}
	});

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
		renderMembers();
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
		tnPost('bracket/' + bracketId + '/addparticipant', { Alias: teamName, MundaneId: 0, TournamentId: tournamentId, Members: JSON.stringify(_teamMembers) })
			.then(function(d){
				btn.disabled = false;
				if (d && d.status === 0) {
					_addedTeams++;
					window.tnRefreshRoster();
					tnShowFeedback('tn-addteam-feedback', 'Team "' + teamName + '" saved! (' + _addedTeams + ' team' + (_addedTeams !== 1 ? 's' : '') + ' added) — add another or close when done.', true);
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
					showNameStep();
				} else {
					tnShowFeedback('tn-addteam-feedback', (d && d.error) ? d.error : 'Failed to save team.', false);
				}
			})
			.catch(function(){
				btn.disabled = false;
				tnShowFeedback('tn-addteam-feedback', window.tnLostText('the team may or may not have been added', { bids: bracketId }), false); window.tnResync({ bids: bracketId });
			});
	});

	// However the dialog closes, reload if teams were added.
	var teamOv = document.getElementById(OVERLAY);
	if (teamOv) teamOv._tnOnClose = function() {
		if (_addedTeams > 0) { _addedTeams = 0; window.location.reload(); }
	};
	tnWireDialog(OVERLAY, 'tn-addteam');
})();
