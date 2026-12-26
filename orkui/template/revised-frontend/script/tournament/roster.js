// Tournament page: Participants tab: roster, registration, teams, and adding one entrant to brackets.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ---- Add Participant Modal ----
(function() {
	var OVERLAY      = 'tn-addparticipant-overlay';
	var playerTimer;
	var _addedCount  = 0;

	window.tnOpenAddParticipantModal = function(bracketId, tournamentId) {
		_addedCount = 0;
		document.getElementById('tn-addparticipant-bracket-id').value    = bracketId;
		document.getElementById('tn-addparticipant-tournament-id').value = tournamentId;
		document.getElementById('tn-addparticipant-alias').value         = '';
		tnApAliasWarn();
		document.getElementById('tn-addparticipant-player-text').value   = '';
		document.getElementById('tn-addparticipant-player-id').value     = '0';
		tnAcClose();
		tnHideFeedback('tn-addparticipant-feedback');
		tnBuildQuickAddList(bracketId, tournamentId);
		// Mobile: present as a bottom sheet (swipe-down dismiss, sticky footer,
		// keyboard-safe height); desktop falls through to the legacy centered
		// overlay so behavior is byte-identical. tnCloseModal routes the
		// _tnSheet overlay back through TnMobile.sheet.close on teardown.
		tnOpenAsSheet(OVERLAY, {});
	};

	// Quick Add list — participants from other brackets not yet in target bracket
	function tnBuildQuickAddList(bracketId, tournamentId) {
		var section = document.getElementById('tn-quickadd-section');
		var panel   = document.getElementById('tn-quickadd-list');
		if (!section || !panel) return;
		panel.innerHTML = '';

		// Collect ParticipantIds already in the target bracket
		var inBracket = {};
		var bd = TnConfig.bracketData[bracketId];
		if (bd && bd.Participants) {
			bd.Participants.forEach(function(p) {
				inBracket['pid' + p.ParticipantId] = true;
				if (p.MundaneId > 0) inBracket['mid' + p.MundaneId] = true;
			});
		}

		// Gather candidates from all other brackets
		var candidates = [];
		var seen = {};
		for (var bid in TnConfig.bracketData) {
			if (parseInt(bid) === parseInt(bracketId)) continue;
			var bData = TnConfig.bracketData[bid];
			if (!bData || !bData.Participants) continue;
			bData.Participants.forEach(function(p) {
				var key = p.MundaneId > 0 ? ('mid' + p.MundaneId) : ('pid' + p.ParticipantId);
				if (!inBracket[key] && !seen[key]) {
					seen[key] = true;
					candidates.push(p);
				}
			});
		}

		if (candidates.length === 0) { section.style.display = 'none'; return; }
		section.style.display = '';

		// Wire Add All button
		var addAllBtn = document.getElementById('tn-quickadd-addall');
		if (addAllBtn) {
			addAllBtn.onclick = function() {
				var rows = document.querySelectorAll('#tn-quickadd-list .tn-quickadd-row:not(.tn-quickadd-done)');
				rows.forEach(function(row) {
					var btn = row.querySelector('button');
					if (btn && !btn.disabled) btn.click();
				});
			};
		}

		candidates.forEach(function(p) {
			var row = document.createElement('div');
			row.className = 'tn-quickadd-row';
			var nameEl = document.createElement('span');
			nameEl.className = 'tn-quickadd-name';
			nameEl.textContent = p.Alias || p.Persona || '—';
			if (p.Persona && p.Alias && p.Alias !== p.Persona) nameEl.setAttribute('data-tip', p.Persona);
			var btn = document.createElement('button');
			btn.className = 'tn-btn tn-btn-outline tn-btn-sm';
			btn.style.cssText = 'padding:2px 10px;flex-shrink:0';
			btn.innerHTML = '<i class="fas fa-plus"></i> Add';
			btn.addEventListener('click', function() { tnQuickAdd(p, bracketId, tournamentId, row); });
			row.appendChild(nameEl);
			row.appendChild(btn);
			panel.appendChild(row);
		});
	}

	function tnQuickAdd(p, bracketId, tournamentId, rowEl) {
		var alias     = p.Alias || p.Persona || '';
		var mundaneId = p.MundaneId || 0;
		if (!alias) return;
		var qBtn = rowEl.querySelector('button');
		if (qBtn) qBtn.disabled = true;
		var fd = new FormData();
		fd.append('Alias', alias);
		fd.append('MundaneId', mundaneId);
		fd.append('TournamentId', tournamentId);
		fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/addparticipant', {method:'POST', body:fd})
			.then(function(r){ return r.json(); })
			.then(function(d){
				if (d && d.status === 0) {
					_addedCount++;
					tnApNoteLate(bracketId);
					if (d.note) tnShowFeedback('tn-addparticipant-feedback', 'Added. ' + d.note, true);
					// Keep bracketData in sync so BracketViz + the quick-add list reflect
					// the add without a full reload (#59). Mirrors the team-add patch.
					if (TnConfig.bracketData[bracketId]) {
						if (!TnConfig.bracketData[bracketId].Participants) TnConfig.bracketData[bracketId].Participants = [];
						TnConfig.bracketData[bracketId].Participants.push({
							ParticipantId: d.participantId || 0,
							ParticipantNumber: d.participantNumber || 0,
							Alias: alias,
							MundaneId: mundaneId,
							Persona: (p && p.Persona) ? p.Persona : alias
						});
					}
					if (window.tnRefreshRoster) window.tnRefreshRoster();
					rowEl.classList.add('tn-quickadd-done');
					if (qBtn) { qBtn.innerHTML = '<i class="fas fa-check"></i>'; qBtn.disabled = true; }
					var card = document.getElementById('tn-bracket-' + bracketId);
					if (card) {
						var emptyEl = card.querySelector('.tn-bracket-body .tn-empty');
						if (emptyEl) emptyEl.remove();
						var ul = card.querySelector('.tn-participant-list');
						if (!ul) { ul = document.createElement('ul'); ul.className = 'tn-participant-list'; var body = card.querySelector('.tn-bracket-body'); if (body) body.insertBefore(ul, body.firstChild); }
						var num = ul.querySelectorAll('li').length + 1;
						var li  = document.createElement('li');
						var seedSpan = document.createElement('span');
						seedSpan.className = d.participantNumber ? 'tn-pid' : 'tn-participant-seed';
						seedSpan.textContent = d.participantNumber || num; if (d.participantNumber) seedSpan.setAttribute('data-tip', 'Player #' + d.participantNumber + ' — same number across every bracket');
						li.appendChild(seedSpan);
						var aliasSpan = document.createElement('span');
						aliasSpan.style.flex = '1';
						aliasSpan.textContent = alias;
						li.appendChild(aliasSpan);
						if (TnConfig.canManage) {
							var rmBtn = document.createElement('button');
							rmBtn.className = 'tn-remove-participant';
							rmBtn.setAttribute('data-pid', String(d.participantId || 0));
							rmBtn.setAttribute('data-bid', String(bracketId));
							rmBtn.setAttribute('data-tid', String(TnConfig.tournamentId));
							rmBtn.setAttribute('data-tip', 'Remove participant');
							rmBtn.innerHTML = '&times;';
							rmBtn.addEventListener('click', function() { tnRemoveParticipant(this); });
							li.appendChild(rmBtn);
						}
						ul.appendChild(li);
						var hdr = card.querySelector('.tn-bracket-header');
						if (hdr) hdr.querySelectorAll('span').forEach(function(s){ if(/\d+ participant/.test(s.textContent)) s.textContent = num + ' participant' + (num !== 1 ? 's' : ''); });
					}
				} else {
					if (qBtn) qBtn.disabled = false;
					tnShowFeedback('tn-addparticipant-feedback', (d && d.error) ? d.error : 'Failed to add.', false);
				}
			})
			.catch(function(){ if (qBtn) qBtn.disabled = false; tnShowFeedback('tn-addparticipant-feedback', window.tnLostText('the participant may or may not have been added', { bids: bracketId }), false); window.tnResync({ bids: bracketId }); });
	}

	// After adds, sync the on-screen BracketViz in place instead of a full reload (#59).
	// The bracket-card DOM + TnConfig.bracketData were already updated per-add, so we
	// only re-render the viz when the changed bracket is the one currently displayed
	// (mirrors the collab refetchBracket guard); otherwise the next tab activation
	// renders it from the patched bracketData.
	// A late entrant joined a running bracket: its pairings or grid changed on the server, so
	// the card and the Run view are fetched fresh when the dialog closes (not patched in place).
	var _lateBids = {};
	function tnApNoteLate(bracketId) {
		var _b = TnConfig.bracketData[bracketId] && TnConfig.bracketData[bracketId].Bracket;
		if (_b && _b.Status && _b.Status !== 'setup') _lateBids[parseInt(bracketId, 10)] = true;
	}
	function tnAfterParticipantsAdded() {
		var _late = Object.keys(_lateBids).map(Number);
		_lateBids = {};
		if (_late.length) {
			if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(_late);
			var _ls = document.getElementById('tn-bv-bracket-select');
			var _lc = _ls ? parseInt(_ls.value, 10) : 0;
			_late.forEach(function(b) { if (b === _lc && typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(b); });
		}
		if (_addedCount <= 0) return;
		_addedCount = 0;
		var _apB = document.getElementById('tn-addparticipant-bracket-id');
		var _apBid = _apB ? parseInt(_apB.value) : 0;
		var _apSel = document.getElementById('tn-bv-bracket-select');
		var _apCur = _apSel ? parseInt(_apSel.value) : 0;
		if (_apBid && _apBid === _apCur && window.tnRenderBracketViz) tnRenderBracketViz(_apBid);
	}

	// However the dialog closes (button, backdrop, Escape, swipe): sync what was added.
	var ov = document.getElementById(OVERLAY);
	if (ov) {
		ov._tnOnClose = tnAfterParticipantsAdded;
		ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });
	}

	// Player autocomplete — kingdom-scoped first, global SOAP fallback
	var playerInput = document.getElementById('tn-addparticipant-player-text');
	var playerIdEl  = document.getElementById('tn-addparticipant-player-id');
	var resultsEl   = document.getElementById('tn-addparticipant-player-results');

	function tnAcClose() {
		if (!resultsEl) return;
		resultsEl.classList.remove('kn-ac-open');
		resultsEl.innerHTML = '';
	}

	function tnAcRender(players) {
		resultsEl.innerHTML = '';
		if (!players || !players.length) {
			resultsEl.innerHTML = '<div class="kn-ac-item kn-ac-empty">No players found</div>';
			if (playerInput) tnFixedAcPosition(playerInput, resultsEl);
			resultsEl.classList.add('kn-ac-open');
			return;
		}
		players.forEach(function(pl) {
			var item = document.createElement('div');
			item.className = 'kn-ac-item';
			item.tabIndex = -1;
			var label = tnEsc(pl.Persona || pl.Name || '');
			var sub   = pl.KAbbr ? (' <span class="tn-muted" style="font-size:12px">(' + tnEsc(pl.KAbbr) + (pl.PAbbr ? ':' + tnEsc(pl.PAbbr) : '') + ')</span>') : '';
			item.innerHTML = label + sub;
			item.addEventListener('mousedown', function(e) {
				e.preventDefault();
				var name = pl.Persona || pl.Name || '';
				playerInput.value = name;
				playerIdEl.value  = pl.MundaneId || pl.mundane_id || 0;
				// Always auto-fill alias (user can adjust)
				var aliasEl = document.getElementById('tn-addparticipant-alias');
				if (aliasEl) { aliasEl.value = name; tnApAliasWarn(); }
				tnAcClose();
			});
			resultsEl.appendChild(item);
		});
		if (playerInput) tnFixedAcPosition(playerInput, resultsEl);
		resultsEl.classList.add('kn-ac-open');
	}

	if (playerInput && resultsEl) {
		playerInput.addEventListener('input', function() {
			var term = this.value.trim();
			playerIdEl.value = '0';
			clearTimeout(playerTimer);
			if (term.length < 2) { tnAcClose(); return; }
			playerTimer = setTimeout(function() {
				if (!(TnConfig.searchKingdomId > 0)) { tnAcClose(); return; }
				// Tiered, non-exclusionary search: same-park -> same-kingdom -> everyone.
				var url = TnConfig.uir + 'KingdomAjax/playersearch/' + TnConfig.searchKingdomId
					+ '&scope=tiered'
					+ (TnConfig.parkId > 0 ? '&ParkId=' + TnConfig.parkId : '')
					+ '&q=' + encodeURIComponent(term);
				fetch(url)
					.then(function(r) { return r.json(); })
					.then(function(data) { tnAcRender(data); })
					.catch(function(err) {
						console.error('[AddParticipant] tiered search failed:', err);
						tnAcClose();
					});
			}, 280);
		});
		playerInput.addEventListener('blur', function() {
			setTimeout(tnAcClose, 200);
		});
	}

	// Long-alias advisory: ORK personas can be long; a >20-char alias renders
	// poorly in brackets/standings. Warn (non-blocking) so the marshal can shorten it.
	function tnApAliasWarn() {
		var a = document.getElementById('tn-addparticipant-alias');
		var w = document.getElementById('tn-addparticipant-alias-warn');
		if (!a || !w) return;
		w.style.display = (a.value.trim().length > 20) ? '' : 'none';
	}
	var _tnApAliasEl = document.getElementById('tn-addparticipant-alias');
	if (_tnApAliasEl) _tnApAliasEl.addEventListener('input', tnApAliasWarn);
	function tnResetAddParticipantForm() {
		document.getElementById('tn-addparticipant-alias').value       = '';
		tnApAliasWarn();
		document.getElementById('tn-addparticipant-player-text').value = '';
		document.getElementById('tn-addparticipant-player-id').value   = '0';
		tnAcClose();
		if (playerInput) { setTimeout(function() { playerInput.focus(); }, 50); }
	}

	// Sync viz on close if participants were added
	['tn-addparticipant-close','tn-addparticipant-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() {
			tnCloseModal(OVERLAY);
			tnAfterParticipantsAdded();
		});
	});

	// Submit
	var submitBtn = document.getElementById('tn-addparticipant-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn          = this;
			var alias        = document.getElementById('tn-addparticipant-alias').value.trim();
			var bracketId    = document.getElementById('tn-addparticipant-bracket-id').value;
			var tournamentId = document.getElementById('tn-addparticipant-tournament-id').value;
			var mundaneId    = document.getElementById('tn-addparticipant-player-id').value;

			if (!alias) { tnShowFeedback('tn-addparticipant-feedback', 'Alias is required.', false); return; }

			var ADD_URL = TnConfig.uir + 'TournamentAjax/bracket/' + bracketId + '/addparticipant';
			btn.disabled = true;
			var fd = new FormData();
			fd.append('Alias',        alias);
			fd.append('MundaneId',    mundaneId);
			fd.append('TournamentId', tournamentId);

			fetch(ADD_URL, { method:'POST', body:fd })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					btn.disabled = false;
					if (d && d.status === 0) {
						_addedCount++;
						// Keep bracketData in sync (#59) — see the quick-add path.
						if (TnConfig.bracketData[bracketId]) {
							if (!TnConfig.bracketData[bracketId].Participants) TnConfig.bracketData[bracketId].Participants = [];
							TnConfig.bracketData[bracketId].Participants.push({
								ParticipantId: d.participantId || 0,
								ParticipantNumber: d.participantNumber || 0,
								Alias: alias,
								MundaneId: parseInt(mundaneId) || 0,
								Persona: alias
							});
						}
						tnApNoteLate(bracketId);
						tnShowFeedback('tn-addparticipant-feedback', d.note
							? 'Added. ' + d.note + ' Add another, or close when done.'
							: 'Added! (' + _addedCount + ' so far) Keep adding, or close when done.', true);
						if (window.tnRefreshRoster) window.tnRefreshRoster();
						// Update bracket card DOM in-place
						var card = document.getElementById('tn-bracket-' + bracketId);
						if (card) {
							var emptyEl = card.querySelector('.tn-bracket-body .tn-empty');
							if (emptyEl) emptyEl.remove();
							var ul = card.querySelector('.tn-participant-list');
							if (!ul) {
								ul = document.createElement('ul');
								ul.className = 'tn-participant-list';
								var body = card.querySelector('.tn-bracket-body');
								if (body) body.insertBefore(ul, body.firstChild);
							}
							var num = ul.querySelectorAll('li').length + 1;
							var li = document.createElement('li');
							var seedSpan2 = document.createElement('span');
							seedSpan2.className = d.participantNumber ? 'tn-pid' : 'tn-participant-seed';
							seedSpan2.textContent = d.participantNumber || num; if (d.participantNumber) seedSpan2.setAttribute('data-tip', 'Player #' + d.participantNumber + ' — same number across every bracket');
							li.appendChild(seedSpan2);
							var aliasSpan2 = document.createElement('span');
							aliasSpan2.style.flex = '1';
							aliasSpan2.textContent = alias;
							li.appendChild(aliasSpan2);
							if (TnConfig.canManage) {
								var rmBtn2 = document.createElement('button');
								rmBtn2.className = 'tn-remove-participant';
								rmBtn2.setAttribute('data-pid', String(d.participantId || 0));
								rmBtn2.setAttribute('data-bid', String(bracketId));
								rmBtn2.setAttribute('data-tid', String(TnConfig.tournamentId));
								rmBtn2.setAttribute('data-tip', 'Remove participant');
								rmBtn2.innerHTML = '&times;';
								rmBtn2.addEventListener('click', function() { tnRemoveParticipant(this); });
								li.appendChild(rmBtn2);
							}
							ul.appendChild(li);
							var hdr = card.querySelector('.tn-bracket-header');
							if (hdr) { hdr.querySelectorAll('span').forEach(function(s) { if (/\d+ participant/.test(s.textContent)) s.textContent = num + ' participant' + (num !== 1 ? 's' : ''); }); }
						}
						tnResetAddParticipantForm();
					} else {
						console.error('[AddParticipant] server error:', d);
						tnShowFeedback('tn-addparticipant-feedback', (d && d.error) ? d.error : 'Failed to add participant.', false);
					}
				})
				.catch(function(err) {
					btn.disabled = false;
					console.error('[AddParticipant] fetch failed:', err);
					tnShowFeedback('tn-addparticipant-feedback', window.tnLostText('the participant may or may not have been added', { bids: bracketId }), false); window.tnResync({ bids: bracketId });
				});
		});
	}
})();

