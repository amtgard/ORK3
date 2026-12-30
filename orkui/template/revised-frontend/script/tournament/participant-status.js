// Tournament page: the participant status menu on the bracket cards: withdraw, disqualify, rename.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

(function() {
	window.tnToggleParticipantMenu = function(btn) {
		var menu = btn.parentNode.querySelector('.tn-status-menu');
		if (!menu) return;
		// On mobile, replace the absolute dropdown with a bottom action sheet.
		// Reuse the SAME per-row menu items + remove button so the existing
		// tnSetParticipantStatus / tnRemoveParticipant logic (and its DOM updates)
		// runs.
		if (TnMobile.isMobile()) {
			var li = btn.closest('li');
			if (!li) return;
			var statusOf = function(s) { return menu.querySelector('.tn-status-menu-item .tn-sm-dot-' + s); };
			var itemFor = function(s) { var d = statusOf(s); return d ? d.parentNode : null; };
			var removeBtn = li.querySelector('.tn-remove-participant');
			var items = [];
			[['active','Active'], ['withdrawn','Withdrawn'], ['disqualified','Disqualified']].forEach(function(pair) {
				var menuItem = itemFor(pair[0]);
				if (!menuItem) return;
				var onclick = menuItem.getAttribute('onclick') || '';
				// Pull pid + bid out of the existing inline handler so we reuse the
				// exact same arguments the desktop dropdown uses; pass the real menu
				// item element as the 4th arg (menuItemEl) — tnSetParticipantStatus
				// needs it for .closest('li') / menu-state updates.
				var m = onclick.match(/(tnSetParticipantStatus|tnWithdrawIntent)\(\s*(\d+)\s*,\s*'([a-z]+)'\s*,\s*(\d+)/);
				items.push({
					label: pair[1] + (menuItem.classList.contains('tn-sm-active') ? '  \u2713' : ''),
					onTap: function() {
						if (m) {
							window[m[1]](parseInt(m[2], 10), m[3], parseInt(m[4], 10), menuItem);
						}
					}
				});
			});
			if (removeBtn && !removeBtn.disabled) {
				items.push({ label: 'Remove from bracket', danger: true, onTap: function() { tnRemoveParticipant(removeBtn); } });
			}
			TnMobile.sheet.actionSheet(items);
			return;
		}
		// Desktop: absolute dropdown (ARIA menu button). Close all other open menus first.
		document.querySelectorAll('.tn-status-menu.tn-status-open').forEach(function(m) {
			if (m !== menu) window.tnCloseStatusMenu(m, false);
		});
		if (menu.classList.contains('tn-status-open')) { window.tnCloseStatusMenu(menu, true); return; }
		menu.classList.add('tn-status-open');
		btn.setAttribute('aria-expanded', 'true');
		var first = menu.querySelector('[role="menuitem"].tn-sm-active') || menu.querySelector('[role="menuitem"]');
		if (first) first.focus();
	};

	// Closes a participant status menu, syncs aria-expanded, and optionally returns focus to its trigger.
	window.tnCloseStatusMenu = function(menu, returnFocus) {
		if (!menu) return;
		var wasOpen = menu.classList.contains('tn-status-open');
		menu.classList.remove('tn-status-open');
		var trig = menu.parentNode ? menu.parentNode.querySelector('.tn-status-btn') : null;
		if (trig) {
			trig.setAttribute('aria-expanded', 'false');
			// Only reclaim focus if it is still inside the menu (don't steal it from a modal or another control).
			if (returnFocus && wasOpen && menu.contains(document.activeElement)) trig.focus();
		}
	};

	// Keyboard handling for participant status menus: arrows/Home/End move, Esc/Tab close.
	document.addEventListener('keydown', function(e) {
		var menu = e.target && e.target.closest ? e.target.closest('.tn-status-menu.tn-status-open') : null;
		if (!menu) return;
		var items = Array.prototype.slice.call(menu.querySelectorAll('[role="menuitem"]'));
		var i = items.indexOf(e.target);
		var next = null;
		if (e.key === 'ArrowDown') next = items[(i + 1) % items.length];
		else if (e.key === 'ArrowUp') next = items[(i - 1 + items.length) % items.length];
		else if (e.key === 'Home') next = items[0];
		else if (e.key === 'End') next = items[items.length - 1];
		else if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); e.stopPropagation(); window.tnCloseStatusMenu(menu, true); return; }
		else if (e.key === 'Tab') { window.tnCloseStatusMenu(menu, false); return; }
		else return;
		e.preventDefault();
		if (next) next.focus();
	});

	window.tnEditAlias = function(btn){
		var host = btn.closest('li, tr'); if (!host) return;
		var span = host.querySelector('.tn-alias-text'); if (!span || span.dataset.editing === '1') return;
		var pid = btn.getAttribute('data-pid'), bid = btn.getAttribute('data-bid');
		var current = span.getAttribute('data-alias') || span.textContent.trim();
		var originalHTML = span.innerHTML;
		span.dataset.editing = '1';
		var input = document.createElement('input');
		input.type = 'text'; input.className = 'tn-alias-input'; input.maxLength = 100; input.value = current;
		span.innerHTML = ''; span.appendChild(input);
		input.focus(); input.select();
		var done = false;
		function finish(save){
			if (done) return; done = true;
			var val = input.value.trim();
			if (!save || !val || val === current){ span.innerHTML = originalHTML; delete span.dataset.editing; return; }
			var fd = { ParticipantId: pid, TournamentId: TnConfig.tournamentId, Alias: val };
			tnPost('bracket/' + bid + '/updatealias', fd, { tag: true })
				.then(function(d){
					span.innerHTML = originalHTML; delete span.dataset.editing;
					if (d && d.status === 0){
						var nm = d.alias || val; var link = span.querySelector('a');
						if (link) link.textContent = nm; else span.textContent = nm;
						span.setAttribute('data-alias', nm);
						// Patch the cached bracket data so the Run view / Match Results
						// don't keep showing the old name, then refetch + re-render.
						var bd = TnConfig.bracketData && TnConfig.bracketData[bid];
						if (bd) {
							(bd.Participants || []).forEach(function(p){ if (String(p.ParticipantId) === String(pid)) p.Alias = nm; });
							(bd.Matches || []).forEach(function(m){
								if (String(m.Participant1Id) === String(pid)) m.Participant1Alias = nm;
								if (String(m.Participant2Id) === String(pid)) m.Participant2Alias = nm;
							});
						}
						// Re-render the Run view only when it is showing this bracket;
						// otherwise it would swap in bid's content under another bracket's pill.
						if (String(tnRunBid()) === String(bid)) {
							window.tnRefreshAndRender(bid);
						} else {
							window.tnRefreshBracketCard(bid);
							window.tnMarkStandingsDirty();
						}
					} else { window.tnToast((d && d.error) ? d.error : 'Failed to update name.'); }
				})
				.catch(function(){ span.innerHTML = originalHTML; delete span.dataset.editing; window.tnLost('the new name may or may not have saved', { bids: bid }); });
		}
		input.addEventListener('keydown', function(e){
			if (e.key === 'Enter'){ e.preventDefault(); finish(true); }
			else if (e.key === 'Escape'){ e.preventDefault(); finish(false); }
		});
		input.addEventListener('blur', function(){ finish(true); });
	};

	// For round-robin brackets, let the organizer choose how to resolve a
	// withdrawal/DQ (forfeit vs annul). Default per FIDE: <50% of this participant's
	// matches played -> annul; else forfeit. Other formats apply status directly.
	window.tnWithdrawIntent = function(pid, status, bid, menuItemEl) {
		var li = menuItemEl && menuItemEl.closest ? menuItemEl.closest('li') : null;
		var card = li && li.closest ? li.closest('.tn-bracket-card') : null;
		var method = card ? card.getAttribute('data-method') : '';
		var _bdW = (TnConfig.bracketData || {})[bid];
		var bst = (_bdW && _bdW.Bracket && _bdW.Bracket.Status) || (card && card.getAttribute('data-status')) || 'setup';
		var openMenuW = menuItemEl && menuItemEl.closest ? menuItemEl.closest('.tn-status-menu') : null;
		// Already in that status: nothing to do.
		if (menuItemEl && menuItemEl.classList && menuItemEl.classList.contains('tn-sm-active')) { if (openMenuW) window.tnCloseStatusMenu(openMenuW, true); return; }
		var _pW = (_bdW && _bdW.Participants || []).find(function(p) { return parseInt(p.ParticipantId, 10) === parseInt(pid, 10); });
		var pName = _pW ? (_pW.Alias || _pW.Persona || 'This fighter') : ((li && li.querySelector('.tn-alias-text')) ? li.querySelector('.tn-alias-text').textContent.trim() : 'This fighter');
		// Before the draw nothing is played: the fighter is just left out of it.
		if (bst === 'setup' || !bst) { window.tnSetParticipantStatus(pid, status, bid, menuItemEl, ''); return; }
		// How to undo it, naming only controls that will exist afterwards: a withdrawal that
		// ends the bracket (no other fighter left, or every open match is theirs) locks the
		// status menu until the bracket is reopened.
		var _wdMatches = (_bdW && _bdW.Matches) || [];
		var _wdOpen = _wdMatches.filter(function(m) { return parseInt(m.Counts, 10) > 0 && !m.Result; });
		var _wdInv = function(m) { return parseInt(m.Participant1Id, 10) === parseInt(pid, 10) || parseInt(m.Participant2Id, 10) === parseInt(pid, 10); };
		var _wdActive = (_bdW && _bdW.Participants || []).filter(function(p) { return !tnIsOut(p.Status); }).length;
		var _wdEnds = (method !== 'ironman' && method !== 'points') && (_wdActive <= 2 || (_wdOpen.length > 0 && _wdOpen.every(_wdInv)));
		if (method === 'swiss') {
			// Swiss finishes only through a walkover in its last round (or when fewer than two
			// fighters are left to pair). With nothing open the bracket stays live (Finish).
			var _wdLast = 0;
			_wdMatches.forEach(function(m) { if ((m.BracketSide || 'winners') === 'winners') _wdLast = Math.max(_wdLast, parseInt(m.Round, 10) || 0); });
			_wdEnds = _wdOpen.length > 0 && (_wdActive <= 2
				|| (_wdOpen.every(_wdInv) && _wdOpen.every(function(m) { return (parseInt(m.Round, 10) || 0) >= _wdLast; })));
		} else if (_wdOpen.length === 0 && method !== 'ironman' && method !== 'points') {
			// Nothing open (a reopened bracket): round robin and elimination finish at once.
			_wdEnds = true;
		}
		var _wdUndo = _wdEnds
			? 'This finishes the bracket. To undo it, reopen the bracket (Reopen bracket in its More menu), then set them back to Active.'
			: 'To undo it, set them back to Active in this menu.';
		// Round robin asks Forfeit or Annul (below); every other running format says what happens.
		if (method !== 'round-robin') {
			if (openMenuW) window.tnCloseStatusMenu(openMenuW, true);
			var dq = status === 'disqualified';
			var what;
			if (method === 'single' || method === 'double') what = dq
				? 'Their open match goes to the opponent, and they lose their place: a disqualified fighter is not placed.'
				: 'Their open match goes to the opponent. They keep the place they reached (for example, a finalist who withdraws is 2nd).';
			else if (method === 'swiss') what = 'Their match in the current round goes to the opponent; if nobody in that round has fought yet, the round is paired again without them. They are not paired in later rounds' + (dq ? ' and are not placed.' : ', and keep their record and place.');
			else if (method === 'ironman') {
				// Who holds a ring now (the same replay the Run view draws).
				var _imHeld = 0;
				var _imOutW = ((_bdW && _bdW.Participants) || []).filter(function(x) { return tnIsOut(x.Status); }).map(function(x) { return parseInt(x.ParticipantId, 10) || 0; });
				var _imK = window.TnIronman.replay(_wdMatches, (_bdW && _bdW.Bracket && _bdW.Bracket.IronmanStatusLog) || [], _imOutW).kings;
				Object.keys(_imK).forEach(function(r) { if (_imK[r] === parseInt(pid, 10)) _imHeld = parseInt(r, 10); });
				var _imMulti = (parseInt((_bdW && _bdW.Bracket && _bdW.Bracket.Rings) || 1, 10) || 1) > 1;
				what = (dq ? 'They stop fighting and are not placed.' : 'They stop fighting and keep their wins and best streak.')
					+ (_imHeld ? ' They leave ' + (_imMulti ? 'ring ' + _imHeld : 'the ring') + ', which stays open for the next winner.' : '')
					+ (dq ? '' : ' Their current streak ends.');
				_wdUndo = 'Set back to Active (in this menu), they join the line again; ' + (_imHeld ? 'they do not get the ring back.' : 'their streak starts again from their next win.');
			}
			else if (method === 'points') what = dq ? 'Their scores are locked and they are not placed.' : 'Scoring stops for them; they keep their score.';
			else what = '';
			tnConfirm({
				title: (dq ? 'Disqualify ' : 'Withdraw ') + pName + '?',
				body: '<p style="margin:0">' + tnEsc(what) + ' ' + tnEsc(_wdUndo) + '</p>',
				confirmLabel: dq ? 'Disqualify' : 'Withdraw',
				danger: true,
				onConfirm: function() { window.tnSetParticipantStatus(pid, status, bid, menuItemEl, ''); }
			});
			return;
		}

		var verb = (status === 'disqualified') ? 'Disqualify' : 'Withdraw';
		// The last fighter still active: nothing would be left to rank.
		var _lastWarn = _wdActive <= 2 ? '<p class="tn-confirm-warn"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> After this, fewer than two fighters are still active, so the bracket ends. With Annul, ' + (_wdActive <= 1 ? 'no results will remain (No contest).' : 'only the remaining fighter keeps a place.') + '</p>' : '';
		function openModal(defMode) {
			// Close the ⋮ status menu so it doesn't linger behind the confirm.
			var openMenu = menuItemEl && menuItemEl.closest ? menuItemEl.closest('.tn-status-menu') : null;
			if (openMenu) window.tnCloseStatusMenu(openMenu, true);
			tnConfirm({
				title: verb + ' participant',
				body: _lastWarn +
					'<p style="margin:0 0 10px">How should this round-robin participant\u2019s matches be resolved?</p>' +
					'<label style="display:block;margin-bottom:8px;cursor:pointer"><input type="radio" name="tn-wd-mode" value="forfeit"' + (defMode === 'forfeit' ? ' checked' : '') + '> <strong>Forfeit</strong> \u2014 already-fought matches stand; remaining matches become wins for their opponents.</label>' +
					'<label style="display:block;cursor:pointer"><input type="radio" name="tn-wd-mode" value="annul"' + (defMode === 'annul' ? ' checked' : '') + '> <strong>Annul</strong> \u2014 all of their matches stop counting toward everyone\u2019s standings.</label>' +
					'<p style="margin:10px 0 0">' + tnEsc(_wdUndo) + '</p>',
				confirmLabel: verb,
				danger: true,
				onConfirm: function() {
					var sel = document.querySelector('input[name="tn-wd-mode"]:checked');
					window.tnSetParticipantStatus(pid, status, bid, menuItemEl, sel ? sel.value : defMode);
				}
			});
		}

		// FIDE default from this participant's played fraction.
		function defaultFrom(matches) {
			var total = 0, played = 0;
			(matches || []).forEach(function(m) {
				var p1 = parseInt(m.Participant1Id, 10), p2 = parseInt(m.Participant2Id, 10);
				if (p1 === pid || p2 === pid) {
					if (p1 > 0 && p2 > 0) { // ignore bye/placeholder slots
						total++;
						if ((m.Result || '').toString().trim() !== '') played++;
					}
				}
			});
			if (total === 0) return 'forfeit';
			return (played / total < 0.5) ? 'annul' : 'forfeit';
		}

		// Prefer cached matches; otherwise fetch; on any failure default to forfeit.
		var cached = (window.TnConfig && TnConfig.bracketData && TnConfig.bracketData[bid]) ? TnConfig.bracketData[bid].Matches : null;
		if (cached && cached.length) {
			openModal(defaultFrom(cached));
		} else {
			tnGet('bracket/' + bid + '/matches')
				.then(function(d) { openModal(defaultFrom(d && d.status === 0 ? d.matches : [])); })
				.catch(function() { openModal('forfeit'); });
		}
	};

	window.tnSetParticipantStatus = function(pid, status, bid, menuItemEl, mode) {
		// Picking the status the fighter already has changes nothing.
		if (status === 'active' && menuItemEl && menuItemEl.classList && menuItemEl.classList.contains('tn-sm-active')) {
			var _om = menuItemEl.closest ? menuItemEl.closest('.tn-status-menu') : null;
			if (_om) window.tnCloseStatusMenu(_om, true);
			return;
		}
		var fd = { ParticipantId: pid, Status: status, TournamentId: TnConfig.tournamentId };
		if (mode) fd.Mode = mode;
		tnPost('bracket/' + bid + '/updateparticipantstatus', fd, { tag: true })
			.then(function(d) {
				if (d && d.status === 0) {
					window.tnCollabBumpSeq(d.seq);
					var li = menuItemEl.closest('li');
					if (li) {
						// Clear all status classes
						['active','withdrawn','disqualified'].forEach(function(s) {
							li.classList.remove('tn-pstatus-' + s);
						});
						if (status !== 'active') li.classList.add('tn-pstatus-' + status);
						li.dataset.status = status;

						// Update active indicator in menu
						var menu = menuItemEl.closest('.tn-status-menu');
						if (menu) {
							menu.querySelectorAll('.tn-status-menu-item').forEach(function(item) {
								item.classList.remove('tn-sm-active');
							});
							menuItemEl.classList.add('tn-sm-active');
						}

						// Update status pills
						li.querySelectorAll('.tn-pstatus-pill').forEach(function(pill) { pill.remove(); });
						var nameSpan = li.querySelector('span[style*="flex:1"]');
						if (nameSpan) nameSpan.insertAdjacentHTML('beforeend', tnStatusPill(status, ''));
					}
					// Close the menu
					var menuWrap = menuItemEl.closest('.tn-status-menu');
					if (menuWrap) window.tnCloseStatusMenu(menuWrap, true);

					// What the change did beyond the status (Swiss/RR returners rejoining, a fighter
					// left out of an elimination draw): the server says it in d.note.
					if (d.note) window.tnToast(String(d.note), 7000);
					// Reflect bracket changes (walkover advancement / completion) immediately.
					window.tnRefreshAndRender(bid);
				} else {
					window.tnToast((d && d.error) ? d.error : 'Failed to update status.', 6000);
					// The card may be stale (another device finished the bracket): show the current one.
					window.tnRefreshBracketCard(bid);
					window.tnRefreshAndRender(bid);
				}
			})
			.catch(function() { window.tnLost('the status may or may not have changed', { bids: bid }); });
	};

	// Close status menus when clicking elsewhere
	document.addEventListener('click', function(e) {
		if (!e.target.closest('.tn-status-wrap')) {
			document.querySelectorAll('.tn-status-menu.tn-status-open').forEach(function(m) {
				window.tnCloseStatusMenu(m, false);
			});
		}
	});
})();
