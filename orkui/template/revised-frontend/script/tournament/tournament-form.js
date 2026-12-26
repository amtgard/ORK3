// Tournament page: Edit Tournament.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ---- Edit Tournament Modal ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY   = 'tn-edittournament-overlay';
	var parkTimer, eventTimer;

	// The details as this dialog loaded them: sent back on save, so the server can refuse to
	// undo a change someone else made meanwhile.
	var _seen = null;
	var submitLbl = document.getElementById('tn-edittournament-submit');
	function put(id, v) { var el = document.getElementById(id); if (el) el.value = v; }
	function fill(d) {
		_seen = { Name: d.Name, Description: d.Description, Url: d.Url, When: d.When, ParkId: d.ParkId, KingdomId: d.KingdomId, EventCalendarDetailId: d.EventCalendarDetailId };
		put('tn-et-name', d.Name || '');
		put('tn-et-description', d.Description || '');
		put('tn-et-date', d.When || '');
		put('tn-et-url', d.Url || '');
		put('tn-et-park-text', d.ParkName || '');
		put('tn-et-park-id', d.ParkId || 0);
		put('tn-et-kingdom-id', d.KingdomId || 0);
		put('tn-et-event-text', d.EventLabel || '');
		put('tn-et-ecd-id', d.EventCalendarDetailId || 0);
		var kDisp = document.getElementById('tn-et-kingdom-display');
		if (kDisp) kDisp.textContent = TnConfig.kingdomName ? 'Kingdom: ' + TnConfig.kingdomName : '';
		// Human-readable date via Flatpickr (lazy-loaded on first open); the ISO value stays
		// on #tn-et-date.
		var dateEl = document.getElementById('tn-et-date');
		if (dateEl) tnEnsureFlatpickr(function() {
			if (typeof flatpickr !== 'function') return;
			if (!dateEl._tnFp) {
				dateEl._tnFp = flatpickr(dateEl, { dateFormat: 'Y-m-d', altInput: true, altFormat: 'F j, Y',
					// Point the DATE label at the visible alt input so it has an accessible name.
					onReady: function(sel, str, fp) {
						if (!fp.altInput) return;
						fp.altInput.id = 'tn-et-date-alt';
						var lbl = document.querySelector('label[for="tn-et-date"]');
						if (lbl) lbl.setAttribute('for', 'tn-et-date-alt');
					}
				});
			}
			if (d.When) dateEl._tnFp.setDate(d.When, false);
			else dateEl._tnFp.clear();
		});
	}
	window.tnOpenEditTournamentModal = function() {
		tnHideFeedback('tn-edittournament-feedback');
		fill({ Name: TnConfig.tournamentName, Description: TnConfig.tournamentDescription, Url: TnConfig.tournamentUrl, When: TnConfig.tournamentDate,
			ParkId: TnConfig.parkId, ParkName: TnConfig.parkName, KingdomId: TnConfig.kingdomId, EventCalendarDetailId: TnConfig.ecdId, EventLabel: TnConfig.eventLabel });
		tnEtParkAcClose();
		tnEtEventAcClose();
		tnOpenAsSheet(OVERLAY, {});
		// The page may be hours old: put the current details in before anything can be saved.
		if (submitLbl) submitLbl.disabled = true;
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/details', { credentials: 'same-origin' })
			.then(function(r) { return r.json(); })
			.then(function(d) { if (d && d.status === 0 && d.details) fill(d.details); })
			.catch(function() { /* offline: keep the page's values; Seen still protects the save */ })
			.then(function() { if (submitLbl) submitLbl.disabled = false; });
	};

	// ---- Park autocomplete ----
	var parkInput  = document.getElementById('tn-et-park-text');
	var parkIdEl   = document.getElementById('tn-et-park-id');
	var kIdEl      = document.getElementById('tn-et-kingdom-id');
	var kDispEl    = document.getElementById('tn-et-kingdom-display');
	var parkAcEl   = document.getElementById('tn-et-park-results');

	function tnEtParkAcClose() {
		if (parkAcEl) { parkAcEl.innerHTML = ''; parkAcEl.classList.remove('kn-ac-open'); }
	}
	function tnEtParkAcRender(parks) {
		if (!parkAcEl) return;
		parkAcEl.innerHTML = '';
		if (!parks || !parks.length) {
			parkAcEl.innerHTML = '<div class="kn-ac-item kn-ac-empty">No parks found</div>';
			if (parkInput) tnFixedAcPosition(parkInput, parkAcEl);
			parkAcEl.classList.add('kn-ac-open');
			return;
		}
		parks.forEach(function(pk) {
			var item = document.createElement('div');
			item.className = 'kn-ac-item';
			item.tabIndex = -1;
			var sub = pk.KingdomName ? ' <span class="tn-muted" style="font-size:12px">(' + tnEsc(pk.KingdomName) + ')</span>' : '';
			item.innerHTML = tnEsc(pk.ParkName) + sub;
			item.addEventListener('mousedown', function(e) {
				e.preventDefault();
				if (parkInput) parkInput.value = pk.ParkName    || '';
				if (parkIdEl)  parkIdEl.value  = pk.ParkId      || 0;
				if (kIdEl)     kIdEl.value     = pk.KingdomId   || 0;
				if (kDispEl)   kDispEl.textContent = pk.KingdomName ? 'Kingdom: ' + pk.KingdomName : '';
				tnEtParkAcClose();
			});
			parkAcEl.appendChild(item);
		});
		if (parkInput) tnFixedAcPosition(parkInput, parkAcEl);
		parkAcEl.classList.add('kn-ac-open');
	}
	if (parkInput && parkAcEl) {
		parkInput.addEventListener('input', function() {
			var term = this.value.trim();
			if (parkIdEl) parkIdEl.value = '0';
			clearTimeout(parkTimer);
			if (term.length < 2) { tnEtParkAcClose(); return; }
			parkTimer = setTimeout(function() {
				fetch(TnConfig.uir + 'TournamentAjax/parksearch&q=' + encodeURIComponent(term))
					.then(function(r) { return r.json(); })
					.then(function(data) { tnEtParkAcRender(Array.isArray(data) ? data : []); })
					.catch(function() { tnEtParkAcClose(); });
			}, 280);
		});
		parkInput.addEventListener('blur', function() { setTimeout(tnEtParkAcClose, 200); });
	}

	// ---- Event autocomplete ----
	var evInput  = document.getElementById('tn-et-event-text');
	var evEcdEl  = document.getElementById('tn-et-ecd-id');
	var evAcEl   = document.getElementById('tn-et-event-results');
	var evClear  = document.getElementById('tn-et-event-clear');

	function tnEtEventAcClose() {
		if (evAcEl) { evAcEl.innerHTML = ''; evAcEl.classList.remove('kn-ac-open'); }
	}
	function tnEtEventAcRender(events) {
		if (!evAcEl) return;
		evAcEl.innerHTML = '';
		if (!events || !events.length) {
			evAcEl.innerHTML = '<div class="kn-ac-item kn-ac-empty">No events found</div>';
			if (evInput) tnFixedAcPosition(evInput, evAcEl);
			evAcEl.classList.add('kn-ac-open');
			return;
		}
		events.forEach(function(ev) {
			var item = document.createElement('div');
			item.className = 'kn-ac-item';
			item.tabIndex = -1;
			item.textContent = ev.Label || ev.EventName || '';
			item.addEventListener('mousedown', function(e) {
				e.preventDefault();
				if (evInput) evInput.value = ev.Label || ev.EventName || '';
				if (evEcdEl) evEcdEl.value = ev.EcdId || 0;
				tnEtEventAcClose();
			});
			evAcEl.appendChild(item);
		});
		if (evInput) tnFixedAcPosition(evInput, evAcEl);
		evAcEl.classList.add('kn-ac-open');
	}
	if (evInput && evAcEl) {
		evInput.addEventListener('input', function() {
			var term = this.value.trim();
			if (evEcdEl) evEcdEl.value = '0';
			clearTimeout(eventTimer);
			if (term.length < 2) { tnEtEventAcClose(); return; }
			eventTimer = setTimeout(function() {
				fetch(TnConfig.uir + 'TournamentAjax/eventsearch&q=' + encodeURIComponent(term) + '&KingdomId=' + (parseInt(TnConfig.searchKingdomId, 10) || 0))
					.then(function(r) { return r.json(); })
					.then(function(data) { tnEtEventAcRender(Array.isArray(data) ? data : []); })
					.catch(function() { tnEtEventAcClose(); });
			}, 280);
		});
		evInput.addEventListener('blur', function() { setTimeout(tnEtEventAcClose, 200); });
	}
	if (evClear) {
		evClear.addEventListener('click', function() {
			if (evInput)  evInput.value  = '';
			if (evEcdEl)  evEcdEl.value  = '0';
			tnEtEventAcClose();
		});
	}

	['tn-edittournament-close', 'tn-edittournament-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});
	var ov = document.getElementById(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });

	var submitBtn = document.getElementById('tn-edittournament-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn  = this;
			var name = document.getElementById('tn-et-name').value.trim();
			if (!name) { tnShowFeedback('tn-edittournament-feedback', 'Name is required.', false); return; }
			btn.disabled = true;
			var fd = new FormData();
			fd.append('Name',                  name);
			fd.append('Description',           document.getElementById('tn-et-description').value.trim());
			fd.append('Url',                   document.getElementById('tn-et-url').value.trim());
			fd.append('When',                  document.getElementById('tn-et-date').value);
			fd.append('ParkId',                document.getElementById('tn-et-park-id').value   || 0);
			fd.append('KingdomId',             document.getElementById('tn-et-kingdom-id').value || 0);
			fd.append('EventCalendarDetailId', document.getElementById('tn-et-ecd-id').value    || 0);
			if (_seen) fd.append('Seen', JSON.stringify(_seen));
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/updatetournament', { method: 'POST', body: fd })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					btn.disabled = false;
					if (d && d.status === 0) {
						tnShowFeedback('tn-edittournament-feedback', 'Tournament updated!', true);
						setTimeout(function() { tnCloseModal(OVERLAY); window.location.reload(); }, 800);
					} else {
						tnShowFeedback('tn-edittournament-feedback', (d && d.error) ? d.error : 'Failed to save changes.', false);
					}
				})
				.catch(function() { btn.disabled = false; tnShowFeedback('tn-edittournament-feedback', window.tnLostText('the changes may or may not have saved', { reload: true }), false); window.tnResync({ reload: true }); });
		});
	}

	// Delete tournament (TD-F12): step 1 opens the panel, step 2 is typing the exact name.
	var delOpen = document.getElementById('tn-et-delete-open');
	var delPanel = document.getElementById('tn-et-delete-panel');
	var delName = document.getElementById('tn-et-delete-name');
	var delGo = document.getElementById('tn-et-delete-go');
	var delCancel = document.getElementById('tn-et-delete-cancel');
	function delNorm(s) { return String(s || '').trim().replace(/\s+/g, ' ').toLowerCase(); }
	function delReset() {
		if (!delPanel) return;
		delPanel.hidden = true;
		if (delOpen) { delOpen.hidden = false; delOpen.setAttribute('aria-expanded', 'false'); }
		if (delName) delName.value = '';
		if (delGo) delGo.disabled = true;
	}
	if (delOpen && delPanel && delName && delGo) {
		delReset();
		var _origOpenEt = window.tnOpenEditTournamentModal;
		window.tnOpenEditTournamentModal = function() { delReset(); return _origOpenEt.apply(this, arguments); };
		delOpen.addEventListener('click', function() {
			delPanel.hidden = false;
			delOpen.hidden = true;
			delOpen.setAttribute('aria-expanded', 'true');
			delName.placeholder = TnConfig.tournamentName || '';
			setTimeout(function() { delName.focus(); }, 0);
		});
		if (delCancel) delCancel.addEventListener('click', function() { delReset(); delOpen.focus(); });
		delName.addEventListener('input', function() {
			delGo.disabled = delNorm(delName.value) === '' || delNorm(delName.value) !== delNorm(TnConfig.tournamentName);
		});
		// Enter in the name box must not submit the edit form or delete by accident.
		delName.addEventListener('keydown', function(e) { if (e.key === 'Enter') e.preventDefault(); });
		delGo.addEventListener('click', function() {
			if (delGo.disabled || delNorm(delName.value) !== delNorm(TnConfig.tournamentName)) return;
			delGo.disabled = true;
			var fd = new FormData();
			fd.append('Confirm', TnConfig.tournamentId);
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/deletetournament', { method: 'POST', body: fd })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					if (d && d.status === 0) {
						tnShowFeedback('tn-edittournament-feedback', 'Tournament deleted.', true);
						var back = document.querySelector('.tn-breadcrumb a[href]:last-of-type');
						setTimeout(function() { window.location.href = back ? back.href : TnConfig.uir; }, 700);
					} else {
						delGo.disabled = false;
						tnShowFeedback('tn-edittournament-feedback', (d && d.error) ? d.error : 'The tournament was not deleted.', false);
					}
				})
				.catch(function() {
					delGo.disabled = false;
					tnShowFeedback('tn-edittournament-feedback', window.tnLostText('the tournament may or may not have been deleted', { reload: true }), false);
				});
		});
	}
})();