// ---- Participants sub-tabs (Individuals | Teams) ----
// Defined unconditionally so later tasks can call them. Toggles the two
// subpanels, the active class on the toggle buttons, and (when present) the
// swapping action buttons.
function tnParticipantsSubtab(which) {
	var isTeams = (which === 'teams');
	var pInd = document.getElementById('tn-subpanel-individuals');
	var pTeam = document.getElementById('tn-subpanel-teams');
	if (pInd)  pInd.style.display  = isTeams ? 'none' : '';
	if (pTeam) pTeam.style.display = isTeams ? '' : 'none';
	var bInd = document.getElementById('tn-subtab-individuals');
	var bTeam = document.getElementById('tn-subtab-teams');
	if (bInd)  { bInd.classList.toggle('tn-subtab-active', !isTeams); bInd.setAttribute('aria-selected', !isTeams ? 'true' : 'false'); bInd.tabIndex = isTeams ? -1 : 0; }
	if (bTeam) { bTeam.classList.toggle('tn-subtab-active', isTeams); bTeam.setAttribute('aria-selected', isTeams ? 'true' : 'false'); bTeam.tabIndex = isTeams ? 0 : -1; }
	var aInd = document.getElementById('tn-roster-action-individuals');
	var aTeam = document.getElementById('tn-roster-action-teams');
	if (aInd)  aInd.style.display  = isTeams ? 'none' : '';
	if (aTeam) aTeam.style.display = isTeams ? '' : 'none';
}

// Roving-tabindex arrow-key switching for the Individuals | Teams subtabs (mirrors the main tab bar).
function tnParticipantsSubtabKey(e) {
	var k = e.key;
	if (k !== 'ArrowRight' && k !== 'ArrowLeft' && k !== 'ArrowDown' && k !== 'ArrowUp' && k !== 'Home' && k !== 'End') return;
	var tabs = [document.getElementById('tn-subtab-individuals'), document.getElementById('tn-subtab-teams')].filter(Boolean);
	if (!tabs.length) return;
	var i = tabs.indexOf(e.target);
	if (i < 0) return;
	var next;
	if (k === 'Home') next = tabs[0];
	else if (k === 'End') next = tabs[tabs.length - 1];
	else if (k === 'ArrowRight' || k === 'ArrowDown') next = tabs[(i + 1) % tabs.length];
	else next = tabs[(i - 1 + tabs.length) % tabs.length];
	e.preventDefault();
	tnParticipantsSubtab(next === tabs[1] ? 'teams' : 'individuals');
	next.focus();
}

function tnBracketChip(b, cls) {
	// Chips carry the bracket number so two "Single Sword" brackets differ.
	var bid = parseInt(b.BracketId, 10) || 0;
	var n = (TnConfig.bracketNum || {})[bid] || 0;
	var bd = (TnConfig.bracketData || {})[bid];
	var br = bd && bd.Bracket;
	var style = (TnConfig.styleLabels || {})[b.BracketStyle] || b.BracketStyle || '';
	var tip = (n ? 'Bracket ' + n + ': ' : '') + (br ? tnBracketLabel(br).replace(/^#\d+ /, '') + ' \u2014 ' + ((TnConfig.methodLabels || {})[br.Method] || br.Method) : style);
	return '<span class="' + cls + '" data-tip="' + tnEsc(tip) + '">' + (n ? '<span class="tn-bnum" aria-label="Bracket ' + n + '">' + n + '</span>' : '') + tnEsc(style) + (br && TnConfig.methodShort[br.Method] ? '<span class="tn-chip-fmt">' + TnConfig.methodShort[br.Method] + '</span>' : '') + '</span>';
}
// tnRenderTeamsRoster() rebuilds the Teams table from TnConfig.registeredTeams.
// Defined unconditionally (mirror of tnRenderRoster) so later tasks can refresh
// the teams roster after create/edit without a full page reload.
function tnRenderTeamsRoster() {
	var wrap = document.getElementById('tn-teams-table-wrap');
	if (!wrap) return;
	var teams = TnConfig.registeredTeams || [];
	var canManage = !!TnConfig.canManage;
	var styleLabels = TnConfig.styleLabels || {};

	tnDestroyDataTable(document.getElementById('tn-teams-table'));
	if (!teams.length) {
		wrap.innerHTML = '<div class="tn-empty">No teams yet.</div>';
		return;
	}

	var html = '<table class="tn-table" id="tn-teams-table"><thead><tr>'
		+ '<th>Team</th><th>Members</th><th>Brackets</th>'
		+ (canManage ? '<th class="no-export"></th>' : '')
		+ '</tr></thead><tbody>';

	teams.forEach(function(t) {
		var tnum = parseInt(t.TeamNumber, 10) || 0;
		var members = t.Members || [];

		var nameCell = (t.Name ? tnEsc(t.Name) : '&mdash;')
			+ '<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle">'
			+ '<span class="tn-pill tn-pill-team-wl" data-tip="Team warrior level: members’ Warrior levels added up">Lv '
			+ (parseInt(t.WarriorLevel, 10) || 0) + '</span></span>';

		var membersCell;
		if (members.length) {
			membersCell = '<button type="button" class="tn-team-roster-btn" onclick="tnToggleRoster(this)" data-roster-count="' + members.length + '" aria-expanded="false" data-tip="Show or hide who is on this team">' + tnRosterBtnHtml(members.length, false) + '</button>'
				+ tnTeamRosterSrc(members);
		} else {
			membersCell = '<span class="tn-muted">&mdash;</span>';
		}

		var bracketsCell;
		if (t.Brackets && t.Brackets.length) {
			bracketsCell = t.Brackets.map(function(b) { return tnBracketChip(b, 'tn-reg-chip tn-team-chip'); }).join('');
		} else {
			bracketsCell = '<span class="tn-reg-unassigned">Unassigned</span>';
		}

		html += '<tr data-tnum="' + tnum + '">'
			+ '<td style="font-weight:600" data-label="Team">' + nameCell + '</td>'
			+ '<td data-order="' + members.length + '" data-label="Members">' + membersCell + '</td>'
			+ '<td data-label="Brackets">' + bracketsCell + '</td>'
			+ (canManage ? '<td class="tn-actcell"><div class="tn-team-actions" data-tnum="' + tnum + '"></div></td>' : '')
			+ '</tr>';
	});

	html += '</tbody></table>';
	wrap.innerHTML = html;
	tnRenderTeamActions();
	tnInitTeamsTable();
}

// DataTables init for the Teams table. Runs after the action cells are wired
// (paging detaches off-page rows, so they must be populated first).
function tnInitTeamsTable() {
	tnInitDataTable(document.getElementById('tn-teams-table'), {
		csvName: 'Tournament Teams',
		columnDefs: TnConfig.canManage ? [{ targets: -1, orderable: false, searchable: false }] : []
	});
}

// Populate the per-row team action cells (.tn-team-actions) with an Edit button.
// Runs after tnRenderTeamsRoster() rebuilds the table and once on page load for
// the server-rendered rows. Manager-only (cells only exist when canManage).
function tnRenderTeamActions() {
	if (!TnConfig.canManage) return;
	document.querySelectorAll('.tn-team-actions').forEach(function(cell) {
		var tnum = parseInt(cell.dataset.tnum, 10) || 0;
		if (!tnum || cell.dataset.tnWired === '1') return;
		cell.dataset.tnWired = '1';
		var btn = document.createElement('button');
		btn.className = 'tn-btn tn-btn-outline tn-btn-sm';
		btn.setAttribute('data-tip', 'Edit team');
		btn.innerHTML = '<i class="fas fa-pen"></i> Edit';
		btn.addEventListener('click', function() { tnOpenEditTeamModal(tnum); });
		cell.appendChild(btn);

		var assignBtn = document.createElement('button');
		assignBtn.className = 'tn-btn tn-btn-outline tn-btn-sm';
		assignBtn.setAttribute('data-tip', 'Assign to brackets');
		assignBtn.innerHTML = '<i class="fas fa-sitemap"></i> Assign';
		assignBtn.addEventListener('click', function() { tnOpenTeamAssignModal(tnum); });
		cell.appendChild(assignBtn);

		var menu = document.createElement('details');
		menu.className = 'tn-menu tn-row-menu';
		menu.innerHTML = '<summary class="tn-btn tn-btn-outline tn-btn-sm tn-row-menu-btn" aria-label="More team actions"><i class="fas fa-ellipsis-h" aria-hidden="true"></i></summary>'
			+ '<div class="tn-menu-pop" role="menu"><button type="button" class="tn-menu-item tn-menu-danger" role="menuitem"><i class="fas fa-trash" aria-hidden="true"></i><span><strong>Remove team</strong><small>Removes the team from the tournament. Asks first.</small></span></button></div>';
		menu.querySelector('.tn-menu-item').addEventListener('click', function() { menu.open = false; tnRemoveTeam(tnum); });
		cell.appendChild(menu);
	});
}

// ============================================================
// Create / Edit Team modal (tournament-level roster).
// Mirrors the per-bracket "Add Team" member-builder + kingdom-scoped
// player search, plus a "pick from registered individuals" picker.
// OVERRIDES the Task 9 stub via direct assignment (not ||=).
// ============================================================
(function() {
	if (!TnConfig.canManage) {
		window.tnOpenCreateTeamModal = window.tnOpenEditTeamModal = function() {};
		return;
	}
	var OVERLAY = 'tn-createteam-overlay';
	var _ctMembers = [];   // [{MundaneId, Persona}]
	var _ctTimer;

	var nameEl    = document.getElementById('tn-createteam-name');
	var numberEl  = document.getElementById('tn-createteam-number');
	var titleEl   = document.getElementById('tn-createteam-title');
	var membersEl = document.getElementById('tn-createteam-members');
	var playerInput = document.getElementById('tn-createteam-player-text');
	var resultsEl   = document.getElementById('tn-createteam-player-results');
	var submitBtn   = document.getElementById('tn-createteam-submit');

	function ctMemberHas(mid) {
		for (var i = 0; i < _ctMembers.length; i++) {
			if (_ctMembers[i].MundaneId == mid) return true;
		}
		return false;
	}

	function tnAddCreateTeamMember(mundaneId, persona) {
		mundaneId = parseInt(mundaneId, 10) || 0;
		if (mundaneId <= 0 || ctMemberHas(mundaneId)) return;
		_ctMembers.push({MundaneId: mundaneId, Persona: persona || ''});
		tnHideFeedback('tn-createteam-feedback');
		tnRenderCreateTeamMembers();
		tnRenderCreateTeamRegList();
	}

	function tnRemoveCreateTeamMember(mundaneId) {
		_ctMembers = _ctMembers.filter(function(m) { return m.MundaneId != mundaneId; });
		tnHideFeedback('tn-createteam-feedback');
		tnRenderCreateTeamMembers();
		tnRenderCreateTeamRegList();
	}

	function tnRenderCreateTeamMembers() {
		if (!membersEl) return;
		membersEl.innerHTML = '';
		if (_ctMembers.length === 0) {
			membersEl.innerHTML = '<div class="tn-muted" style="font-size:12px;padding:4px 0">No members added yet</div>';
			return;
		}
		_ctMembers.forEach(function(m) {
			var tag = document.createElement('span');
			tag.className = 'tn-team-member-tag';
			tag.innerHTML = '<i class="fas fa-user" style="font-size:12px"></i> ' + tnEsc(m.Persona);
			var x = document.createElement('button');
			x.className = 'tn-team-member-remove';
			x.innerHTML = '&times;';
			x.setAttribute('data-tip', 'Remove');
			x.addEventListener('click', function() { tnRemoveCreateTeamMember(m.MundaneId); });
			tag.appendChild(x);
			membersEl.appendChild(tag);
		});
	}

	// Set (map) of mundane_ids already rostered on ANOTHER registration team —
	// excluding the team currently being edited (identified by the hidden
	// #tn-createteam-number field; empty for a brand-new team, so nothing is
	// excluded). Layered UX guard over the server-side validation.
	function ctOtherTeamMemberSet() {
		var editingNum = parseInt((numberEl && numberEl.value) || '0', 10) || 0;
		var set = {};
		(TnConfig.registeredTeams || []).forEach(function(t) {
			if ((parseInt(t.TeamNumber, 10) || 0) === editingNum) return; // skip the team being edited
			(t.Members || []).forEach(function(m) {
				var mid = parseInt(m.MundaneId, 10) || 0;
				if (mid > 0) set[mid] = t.Name || ('Team ' + t.TeamNumber);
			});
		});
		return set;
	}

	// "Pick from registered individuals": render TnConfig.registrants as
	// clickable add-chips; clicking adds that registrant as a member (deduped).
	function tnRenderCreateTeamRegList() {
		var listEl = document.getElementById('tn-createteam-reglist');
		if (!listEl) return;
		listEl.innerHTML = '';
		var otherSet = ctOtherTeamMemberSet();
		var regs = (TnConfig.registrants || []).filter(function(r) {
			return (parseInt(r.MundaneId, 10) || 0) > 0 && r.Status !== 'withdrawn';
		});
		if (!regs.length) {
			listEl.innerHTML = '<div class="tn-createteam-regempty">No registered individuals to add.</div>';
			return;
		}
		regs.forEach(function(r) {
			var mid = parseInt(r.MundaneId, 10) || 0;
			var added = ctMemberHas(mid);
			var onOther = !added && !!otherSet[mid];
			var chip = document.createElement('span');
			chip.className = 'tn-createteam-regchip'
				+ (added ? ' tn-createteam-regchip-added' : '')
				+ (onOther ? ' tn-createteam-regchip-added' : '');
			var label = r.Persona || r.Alias || '—';
			chip.innerHTML = '<i class="fas fa-' + (added ? 'check' : (onOther ? 'ban' : 'plus')) + '" aria-hidden="true"></i>' + tnEsc(label)
				+ (onOther ? '<span class="tn-ct-reason">already on ' + tnEsc(otherSet[mid]) + '</span>' : '')
				+ (added ? '<span class="tn-ct-reason">added</span>' : '');
			if (onOther) {
				chip.setAttribute('aria-disabled', 'true');
				chip.style.cursor = 'not-allowed';
			} else if (!added) {
				chip.addEventListener('click', function() {
					tnAddCreateTeamMember(mid, r.Persona || r.Alias || '');
				});
			}
			listEl.appendChild(chip);
		});
	}

	// ---- kingdom-scoped player search (mirror Add Team exactly) ----
	function ctAcClose() {
		if (!resultsEl) return;
		resultsEl.classList.remove('kn-ac-open');
		resultsEl.innerHTML = '';
	}

	function ctAcRender(players) {
		resultsEl.innerHTML = '';
		var otherSet = ctOtherTeamMemberSet();
		var filtered = (players || []).filter(function(pl) {
			var mid = pl.MundaneId || pl.mundane_id || 0;
			return mid > 0 && !ctMemberHas(mid) && !otherSet[mid];
		});
		if (!filtered.length) {
			resultsEl.innerHTML = '<div class="kn-ac-item kn-ac-empty">No players found</div>';
			if (playerInput) tnFixedAcPosition(playerInput, resultsEl);
			resultsEl.classList.add('kn-ac-open');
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
				tnAddCreateTeamMember(mid, name);
				playerInput.value = '';
				ctAcClose();
				playerInput.focus();
			});
			resultsEl.appendChild(item);
		});
		if (playerInput) tnFixedAcPosition(playerInput, resultsEl);
		resultsEl.classList.add('kn-ac-open');
	}

	if (playerInput && resultsEl) {
		playerInput.addEventListener('input', function() {
			var term = this.value.trim();
			clearTimeout(_ctTimer);
			if (term.length < 2) { ctAcClose(); return; }
			_ctTimer = setTimeout(function() {
				if (!(TnConfig.searchKingdomId > 0)) { ctAcClose(); return; }
				fetch(TnConfig.uir + 'KingdomAjax/playersearch/' + TnConfig.searchKingdomId + '&q=' + encodeURIComponent(term))
					.then(function(r) { return r.json(); })
					.then(function(data) { ctAcRender(data); })
					.catch(function() { ctAcClose(); });
			}, 280);
		});
		playerInput.addEventListener('blur', function() { setTimeout(ctAcClose, 200); });
	}

	function ctReset() {
		_ctMembers = [];
		if (numberEl)  numberEl.value = '';
		if (nameEl)    nameEl.value = '';
		if (playerInput) playerInput.value = '';
		tnHideFeedback('tn-createteam-feedback');
		ctAcClose();
		tnRenderCreateTeamMembers();
		tnRenderCreateTeamRegList();
		if (submitBtn) submitBtn.disabled = false;
	}

	window.tnOpenCreateTeamModal = function() {
		ctReset();
		if (titleEl) titleEl.innerHTML = '<i class="fas fa-users" style="margin-right:8px;color:#3182ce"></i>Create Team';
		tnOpenAsSheet(OVERLAY, {});
		setTimeout(function() { if (nameEl) nameEl.focus(); }, 50);
	};

	window.tnOpenEditTeamModal = function(teamNumber) {
		teamNumber = parseInt(teamNumber, 10) || 0;
		ctReset();
		var team = null;
		(TnConfig.registeredTeams || []).forEach(function(t) {
			if ((parseInt(t.TeamNumber, 10) || 0) === teamNumber) team = t;
		});
		if (!team) { return; }
		if (numberEl) numberEl.value = teamNumber;
		if (nameEl)   nameEl.value = team.Name || '';
		_ctMembers = (team.Members || []).map(function(m) {
			return {MundaneId: parseInt(m.MundaneId, 10) || 0, Persona: m.Persona || ''};
		}).filter(function(m) { return m.MundaneId > 0; });
		if (titleEl) titleEl.innerHTML = '<i class="fas fa-users" style="margin-right:8px;color:#3182ce"></i>Edit Team';
		tnRenderCreateTeamMembers();
		tnRenderCreateTeamRegList();
		tnOpenAsSheet(OVERLAY, {});
		setTimeout(function() { if (nameEl) nameEl.focus(); }, 50);
	};

	function tnSubmitTeam() {
		var name = (nameEl ? nameEl.value.trim() : '');
		var teamNumber = parseInt(numberEl ? numberEl.value : '', 10) || 0;
		if (!name) { tnShowFeedback('tn-createteam-feedback', 'Team name is required.', false); return; }
		if (_ctMembers.length === 0) { tnShowFeedback('tn-createteam-feedback', 'Add at least one member to the team.', false); return; }

		if (submitBtn) submitBtn.disabled = true;
		var fd = new FormData();
		fd.append('Name', name);
		fd.append('Members', JSON.stringify(_ctMembers.map(function(m) { return {MundaneId: m.MundaneId}; })));
		var action = teamNumber > 0 ? 'updateteam' : 'createteam';
		if (teamNumber > 0) fd.append('TeamNumber', teamNumber);

		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/' + action, {method:'POST', body:fd})
			.then(function(r) { return r.json(); })
			.then(function(d) {
				if (submitBtn) submitBtn.disabled = false;
				if (d && d.status === 0) {
					var msg = teamNumber > 0
						? ('Team "' + name + '" updated.' + (d.RosterLocked ? ' (Roster locked — only the name was changed.)' : ''))
						: ('Team "' + name + '" created.');
					// Re-fetch the teams roster and re-render in place.
					fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/registeredteams')
						.then(function(r) { return r.json(); })
						.then(function(resp) {
							if (resp && resp.status === 0 && resp.teams) {
								TnConfig.registeredTeams = resp.teams;
								tnRenderTeamsRoster();
							}
							tnCloseModal(OVERLAY);
							// The modal's own feedback is hidden once it closes — confirm on the page.
							if (window.tnToast) window.tnToast(msg);
						})
						.catch(function() {
							tnCloseModal(OVERLAY);
							window.tnToast(msg + ' The list updates when the server answers.', 6000);
							window.tnResync();
						});
				} else {
					tnShowFeedback('tn-createteam-feedback', (d && d.error) ? d.error : 'Failed to save team.', false);
				}
			})
			.catch(function() {
				if (submitBtn) submitBtn.disabled = false;
				tnShowFeedback('tn-createteam-feedback', window.tnLostText('the team may or may not have saved', {}), false); window.tnResync({});
			});
	}

	if (submitBtn) submitBtn.addEventListener('click', tnSubmitTeam);

	// Close / cancel / overlay-click / Escape
	var ov = document.getElementById(OVERLAY);
	if (ov) {
		ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });
	}
	['tn-createteam-close','tn-createteam-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});

	// Wire the server-rendered team rows' Edit buttons on load.
	tnRenderTeamActions();
})();

// ---- Participants Roster: render + Register modal ----
// tnRefreshRoster() re-fetches the roster and re-renders it. Every bracket add
// auto-registers the player server-side, so add paths (and peers' changes via
// collab) call this to keep the Participants tab current without a reload.
// Calls within 400ms coalesce into one fetch (e.g. typing a quick bracket).
window.tnRefreshRoster = (function() {
	var timer = null;
	return function() {
		if (!TnConfig.canManage) return; // the registrants endpoint needs a manager session
		clearTimeout(timer);
		timer = setTimeout(function() {
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/registrants')
				.then(function(r) { return r.json(); })
				.then(function(rd) {
					if (rd && rd.status === 0) {
						TnConfig.registrants = rd.registrants || [];
						tnRenderRoster();
					}
				})
				.catch(function() {});
		}, 400);
	};
})();

// tnRenderRoster() rebuilds the Participants table from TnConfig.registrants.
// Defined unconditionally so later tasks (assign-to-bracket, bulk modal) can
// call it to refresh the roster without a full page reload.
function tnRenderRoster() {
	var wrap = document.getElementById('tn-roster-table-wrap');
	if (!wrap) return;
	var regs = TnConfig.registrants || [];
	var canManage = !!TnConfig.canManage;
	var styleLabels = TnConfig.styleLabels || {};

	// Keep the header stat and the Participants tab count in step with the roster.
	// Same rule as the controller's TotalParticipants: distinct people by MundaneId,
	// falling back to the lower-cased alias for alias-only entries.
	var seen = {}, regCount = 0;
	regs.forEach(function(r) {
		var mid = parseInt(r.MundaneId, 10) || 0;
		var key = mid > 0 ? 'mid:' + mid : 'alias:' + String(r.Alias || '').trim().toLowerCase();
		if (!seen[key]) { seen[key] = true; regCount++; }
	});
	var statEl = document.getElementById('tn-stat-participants');
	if (statEl) statEl.textContent = regCount;
	var statLbl = document.getElementById('tn-stat-participants-lbl');
	if (statLbl) statLbl.textContent = regCount === 1 ? 'fighter' : 'fighters';
	var tabCount = document.querySelector('#tn-tabhdr-participants .tn-tab-count');
	if (tabCount) tabCount.textContent = '(' + regCount + ')';

	tnDestroyDataTable(document.getElementById('tn-roster-table'));
	if (!regs.length) {
		wrap.innerHTML = '<div class="tn-empty">No participants registered yet.</div>';
		return;
	}

	var html = '<table class="tn-table tn-cardtable" id="tn-roster-table"><thead><tr>'
		+ '<th>Name</th><th>Park</th><th><span data-tip="Orders of the Warrior (number), Warlord (W), Knight of the Sword (K)">Awards</span></th><th>Brackets</th>'
		+ (canManage ? '<th class="no-export">Actions</th>' : '')
		+ '</tr></thead><tbody>';

	regs.forEach(function(r) {
		var pnum = parseInt(r.ParticipantNumber, 10) || 0;
		var withdrawn = (r.Status === 'withdrawn');

		// Warrior/award pills (mirror PHP tnParticipantPills)
		var pills = '';
		var wc = parseInt(r.WarriorCount, 10) || 0;
		if (wc > 0) {
			var wcShow = Math.min(wc, 10);
			pills += '<span class="tn-pill tn-pill-warrior" data-tip="Order of the Warrior x' + wc + '">' + wcShow + '</span>';
		}
		if (r.IsWarlord) pills += '<span class="tn-pill tn-pill-warlord" data-tip="Warlord">W</span>';
		if (r.IsKnightSword) pills += '<span class="tn-pill tn-pill-knight" data-tip="Knight of the Sword">K</span>';
		var pillsCell = pills
			? '<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle">' + pills + '</span>'
			: '<span class="tn-muted">&mdash;</span>';

		var mid = parseInt(r.MundaneId, 10) || 0;

		// Brackets cell
		var bracketsCell;
		if (r.Brackets && r.Brackets.length) {
			bracketsCell = r.Brackets.map(function(b) { return tnBracketChip(b, 'tn-reg-chip'); }).join('');
		} else {
			bracketsCell = '<span class="tn-reg-unassigned">Unassigned</span>';
		}

		// One Name column. The bracket name leads; the linked persona is a
		// sub-line only when it differs. Unlinked names say so.
		var _alias = String(r.Alias || '').trim(), _persona = String(r.Persona || '').trim();
		var _lead = _alias || _persona;
		var _leadHtml = _lead ? (mid > 0 && _lead === _persona
			? '<a href="' + TnConfig.uir + 'Player/profile/' + mid + '" class="tn-lb-link">' + tnEsc(_lead) + '</a>'
			: tnEsc(_lead)) : '&mdash;';
		var _sub = '';
		if (mid > 0 && _persona && _persona !== _lead) _sub = '<div class="tn-namesub">Player: <a href="' + TnConfig.uir + 'Player/profile/' + mid + '" class="tn-lb-link">' + tnEsc(_persona) + '</a></div>';
		else if (!(mid > 0)) _sub = '<div class="tn-namesub">Not linked to an ORK player</div>';
		var aliasCell = (pnum ? '<span class="tn-pid" data-tip="Player #' + pnum + ', same number across every bracket">' + pnum + '</span>' : '')
			+ _leadHtml
			+ (withdrawn ? ' <span class="tn-reg-wd-badge">Withdrawn</span>' : '') + _sub;

		html += '<tr data-pnum="' + pnum + '"' + (withdrawn ? ' class="tn-reg-withdrawn"' : '') + '>'
			+ '<td style="font-weight:600" data-label="Name" data-order="' + tnEsc(_lead.toLowerCase()) + '">' + aliasCell + '</td>'
			+ '<td class="tn-lb-muted" data-label="Park">' + (r.ParkName ? tnEsc(r.ParkName) : '&mdash;') + '</td>'
			+ '<td data-label="Awards">' + pillsCell + '</td>'
			+ '<td data-label="Brackets">' + bracketsCell + '</td>'
			+ (canManage ? '<td class="tn-actcell">' + tnRegActionsHtml(r) + '</td>' : '')
			+ '</tr>';
	});

	html += '</tbody></table>';
	wrap.innerHTML = html;
	tnInitRosterTable();
}

// DataTables init for the Participants roster. Runs after the action cells are
// populated (paging detaches off-page rows, so they must be filled first).
function tnInitRosterTable() {
	tnInitDataTable(document.getElementById('tn-roster-table'), {
		csvName: 'Tournament Participants',
		columnDefs: TnConfig.canManage ? [{ targets: -1, orderable: false, searchable: false }] : []
	});
}

(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-register-overlay';
	var playerTimer;

	var playerInput = document.getElementById('tn-register-player-text');
	var playerIdEl  = document.getElementById('tn-register-player-id');
	var resultsEl   = document.getElementById('tn-register-player-results');

	function regAcClose() {
		if (!resultsEl) return;
		clearTimeout(playerTimer);
		resultsEl.classList.remove('kn-ac-open');
		resultsEl.innerHTML = '';
	}

	// Anchor under the input and cap the height so the list stops above the
	// modal footer (it must never cover the save buttons). Also used by the
	// tnFixedAcPosition re-anchor loop via _tnAcPlace.
	function regAcPlace() {
		if (!playerInput || !resultsEl) return;
		var r = playerInput.getBoundingClientRect();
		var top = r.bottom + 4;
		resultsEl.style.left  = r.left + 'px';
		resultsEl.style.width = r.width + 'px';
		resultsEl.style.top   = top + 'px';
		var foot = document.querySelector('#' + OVERLAY + ' .tn-modal-footer');
		var limit = foot ? foot.getBoundingClientRect().top : window.innerHeight;
		var room = Math.max(60, Math.floor(limit - top - 6));
		// Never grow past the stylesheet cap (220px / 150px / mobile min(50vh,320px)).
		resultsEl.style.maxHeight = '';
		var cssCap = parseFloat(getComputedStyle(resultsEl).maxHeight);
		resultsEl.style.maxHeight = (cssCap > 0 ? Math.min(room, cssCap) : room) + 'px';
		resultsEl.style.overflowY = 'auto';
	}
	if (resultsEl) {
		resultsEl._tnAcPlace = regAcPlace;
		// Pressing the list's scrollbar/padding must not blur the input (the blur-close would shut it mid-scroll).
		resultsEl.addEventListener('mousedown', function(e) { e.preventDefault(); });
	}

	function regAcRender(players) {
		resultsEl.innerHTML = '';
		if (!players || !players.length) {
			resultsEl.innerHTML = '<div class="kn-ac-item kn-ac-empty">No players found</div>';
			if (playerInput) { tnFixedAcPosition(playerInput, resultsEl); regAcPlace(); }
			resultsEl.classList.add('kn-ac-open');
			return;
		}
		players.forEach(function(pl) {
			var item = document.createElement('div');
			item.className = 'kn-ac-item';
			item.tabIndex = -1;
			var label = tnEsc(pl.Persona || pl.Name || '');
			var sub   = pl.KAbbr ? (' <span class="tn-muted" style="font-size:12px">(' + tnEsc(pl.KAbbr) + (pl.PAbbr ? ':' + tnEsc(pl.PAbbr) : '') + ')</span>') : '';
			item.innerHTML = label + sub;
			item.addEventListener('mousedown', function(e) {
				e.preventDefault();
				var name = pl.Persona || pl.Name || '';
				playerInput.value = name;
				playerIdEl.value  = pl.MundaneId || pl.mundane_id || 0;
				var aliasEl = document.getElementById('tn-register-alias');
				if (aliasEl) aliasEl.value = name;
				regAcClose();
			});
			resultsEl.appendChild(item);
		});
		if (playerInput) { tnFixedAcPosition(playerInput, resultsEl); regAcPlace(); }
		resultsEl.classList.add('kn-ac-open');
	}

	if (playerInput && resultsEl) {
		playerInput.addEventListener('input', function() {
			var term = this.value.trim();
			playerIdEl.value = '0';
			clearTimeout(playerTimer);
			if (term.length < 2) { regAcClose(); return; }
			playerTimer = setTimeout(function() {
				if (!(TnConfig.searchKingdomId > 0)) { regAcClose(); return; }
				var url = TnConfig.uir + 'KingdomAjax/playersearch/' + TnConfig.searchKingdomId + '&q=' + encodeURIComponent(term);
				fetch(url)
					.then(function(r) { return r.json(); })
					.then(function(data) {
						// A response landing after blur/Esc must not re-open the list over the footer.
						if (document.activeElement !== playerInput) return;
						regAcRender(data);
					})
					.catch(function(err) { console.error('[Register] kingdom search failed:', err); regAcClose(); });
			}, 280);
		});
		playerInput.addEventListener('blur', function() {
			setTimeout(regAcClose, 200);
		});
		// Esc closes just the dropdown; preventDefault keeps the modal's Esc handler from closing the modal.
		playerInput.addEventListener('keydown', function(e) {
			if ((e.key === 'Escape' || e.key === 'Esc') && resultsEl.classList.contains('kn-ac-open')) {
				e.preventDefault();
				e.stopPropagation();
				regAcClose();
			}
		});
		// Close on any pointerdown outside the input/dropdown before the click lands.
		// Item selection runs on the item's own mousedown, so presses inside the list are left alone.
		document.addEventListener('pointerdown', function(e) {
			if (!resultsEl.classList.contains('kn-ac-open')) return;
			if (resultsEl.contains(e.target) || e.target === playerInput) return;
			regAcClose();
		}, true);
	}

	// One "visit" per opening of the dialog: a reply that lands after the reeve closed
	// and reopened it must not clear or close the new one.
	var visit = 0, savedThisVisit = 0;

	function regSetBusy(busy) {
		['tn-register-another', 'tn-register-submit'].forEach(function(id) {
			var el = document.getElementById(id);
			if (el) el.disabled = busy;
		});
	}
	// A refused save puts the cursor back on the name, ready to correct (disabling the
	// buttons during the save drops focus out of the dialog).
	function regRefused(msg) {
		regSetBusy(false);
		tnShowFeedback('tn-register-feedback', msg, false);
		var aliasEl = document.getElementById('tn-register-alias');
		if (aliasEl) aliasEl.focus();
	}
	function regClearFighter() {
		if (playerInput) playerInput.value = '';
		if (playerIdEl)  playerIdEl.value = '0';
		var aliasEl = document.getElementById('tn-register-alias');
		if (aliasEl) aliasEl.value = '';
		regAcClose();
	}
	function regRefreshRoster() {
		return fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/registrants')
			.then(function(r) { return r.json(); })
			.then(function(rd) {
				if (rd && rd.status === 0) {
					TnConfig.registrants = rd.registrants || [];
					tnRenderRoster();
				}
			})
			.catch(function(err) {
				console.error('[Register] roster refresh failed:', err);
				window.tnResync();
			});
	}
	// Applies the optional bracket checklist with the existing assign endpoint.
	function regAssign(pnum, picks) {
		if (!pnum || !picks.length) return Promise.resolve();
		var errors = [], chain = Promise.resolve();
		picks.forEach(function(bid) {
			chain = chain.then(function() {
				var fd = new FormData();
				fd.append('TournamentId', TnConfig.tournamentId);
				fd.append('ParticipantNumbers', JSON.stringify([pnum]));
				return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/assign', { method: 'POST', body: fd })
					.then(function(r) { return r.json(); })
					.then(function(d) { if (!d || d.status !== 0) errors.push((d && d.error) || ('Could not add to bracket #' + bid)); })
					.catch(function() { errors.push('No reply for bracket #' + bid + ': they may or may not have been added to it.'); window.tnResync({ bids: bid }); });
			});
		});
		return chain.then(function() {
			if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(picks);
			if (errors.length && window.tnToast) window.tnToast('Registered, but: ' + errors.join(' '));
		});
	}

	window.tnOpenRegisterModal = function() {
		visit++;
		savedThisVisit = 0;
		regClearFighter();
		regSetBusy(false);
		tnHideFeedback('tn-register-feedback');
		document.querySelectorAll('#tn-regbrackets input[type=checkbox]').forEach(function(cb) { cb.checked = false; });
		tnOpenAsSheet(OVERLAY, {});
		if (playerInput) setTimeout(function() { playerInput.focus(); }, 50);
	};

	var closeBtn = document.getElementById('tn-register-close');
	if (closeBtn) closeBtn.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	var ov = document.getElementById(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });

	window.tnSubmitRegister = function(addAnother) {
		var submitEl  = document.getElementById('tn-register-submit');
		if (submitEl.disabled) return;
		var typed     = (playerInput ? playerInput.value : '').trim();
		var alias     = (document.getElementById('tn-register-alias').value || '').trim();
		var mundaneId = document.getElementById('tn-register-player-id').value || '0';

		// Require at least one of alias / selected player
		if (!alias && mundaneId === '0') {
			// Done adding: "Save and Close" on a blank form has nothing left to save.
			if (!addAnother && savedThisVisit && !typed) { tnCloseModal(OVERLAY); return; }
			tnShowFeedback('tn-register-feedback', 'Enter an alias or search and select a player.', false);
			return;
		}

		var REG_URL = TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/register';
		var myVisit = visit;
		var picks = window.tnRegisterBracketPicks ? window.tnRegisterBracketPicks() : [];
		tnHideFeedback('tn-register-feedback');
		regSetBusy(true);
		var fd = new FormData();
		fd.append('Alias',     alias);
		fd.append('MundaneId', mundaneId);

		fetch(REG_URL, { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.then(function(d) {
				if (!d || d.status !== 0) {
					console.error('[Register] server error:', d);
					if (myVisit === visit) regRefused((d && d.error) ? d.error : 'Failed to register participant.');
					return;
				}
				var pnum = parseInt(d.participantNumber, 10) || 0;
				if (d.alreadyRegistered) {
					// Nothing changed: keep the modal open so the duplicate notice is seen.
					return regRefreshRoster().then(function() {
						if (myVisit !== visit) return;
						regRefused('Already registered (#' + pnum + '). Nothing was added.'
							+ (picks.length ? ' Use Brackets on their row to add them to brackets.' : ''));
					});
				}
				return regAssign(pnum, picks).then(regRefreshRoster).then(function() {
					if (myVisit !== visit) return;
					regSetBusy(false);
					savedThisVisit++;
					if (!addAnother) { tnCloseModal(OVERLAY); return; }
					// Bracket ticks stay, so a run of fighters can go into the same brackets.
					regClearFighter();
					tnShowFeedback('tn-register-feedback', 'Registered ' + (alias || typed) + ' (#' + pnum + '). Add the next fighter.', true);
					if (playerInput) playerInput.focus();
				});
			})
			.catch(function(err) {
				console.error('[Register] fetch failed:', err);
				if (myVisit === visit) {
					regRefused(window.tnLostText('the registration may or may not have saved', {}));
				}
				window.tnResync({});
			});
	};

	var submitBtn = document.getElementById('tn-register-submit');
	if (submitBtn) submitBtn.addEventListener('click', function() { tnSubmitRegister(false); });
	var anotherBtn = document.getElementById('tn-register-another');
	if (anotherBtn) anotherBtn.addEventListener('click', function() { tnSubmitRegister(true); });
})();

// ============================================================
// Per-registrant roster actions (Assign to brackets / Withdraw /
// Reactivate / Remove). Buttons are emitted by tnRenderRoster()
// via tnRegActionsHtml(r) so they survive a roster refresh.
// Edit-alias is intentionally NOT offered here: a tournament-level
// registrant has no single bracket_id, and the updatealias endpoint
// is per-bracket (needs data-pid/data-bid). Alias edits remain on the
// per-bracket participant lists. (Task 11)
// ============================================================
(function() {
	if (!TnConfig.canManage) return;
	var ASSIGN_OVERLAY = 'tn-assign-overlay';

	// Find a registrant object in TnConfig.registrants by ParticipantNumber.
	function regByPnum(pnum) {
		pnum = parseInt(pnum, 10) || 0;
		var regs = TnConfig.registrants || [];
		for (var i = 0; i < regs.length; i++) {
			if ((parseInt(regs[i].ParticipantNumber, 10) || 0) === pnum) return regs[i];
		}
		return null;
	}

	// ---- Link a name-only entrant to their ORK player (TD-F13) ----
	// Player search: the house kn-ac-results dropdown, tiered (this park, this kingdom,
	// then everyone) exactly as the Add Participant search.
	(function() {
		var OV = 'tn-linkplayer-overlay';
		var input = document.getElementById('tn-linkplayer-text');
		var idEl = document.getElementById('tn-linkplayer-id');
		var res = document.getElementById('tn-linkplayer-results');
		var submit = document.getElementById('tn-linkplayer-submit');
		if (!input || !idEl || !res || !submit) return;
		var linkPnum = 0, timer = null, visit = 0;
		function acClose() { clearTimeout(timer); res.classList.remove('kn-ac-open'); res.innerHTML = ''; }
		function acRender(players) {
			res.innerHTML = '';
			if (!players || !players.length) {
				res.innerHTML = '<div class="kn-ac-item kn-ac-empty">No players found</div>';
			} else {
				players.forEach(function(pl) {
					var item = document.createElement('div');
					item.className = 'kn-ac-item';
					item.tabIndex = -1;
					item.innerHTML = tnEsc(pl.Persona || pl.Name || '') + (pl.KAbbr ? ' <span class="tn-muted" style="font-size:12px">(' + tnEsc(pl.KAbbr) + (pl.PAbbr ? ':' + tnEsc(pl.PAbbr) : '') + ')</span>' : '');
					item.addEventListener('mousedown', function(e) {
						e.preventDefault();
						input.value = pl.Persona || pl.Name || '';
						idEl.value = pl.MundaneId || pl.mundane_id || 0;
						acClose();
					});
					res.appendChild(item);
				});
			}
			tnFixedAcPosition(input, res);
			res.classList.add('kn-ac-open');
		}
		res.addEventListener('mousedown', function(e) { e.preventDefault(); });
		input.addEventListener('input', function() {
			var term = this.value.trim();
			idEl.value = '0';
			clearTimeout(timer);
			if (term.length < 2 || !(TnConfig.searchKingdomId > 0)) { acClose(); return; }
			timer = setTimeout(function() {
				var url = TnConfig.uir + 'KingdomAjax/playersearch/' + TnConfig.searchKingdomId
					+ '&scope=tiered'
					+ (TnConfig.parkId > 0 ? '&ParkId=' + TnConfig.parkId : '')
					+ '&q=' + encodeURIComponent(term);
				fetch(url).then(function(r) { return r.json(); })
					.then(function(data) { if (document.activeElement === input) acRender(data); })
					.catch(function() { acClose(); });
			}, 280);
		});
		input.addEventListener('blur', function() { setTimeout(acClose, 200); });
		input.addEventListener('keydown', function(e) {
			if ((e.key === 'Escape' || e.key === 'Esc') && res.classList.contains('kn-ac-open')) { e.preventDefault(); e.stopPropagation(); acClose(); }
		});
		function close() { acClose(); tnCloseModal(OV); }
		['tn-linkplayer-close', 'tn-linkplayer-cancel'].forEach(function(id) {
			var b = document.getElementById(id);
			if (b) b.addEventListener('click', close);
		});
		var ov = document.getElementById(OV);
		if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) close(); });

		window.tnOpenLinkPlayer = function(pnum) {
			var r = regByPnum(pnum);
			if (!r) return;
			visit++;
			linkPnum = parseInt(pnum, 10) || 0;
			input.value = '';
			idEl.value = '0';
			submit.disabled = false;
			acClose();
			tnHideFeedback('tn-linkplayer-feedback');
			var sub = document.getElementById('tn-linkplayer-sub');
			if (sub) sub.innerHTML = 'Link <strong>' + tnEsc(r.Alias || ('#' + linkPnum)) + '</strong> (#' + linkPnum + ') to their ORK player. Their results in this tournament then show on the player’s profile; the name in the brackets stays as it is.';
			tnOpenAsSheet(OV, {});
			setTimeout(function() { input.focus(); }, 50);
		};
		submit.addEventListener('click', function() {
			var mid = parseInt(idEl.value, 10) || 0;
			if (!mid) { tnShowFeedback('tn-linkplayer-feedback', 'Search and pick a player from the list.', false); input.focus(); return; }
			var myVisit = visit;
			submit.disabled = true;
			var fd = new FormData();
			fd.append('ParticipantNumber', linkPnum);
			fd.append('MundaneId', mid);
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/linkregistrant', { method: 'POST', body: fd })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					if (myVisit !== visit) return;
					submit.disabled = false;
					if (!d || d.status !== 0) { tnShowFeedback('tn-linkplayer-feedback', (d && d.error) ? d.error : 'The player was not linked.', false); return; }
					close();
					if (window.tnToast) window.tnToast('#' + linkPnum + ' is now linked to ' + (d.persona || 'the player') + '.');
					refreshRoster().catch(function() {});
					// Bracket cards show the player link and profile name.
					var bids = (regByPnum(linkPnum) || {}).Brackets || [];
					if (bids.length && window.tnRefreshBracketCard) window.tnRefreshBracketCard(bids.map(function(b) { return b.BracketId; }));
				})
				.catch(function() {
					if (myVisit !== visit) return;
					submit.disabled = false;
					tnShowFeedback('tn-linkplayer-feedback', window.tnLostText('the player may or may not have been linked', {}), false);
					window.tnResync({});
				});
		});
	})();

	// Build the action-button HTML for one registrant row. Exposed globally so
	// tnRenderRoster() can call it; also used by the on-load population pass for
	// the server-rendered (empty) .tn-reg-actions cells.
	window.tnRegActionsHtml = function(r) {
		var pnum = parseInt(r.ParticipantNumber, 10) || 0;
		var withdrawn = (r.Status === 'withdrawn');
		var html = '<div class="tn-reg-actions" data-pnum="' + pnum + '">';
		html += '<button type="button" class="tn-reg-act-btn" data-tip="Assign to brackets" aria-label="Assign to brackets" '
			+ 'onclick="tnOpenAssignModal(' + pnum + ')"><i class="fas fa-sitemap"></i> Brackets</button>';
		// Withdraw / Remove live in a row menu, each saying what it does; Remove keeps its confirm.
		var who = tnEsc(r.Alias || r.Persona || ('#' + pnum));
		html += '<details class="tn-menu tn-row-menu"><summary class="tn-reg-act-btn tn-row-menu-btn" aria-label="More actions for ' + who + '"><i class="fas fa-ellipsis-h" aria-hidden="true"></i></summary><div class="tn-menu-pop" role="menu">';
		if (withdrawn) {
			html += '<button type="button" class="tn-menu-item" role="menuitem" onclick="this.closest(\'details\').open=false;tnToggleRegStatus(' + pnum + ', this)"><i class="fas fa-undo" aria-hidden="true"></i><span><strong>Reactivate</strong><small>Back on the roster as active.</small></span></button>';
		} else {
			html += '<button type="button" class="tn-menu-item" role="menuitem" onclick="this.closest(\'details\').open=false;tnToggleRegStatus(' + pnum + ', this)"><i class="fas fa-user-slash" aria-hidden="true"></i><span><strong>Withdraw</strong><small>Keeps their results; you can reactivate them later.</small></span></button>';
		}
		// A name-only entry can be linked to the fighter's ORK player later (TD-F13).
		if (!(parseInt(r.MundaneId, 10) > 0)) {
			html += '<button type="button" class="tn-menu-item" role="menuitem" onclick="this.closest(\'details\').open=false;tnOpenLinkPlayer(' + pnum + ')"><i class="fas fa-link" aria-hidden="true"></i><span><strong>Link to ORK player</strong><small>Their results then show on the player’s profile. The name stays.</small></span></button>';
		}
		html += '<div class="tn-menu-sep" role="separator"></div><button type="button" class="tn-menu-item tn-menu-danger" role="menuitem" onclick="this.closest(\'details\').open=false;tnRemoveRegistrant(' + pnum + ')"><i class="fas fa-trash" aria-hidden="true"></i><span><strong>Remove from tournament</strong><small>Also takes them out of setup brackets. Asks first.</small></span></button>';
		html += '</div></details></div>';
		return html;
	};

	// Populate the server-rendered (initially empty) .tn-reg-actions cells once on
	// load. After this, refreshes go through tnRenderRoster() which emits buttons.
	function populateInitialActions() {
		document.querySelectorAll('#tn-roster-table-wrap .tn-reg-actions').forEach(function(cell) {
			if (cell.children.length) return; // already populated
			var r = regByPnum(cell.getAttribute('data-pnum'));
			if (!r) return;
			cell.outerHTML = window.tnRegActionsHtml(r);
		});
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', populateInitialActions);
	} else {
		populateInitialActions();
	}

	// Re-fetch the roster from the server, update TnConfig, re-render. Returns a
	// promise so callers can chain UI updates (close modal, etc.).
	function refreshRoster() {
		return fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/registrants')
			.then(function(r) { return r.json(); })
			.then(function(rd) {
				if (rd && rd.status === 0) {
					TnConfig.registrants = rd.registrants || [];
					tnRenderRoster();
				}
				return rd;
			});
	}

	// ---- Assign to brackets modal ----
	var _assignPnum = 0;

	window.tnOpenAssignModal = function(pnum) {
		_assignPnum = parseInt(pnum, 10) || 0;
		var r = regByPnum(_assignPnum);
		if (!r) return;
		tnHideFeedback('tn-assign-feedback');

		var sub = document.getElementById('tn-assign-subtitle');
		if (sub) sub.innerHTML = 'Assigning <strong>' + tnEsc(r.Alias || ('#' + _assignPnum)) + '</strong> to brackets.';

		// Set of bracket ids this registrant is currently in.
		var current = {};
		(r.Brackets || []).forEach(function(b) { current[parseInt(b.BracketId, 10) || 0] = true; });

		var bd = TnConfig.bracketData || {};
		var rows = '';
		Object.keys(bd).forEach(function(key) {
			var br = (bd[key] && bd[key].Bracket) ? bd[key].Bracket : null;
			if (!br) return;
			var bid    = parseInt(br.BracketId, 10) || 0;
			var status = br.Status || 'setup';
			var isTeam = (br.Participants === 'team');
			var label  = tnBracketLabel(br) || ('Bracket #' + bid);
			var checked = !!current[bid];

			// Team brackets are shown DISABLED (assignment here is individual-only).
			// Non-setup individual brackets are shown DISABLED (participants locked).
			var disabled = isTeam || (status !== 'setup');
			var tip = '';
			var meta = '';
			if (isTeam) {
				tip = 'Assignment is for individual brackets.';
				meta = '<span class="tn-assign-meta">Team</span>';
			} else if (status !== 'setup') {
				tip = 'Bracket has started — participants are locked.';
				meta = '<span class="tn-assign-meta tn-assign-meta-locked">' + tnEsc(status) + '</span>';
			} else {
				meta = '<span class="tn-assign-meta">Setup</span>';
			}

			rows += '<div class="tn-assign-row' + (disabled ? ' tn-assign-disabled' : '') + '"'
				+ (tip ? ' data-tip="' + tnEsc(tip) + '"' : '') + '>'
				+ '<input type="checkbox" id="tn-assign-cb-' + bid + '" data-bid="' + bid + '" '
				+ 'data-was="' + (checked ? '1' : '0') + '"'
				+ (checked ? ' checked' : '') + (disabled ? ' disabled' : '') + '>'
				+ '<label for="tn-assign-cb-' + bid + '">' + tnEsc(label) + '</label>'
				+ meta
				+ '</div>';
		});

		var list = document.getElementById('tn-assign-list');
		if (list) list.innerHTML = rows || '<div class="tn-assign-empty">No brackets in this tournament yet.</div>';

		tnOpenAsSheet(ASSIGN_OVERLAY, {});
	};

	window.tnSubmitAssign = function() {
		var btn = document.getElementById('tn-assign-submit');
		var pnum = _assignPnum;
		var list = document.getElementById('tn-assign-list');
		if (!list) return;

		// Diff checked-vs-was over enabled (setup individual) checkboxes only.
		var toAssign = [], toUnassign = [];
		list.querySelectorAll('input[type=checkbox]').forEach(function(cb) {
			if (cb.disabled) return;
			var bid = parseInt(cb.getAttribute('data-bid'), 10) || 0;
			var was = cb.getAttribute('data-was') === '1';
			if (cb.checked && !was) toAssign.push(bid);
			else if (!cb.checked && was) toUnassign.push(bid);
		});

		if (!toAssign.length && !toUnassign.length) {
			tnCloseModal(ASSIGN_OVERLAY);
			return;
		}

		btn.disabled = true;

		function callBracket(action, bid) {
			var fd = new FormData();
			fd.append('TournamentId', TnConfig.tournamentId);
			fd.append('ParticipantNumbers', JSON.stringify([pnum]));
			return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/' + action, { method: 'POST', body: fd })
				.then(function(res) { return res.json(); })
				.then(function(d) { return { bid: bid, action: action, d: d }; });
		}

		var ops = [];
		toAssign.forEach(function(bid)   { ops.push(['assign', bid]); });
		toUnassign.forEach(function(bid) { ops.push(['unassign', bid]); });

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
			// Keep the touched Brackets-tab cards (participant list, counts) current too.
			if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(ops.map(function(op) { return op[1]; }));
			return refreshRoster();
		}).then(function() {
			btn.disabled = false;
			if (errors.length) {
				tnShowFeedback('tn-assign-feedback', errors.join(' '), false);
			} else {
				tnCloseModal(ASSIGN_OVERLAY);
			}
		}).catch(function(err) {
			console.error('[Assign] failed:', err);
			btn.disabled = false;
			tnShowFeedback('tn-assign-feedback', window.tnLostText('the bracket changes may or may not have saved', { bids: toAssign.concat(toUnassign) }), false); window.tnResync({ bids: toAssign.concat(toUnassign) });
		});
	};

	['tn-assign-close', 'tn-assign-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(ASSIGN_OVERLAY); });
	});
	var assignOv = document.getElementById(ASSIGN_OVERLAY);
	if (assignOv) assignOv.addEventListener('click', function(e) { if (e.target === assignOv) tnCloseModal(ASSIGN_OVERLAY); });
	var assignSubmit = document.getElementById('tn-assign-submit');
	if (assignSubmit) assignSubmit.addEventListener('click', tnSubmitAssign);

	// ---- Withdraw / Reactivate toggle ----
	// The roster Withdraw / Reactivate goes through the same bracket logic as the
	// status menu on each bracket. An in-page dialog says first what happens in each
	// bracket the fighter is in (running round robins ask Forfeit or Annul); finished
	// brackets are left as they are and a bracket disqualification stays.
	window.tnToggleRegStatus = function(pnum, btn) {
		var r = regByPnum(pnum);
		if (!r) return;
		var newStatus = (r.Status === 'withdrawn') ? 'active' : 'withdrawn';
		var name = r.Alias || ('participant #' + pnum);
		var lines = [], needsMode = false, bids = [];
		(r.Brackets || []).forEach(function(b) {
			var bid = parseInt(b.BracketId, 10) || 0;
			if (!bid) return;
			bids.push(bid);
			var bd = (TnConfig.bracketData || {})[bid];
			var br = bd && bd.Bracket ? bd.Bracket : {};
			var st = br.Status || 'setup', m = br.Method || '';
			var label = tnEsc(br.Method ? tnBracketLabel(br) : ((TnConfig.styleLabels || {})[b.BracketStyle] || b.BracketStyle || ('Bracket ' + bid)));
			var what;
			// A bracket disqualification is never touched by the roster Withdraw/Reactivate.
			var _rp = (bd && bd.Participants || []).find(function(p) { return parseInt(p.ParticipantNumber, 10) === parseInt(pnum, 10); });
			if (_rp && String(_rp.Status || '').toLowerCase() === 'disqualified') {
				lines.push('<li>(disqualified in <strong>' + label + '</strong>: unchanged)</li>');
				return;
			}
			if (st === 'complete' || st === 'finalized') what = 'finished: left unchanged (reopen the bracket to change it)';
			else if (newStatus === 'active') what = (st === 'setup' || !st) ? 'back in the draw' : 'back in: automatic results from the withdrawal are undone where nothing later depends on them';
			else if (st === 'setup' || !st) what = 'left out of the draw';
			else if (m === 'single' || m === 'double') what = 'their open match goes to the opponent; they keep the place they reached';
			else if (m === 'round-robin') { what = 'their remaining matches are resolved as chosen below'; needsMode = true; }
			else if (m === 'swiss') what = 'their match in the current round goes to the opponent (a round nobody has fought yet is paired again without them), and they are not paired in later rounds; they keep their record';
			else if (m === 'ironman') what = 'they stop fighting and keep their wins';
			else if (m === 'points') what = 'scoring stops; they keep their score';
			else what = 'updated';
			lines.push('<li><strong>' + label + '</strong>: ' + what + '</li>');
		});
		var body = (newStatus === 'withdrawn'
			? '<p style="margin:0 0 8px">Withdraw <strong>' + tnEsc(name) + '</strong> from the tournament?</p>'
			: '<p style="margin:0 0 8px">Reactivate <strong>' + tnEsc(name) + '</strong>?</p>')
			+ (lines.length ? '<ul style="margin:0 0 8px;padding-left:18px">' + lines.join('') + '</ul>' : '<p class="tn-muted" style="margin:0">Not in any bracket yet.</p>')
			+ (needsMode
				? '<label style="display:block;margin:6px 0;cursor:pointer"><input type="radio" name="tn-regwd-mode" value="forfeit" checked> <strong>Forfeit</strong> — fought matches stand; remaining round-robin matches go to their opponents.</label>'
				+ '<label style="display:block;cursor:pointer"><input type="radio" name="tn-regwd-mode" value="annul"> <strong>Annul</strong> — none of their round-robin matches count.</label>'
				: '');
		tnConfirm({
			title: newStatus === 'withdrawn' ? 'Withdraw from tournament' : 'Reactivate participant',
			body: body,
			confirmLabel: newStatus === 'withdrawn' ? 'Withdraw' : 'Reactivate',
			danger: newStatus === 'withdrawn',
			onConfirm: function() {
				var modeEl = document.querySelector('input[name="tn-regwd-mode"]:checked');
				if (btn) btn.disabled = true;
				var fd = new FormData();
				fd.append('ParticipantNumber', pnum);
				fd.append('Status', newStatus);
				if (modeEl) fd.append('Mode', modeEl.value);
				if (window.tnTagAction) window.tnTagAction(fd);
				if (window.tnCollabNudge) window.tnCollabNudge();
				fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/registrationstatus', { method: 'POST', body: fd })
					.then(function(res) { return res.json(); })
					.then(function(d) {
						if (btn) btn.disabled = false;
						if (!d || d.status !== 0) { window.tnToast((d && d.error) || 'Could not update the participant.', 6000); return; }
						if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
						r.Status = newStatus;
						tnRenderRoster();
						var cnt = { changed: 0, unchanged: 0, finished: 0, disqualified: 0 };
						(d.brackets || []).forEach(function(o) { var k = String(o.Outcome || 'changed'); cnt[k] = (cnt[k] || 0) + 1; });
						var msg = name + (newStatus === 'withdrawn' ? ' withdrawn.' : ' reactivated.');
						if (cnt.finished) msg += ' ' + cnt.finished + ' finished bracket' + (cnt.finished === 1 ? '' : 's') + ' left unchanged: reopen the bracket to change it.';
						if (cnt.disqualified) msg += ' Still disqualified in ' + cnt.disqualified + ' bracket' + (cnt.disqualified === 1 ? '' : 's') + ' (unchanged).';
						(d.brackets || []).forEach(function(o) { if (o.Note) msg += ' ' + String(o.Note); });
						window.tnToast(msg, (d.brackets || []).some(function(o) { return o.Note; }) ? 8000 : 5000);
						// Every bracket they are in: Run view, cards and standings follow.
						bids.forEach(function(b) {
							var sel = document.getElementById('tn-bv-bracket-select');
							if (sel && parseInt(sel.value, 10) === b && typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(b);
						});
						if (bids.length && window.tnRefreshBracketCard) window.tnRefreshBracketCard(bids);
						if (window.tnMarkStandingsDirty) window.tnMarkStandingsDirty();
					})
					.catch(function() {
						if (btn) btn.disabled = false;
						window.tnLost('the participant may or may not have been updated', { bids: bids });
					});
			}
		});
	};

	// ---- Remove registrant ----
	window.tnRemoveRegistrant = function(pnum) {
		var r = regByPnum(pnum);
		if (!r) return;
		var name = r.Alias || ('participant #' + pnum);
		tnConfirm({
			danger: true,
			title: 'Remove registrant',
			body: 'Remove <strong>' + tnEsc(name) + '</strong> from this tournament? This also removes them from any setup brackets they are in.',
			confirmLabel: 'Remove',
			cancelLabel: 'Cancel',
			onConfirm: function() {
				var fd = new FormData();
				fd.append('ParticipantNumber', pnum);
				fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/removeregistrant', { method: 'POST', body: fd })
					.then(function(res) { return res.json(); })
					.then(function(d) {
						if (d && d.status === 0) {
							TnConfig.registrants = (TnConfig.registrants || []).filter(function(x) {
								return (parseInt(x.ParticipantNumber, 10) || 0) !== (parseInt(pnum, 10) || 0);
							});
							tnRenderRoster();
						} else {
							// Surface server error (e.g. in a started bracket) without removing.
							tnConfirm({
								title: 'Cannot remove',
								body: tnEsc((d && d.error) ? d.error : 'This participant could not be removed.'),
								confirmLabel: 'OK',
								alertOnly: true
							});
						}
					})
					.catch(function(err) {
						console.error('[RemoveRegistrant] fetch failed:', err);
						tnConfirm({ title: 'No reply from the server', body: window.tnLostText('the registrant may or may not have been removed'), confirmLabel: 'OK', alertOnly: true });
						window.tnResync();
					});
			}
		});
	};
})();
