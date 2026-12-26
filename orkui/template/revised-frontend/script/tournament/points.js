// Tournament page: Points brackets: scoring and rounds.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// =============================================
// Task 10 — Points-bracket Fixed-mode pip click + auto-save
// Delegated click handler for .tn-pip elements. POSTs to
// TournamentAjax/tournament/{tid}/savepointscore, then updates
// the Total column and standings ribbon live from the response.
// Exposes window.tnPointsPostSave and window.tnPointsRenderStandings
// for reuse by Task 11 (Open-mode) and Task 12 (Add Round).
// =============================================
(function(){
	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function(c){
			return ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;' })[c];
		});
	}

	function setCellStatus(cell, cls) {
		var s = cell.querySelector('.tn-points-status');
		if (!s) return;
		s.className = 'tn-points-status' + (cls ? ' ' + cls : '');
	}

	function renderStandings(bid, standings, cellEl) {
		// Scope to the active bracket viewer container; the per-bracket card
		// in tn-bracket-body also renders a (currently-hidden) grid with the
		// same data-bid, and updates must not land on that copy.
		var wrap = (cellEl && cellEl.closest('.tn-points-wrap'))
		        || document.querySelector('#tn-bv-container .tn-points-wrap[data-bid="' + bid + '"]')
		        || document.querySelector('.tn-points-wrap[data-bid="' + bid + '"]');
		if (!wrap) return;
		var ribbon = wrap.querySelector('.tn-points-ribbon');
		if (ribbon) {
			ribbon.innerHTML = window.tnPointsRibbonHtml(standings);
		}
		// Update each row's Total column
		standings.forEach(function(row){
			var tr = wrap.querySelector('tr[data-pid="' + row.ParticipantId + '"]');
			if (!tr) return;
			var tot = tr.querySelector('.tn-points-col-total');
			if (tot) tot.textContent = row.Total;
		});
	}

	// Leader ribbon: every placed row (a withdrawn fighter keeps the place earned), the top
	// five places, and every tie partner of the last place shown. Twin of the PHP card ribbon.
	window.tnPointsRibbonHtml = function(standings) {
		standings = standings || [];
		// Until a score is entered every row sits at 0.00: show the empty state, not a tie.
		var anyScored = standings.some(function(r) {
			return (r.RoundScores || []).some(function(v) { return v != null && v !== ''; });
		});
		var html = '', n = 0, lastPl = null;
		for (var k = 0; anyScored && k < standings.length; k++) {
			var row = standings[k];
			if (row.Placed === false || row.Place == null) continue;
			if (n >= 5 && row.Place !== lastPl) break;
			var wd = String(row.Status || '').toLowerCase() === 'withdrawn';
			html += '<span class="tn-points-rib-item"><strong>' + (row.Tied ? 'T-' : '') + escapeHtml(row.Place) + '</strong> '
				+ escapeHtml(row.Alias) + (wd ? ' <span class="tn-pstatus-pill tn-pstatus-pill-withdrawn">WD</span>' : '') + ' (' + escapeHtml(row.Total) + ')</span>';
			lastPl = row.Place;
			n++;
		}
		if (n) return html;
		// Every fighter disqualified: say No contest. A bracket in setup or not scored yet has
		// nobody placed either, but that is "No scores yet" (twin of the PHP card ribbon).
		var noContest = standings.length > 0 && !standings.some(function(r) {
			return String(r.Status || 'active').toLowerCase() !== 'disqualified';
		});
		return noContest
			? '<span class="tn-muted" style="font-size:13px"><strong>No contest.</strong> Every fighter is disqualified, so nobody is placed.</span>'
			: '<span class="tn-muted" style="font-size:13px">No scores yet.</span>';
	};
	// Cells whose save failed for lack of a connection: retried on "online" or by tapping Retry.
	var _unsaved = [];
	function clearUnsaved(cellEl) {
		cellEl.classList.remove('tn-points-unsaved');
		var r = cellEl.querySelector('.tn-points-retry');
		if (r) r.parentNode.removeChild(r);
		_unsaved = _unsaved.filter(function(u) { return u.cell !== cellEl; });
	}
	function markUnsaved(cellEl, bid, pid, round, value) {
		clearUnsaved(cellEl);
		cellEl.classList.add('tn-points-unsaved');
		setCellStatus(cellEl, 'tn-error');
		var st = cellEl.querySelector('.tn-points-status');
		if (st) st.setAttribute('data-tip', 'No reply from the server: this score may or may not have saved. Retrying is safe.');
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'tn-points-retry';
		btn.innerHTML = 'Unconfirmed <span>Retry</span>';
		btn.setAttribute('aria-label', 'Score not confirmed by the server. Retry');
		btn.onclick = function(ev) { ev.stopPropagation(); retryOne(cellEl, bid, pid, round, value); };
		cellEl.appendChild(btn);
		var entry = { cell: cellEl, bid: bid, pid: pid, round: round, value: value };
		_unsaved.push(entry);
		// Ask again by itself a few times: sending the same score again is safe (the server
		// accepts the value it already holds, and reports a conflict if another scorer changed it).
		var n = cellEl._tnTries = (cellEl._tnTries || 0) + 1;
		if (n <= 3) setTimeout(function() { if (_unsaved.indexOf(entry) >= 0 && cellEl.isConnected) retryOne(cellEl, bid, pid, round, value); }, n * 4000);
	}
	function retryOne(cellEl, bid, pid, round, value) {
		if (cellEl.dataset.tnSaving === '1') return;
		cellEl.dataset.tnSaving = '1';
		postSave(bid, pid, round, value, cellEl);
	}
	window.addEventListener('online', function() {
		_unsaved.slice().forEach(function(u) { if (u.cell.isConnected) retryOne(u.cell, u.bid, u.pid, u.round, u.value); });
	});
	// A short message under the cell (server refusals such as "Scores cannot be negative").
	function cellMsg(cellEl, text) {
		var m = cellEl.querySelector('.tn-points-msg');
		if (!text) { if (m) m.parentNode.removeChild(m); return; }
		if (!m) { m = document.createElement('div'); m.className = 'tn-points-msg'; m.setAttribute('role', 'alert'); cellEl.appendChild(m); }
		m.textContent = text;
		clearTimeout(m._tnT);
		m._tnT = setTimeout(function() { if (m.parentNode) m.parentNode.removeChild(m); }, 8000);
	}
	function showPips(cellEl, v) {
		cellEl.querySelectorAll('.tn-pip').forEach(function(s) {
			var on = v !== '' && v != null && parseFloat(s.dataset.val) === parseFloat(v);
			s.classList.toggle('tn-pip-selected', on);
			s.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
	}
	// Show a value as the cell's saved value (input, pips, read-only text).
	function setCellValue(cellEl, v) {
		v = (v === null || v === undefined) ? '' : String(v);
		cellEl.dataset.value = v;
		var inp = cellEl.querySelector('.tn-points-input');
		if (inp) inp.value = v;
		showPips(cellEl, v);
		var ro = cellEl.querySelector('.tn-points-readonly');
		if (ro) ro.textContent = v !== '' ? v : '-';
	}
	// Another device changed this cell while the scorer was typing (status 4 + conflict):
	// show theirs in the cell at once (= "Keep theirs") and offer to save ours over it.
	// Conflicts queue: two cells refused at once each get their own choice, one after the
	// other, so no typed score is dropped by a second dialog replacing the first.
	var _conflictQ = [], _conflictOpen = false;
	function showConflict(bid, pid, round, cellEl, j) {
		_conflictQ.push([bid, pid, round, cellEl, j]);
		// Show theirs in the cell at once (the choice below can put ours back).
		var c0 = j.conflict || {};
		setCellValue(cellEl, (c0.current === null || c0.current === undefined) ? '' : String(c0.current));
		setCellStatus(cellEl, '');
		if (!_conflictOpen) nextConflict();
	}
	function nextConflict() {
		var item = _conflictQ.shift();
		if (!item) { _conflictOpen = false; return; }
		_conflictOpen = true;
		openConflict.apply(null, item);
	}
	function openConflict(bid, pid, round, cellEl, j) {
		var c = j.conflict || {};
		var theirs = (c.current === null || c.current === undefined) ? '' : String(c.current);
		var yours = (c.yours === null || c.yours === undefined) ? null : String(c.yours);
		setCellValue(cellEl, theirs);
		setCellStatus(cellEl, '');
		var fmt = function(v) { return (v === null || v === '') ? 'empty' : v; };
		var _who = cellEl.closest ? cellEl.closest('tr') : null;
		var _whoN = _who ? (_who.getAttribute('data-alias') || (_who.querySelector('.tn-points-col-player') || {}).textContent || '') : '';
		var body = (_whoN ? '<p style="margin:0 0 6px"><strong>' + escapeHtml(String(_whoN).trim()) + ', round ' + escapeHtml(round) + '</strong>' + (_conflictQ.length ? ' (' + _conflictQ.length + ' more after this)' : '') + '</p>' : '')
			+ '<p style="margin:0 0 10px">' + escapeHtml(j.error || 'Another scorer changed this score.') + '</p>'
			+ '<div class="tn-points-conflict"><div><span>Theirs' + (c.scoredBy ? ' (' + escapeHtml(c.scoredBy) + ')' : '') + '</span><strong>' + escapeHtml(fmt(theirs)) + '</strong></div>'
			+ '<div><span>Yours</span><strong>' + escapeHtml(fmt(yours)) + '</strong></div></div>';
		var resend = function() {
			cellEl.dataset.tnSaving = '1';
			if (yours !== null) setCellValue(cellEl, yours);
			cellEl.dataset.value = theirs; // what the server now holds: our Previous
			postSave(bid, pid, round, yours, cellEl, theirs);
		};
		if (typeof tnConfirm === 'function') {
			tnConfirm({ title: 'Score changed on another device', body: body, cancelLabel: 'Keep theirs', confirmLabel: 'Save mine', safe: true, onConfirm: resend, onClose: nextConflict });
		} else {
			if (window.tnToast) window.tnToast(j.error || 'Another scorer changed this score.', 6000);
			nextConflict();
		}
	}
	function postSave(bid, pid, round, value, cellEl, previous) {
		setCellStatus(cellEl, 'tn-saving');
		cellMsg(cellEl, '');
		// The value this screen showed before the scorer changed it: a different stored
		// value means another device changed the cell meanwhile (conflict, status 4).
		if (previous === undefined) previous = cellEl.dataset.value || '';
		var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
		if (window.tnRegisterAction) window.tnRegisterAction(actionId);
		if (window.tnCollabNudge) window.tnCollabNudge();
		var fd = new FormData();
		fd.append('BracketId', bid);
		fd.append('ParticipantId', pid);
		fd.append('Round', round);
		if (value !== null && value !== undefined) fd.append('Points', value);
		fd.append('ActionId', actionId);
		fd.append('Previous', previous);

		var url = TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/savepointscore';
		fetch(url, { method:'POST', body:fd, credentials:'same-origin' })
			.then(function(r){ return r.json(); })
			.then(function(j){
				// #31: release the in-flight guard now that the request resolved.
				cellEl.dataset.tnSaving = ''; cellEl.style.pointerEvents = '';
				if (j.status !== 0 && j.conflict) { showConflict(bid, pid, round, cellEl, j); return; }
				if (j.status !== 0) { var _se = new Error(j.error || 'Save failed'); _se.tnServer = true; throw _se; }
				if (typeof j.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(j.seq);
				cellEl._tnTries = 0;
				var pts = (j.detail && j.detail.Cell) ? j.detail.Cell.Points : null;
				cellEl.dataset.value = (pts === null || pts === undefined) ? '' : pts;
				clearUnsaved(cellEl);
				// Show the stored value (e.g. "8,5" is stored as 8.50).
				var _inp = cellEl.querySelector('.tn-points-input');
				if (_inp && document.activeElement !== _inp) _inp.value = cellEl.dataset.value;
				setCellStatus(cellEl, 'tn-saved');
				setTimeout(function(){
					var s = cellEl.querySelector('.tn-points-status');
					if (s && s.classList.contains('tn-saved')) s.className = 'tn-points-status';
				}, 800);
				if (j.detail && j.detail.Standings) {
					renderStandings(bid, j.detail.Standings, cellEl);
					if (window.tnPointsRefreshGap) window.tnPointsRefreshGap(bid, j.detail.Standings, cellEl);
					// Keep the cached standings current so any later re-render of the
					// Run view (e.g. after Finalize) shows the saved scores.
					if (TnConfig.bracketData && TnConfig.bracketData[bid]) TnConfig.bracketData[bid].PointStandings = j.detail.Standings;
				}
				// Brackets-tab card grid/totals + standings; the hook is debounced, so a
				// run of pip clicks costs one page fetch.
				if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bid);
			})
			.catch(function(e){
				// #31: release the in-flight guard on failure too, so the cell stays usable.
				cellEl.dataset.tnSaving = ''; cellEl.style.pointerEvents = '';
				var offline = !(e && e.tnServer);
				if (!offline) {
					// The server refused the value: roll back to the last saved value and say why.
					var _saved = cellEl.dataset.value || '';
					showPips(cellEl, _saved);
					var _ri = cellEl.querySelector('.tn-points-input');
					if (_ri && document.activeElement !== _ri) _ri.value = _saved;
					setCellStatus(cellEl, 'tn-error');
					var s = cellEl.querySelector('.tn-points-status');
					if (s) s.setAttribute('data-tip', String(e.message || e));
					cellMsg(cellEl, String(e.message || e));
					if (window.tnToast) window.tnToast('Score not saved: ' + String(e.message || e), 5000);
					return;
				}
				// No connection: keep what was typed, mark the cell "Not saved" with a Retry, and
				// retry by itself when the connection comes back.
				markUnsaved(cellEl, bid, pid, round, value);
				console.log('[points] save failed', e);
			});
	}

	document.addEventListener('click', function(ev){
		var pip = ev.target.closest('.tn-pip:not(.tn-pip-preview)');
		if (!pip) return;
		var cell = pip.closest('.tn-points-cell');
		if (!cell) return;
		var wrap = cell.closest('.tn-points-wrap');
		if (!wrap) return;
		// Only fixed-mode cells have pips, but guard anyway
		if (wrap.dataset.mode !== 'fixed') return;
		// A finalized or setup (not yet generated) points bracket is read-only.
		var _pbd = TnConfig.bracketData && TnConfig.bracketData[wrap.dataset.bid];
		if (_pbd && _pbd.Bracket && (_pbd.Bracket.Status === 'finalized' || (_pbd.Bracket.Status || 'setup') === 'setup')) return;
		// #31: in-flight guard — ignore rapid re-clicks on a cell whose save is still
		// pending so responses can't resolve out of order and clobber a newer value.
		if (cell.dataset.tnSaving === '1') return;

		var bid    = wrap.dataset.bid;
		var pid    = cell.dataset.pid;
		var round  = cell.dataset.round;
		var clickedVal  = pip.dataset.val;
		var currentVal  = cell.dataset.value || '';
		var willClear   = (currentVal !== '' && parseFloat(currentVal) === parseFloat(clickedVal));

		// Optimistic UI: update selection immediately
		showPips(cell, willClear ? '' : clickedVal);

		// #31: mark the cell in-flight (cleared by postSave on resolve) and freeze
		// further pip clicks on it until the save completes.
		cell.dataset.tnSaving = '1';
		cell.style.pointerEvents = 'none';
		postSave(bid, pid, round, willClear ? null : clickedVal, cell);
	});

	// A peer saved a score while this reeve is typing in the grid: patch the other cells,
	// totals and ribbon in place instead of repainting (which would drop the focus and
	// the half-typed value). Returns false when the grid's shape changed (repaint needed).
	window.tnPointsPatch = function(bid) {
		var wrap = document.querySelector('#tn-bv-container .tn-points-wrap[data-bid="' + bid + '"]');
		var bd = TnConfig.bracketData[bid];
		if (!wrap || !bd || !bd.Bracket) return false;
		var rounds = parseInt(bd.Bracket.PointRounds, 10) || 0;
		if (String(rounds) !== String(wrap.dataset.rounds) || bd.Bracket.Status !== 'active') return false;
		var rows = bd.PointStandings || [];
		if (rows.length !== wrap.querySelectorAll('tbody tr[data-pid]').length) return false;
		var ae = document.activeElement, ok = true;
		rows.forEach(function(row) {
			var tr = wrap.querySelector('tr[data-pid="' + row.ParticipantId + '"]');
			if (!tr) { ok = false; return; }
			for (var r = 1; r <= rounds; r++) {
				var cell = tr.querySelector('td.tn-points-cell[data-round="' + r + '"]');
				if (!cell || (ae && cell.contains(ae)) || cell.dataset.tnSaving === '1' || cell.classList.contains('tn-points-unsaved')) continue;
				var v = row.RoundScores ? row.RoundScores[r - 1] : null;
				setCellValue(cell, v);
			}
		});
		if (!ok) return false;
		renderStandings(bid, rows, wrap.querySelector('td'));
		if (window.tnPointsRefreshGap) window.tnPointsRefreshGap(bid, rows, wrap.querySelector('td'));
		return true;
	};
	// Repaint the Run view without dropping a score that is still being saved or is waiting
	// for a retry: those live in the cell itself. Patch around them, else wait for them.
	window.tnPointsSafeRender = function(bid) {
		var box = document.querySelector('#tn-bv-container .tn-points-wrap[data-bid="' + bid + '"]');
		if (box && box.querySelector('[data-tn-saving="1"], .tn-points-unsaved')) {
			if (window.tnPointsPatch(bid)) return;
			clearTimeout(box._tnRepaint);
			box._tnRepaint = setTimeout(function() { if (box.isConnected) window.tnPointsSafeRender(bid); }, 400);
			return;
		}
		tnRenderBracketViz(bid);
	};
	// Expose helpers for Task 11 (open-mode input) and Task 12 (Add Round)
	window.tnPointsPostSave = postSave;
	window.tnPointsRenderStandings = renderStandings;
})();

// =============================================
// Task 11 -- Points-bracket Open-mode input + auto-save
// Commits the cell value on blur/Enter; validates non-negative decimal
// (<= 2 dp, <= 999.99); flashes red border + reverts on invalid input.
// Reuses window.tnPointsPostSave from Task 10.
// =============================================
(function(){
	function validateOpen(v) {
		if (v === '' || v === null) return { ok:true, value:null };
		// A minus sign or more than one separator ("-5", "1,234.5") goes to the server as
		// typed: it answers with the reason, shown under the cell (never saved as 5).
		var _t = String(v).trim();
		if (/^[-\u2212]/.test(_t) || (_t.match(/[.,]/g) || []).length > 1) return { ok:true, value:_t };
		// A separator alone ("." or ",") is not a score.
		if (!/\d/.test(_t)) return { ok:false, error:'Enter a number of 0 or more, like 12.5.' };
		// A comma is a decimal point too ("8,5" = 8.5); ".5" and "5." are fine.
		v = _t.replace(',', '.');
		if (/^\./.test(v)) v = '0' + v;
		if (/\.$/.test(v)) v = v.slice(0, -1);
		if (/^\d+\.\d{3,}$/.test(v)) return { ok:false, error:'Use at most 2 decimal places, like 12.25.' };
		if (!/^\d+(\.\d{1,2})?$/.test(v)) return { ok:false, error:'Enter a number of 0 or more, like 12.5.' };
		var f = parseFloat(v);
		if (f < 0 || f > 999.99) return { ok:false, error:'Scores go up to 999.99. Enter a smaller number.' };
		return { ok:true, value:f.toFixed(2) };
	}

	function commit(input) {
		var cell = input.closest('.tn-points-cell');
		if (!cell) return;
		var wrap = cell.closest('.tn-points-wrap');
		if (!wrap) return;
		var bid   = wrap.dataset.bid;
		var pid   = cell.dataset.pid;
		var round = cell.dataset.round;
		var raw   = (input.value || '').trim();
		var prev  = cell.dataset.value || '';

		var prevNum = (prev === '') ? null : parseFloat(prev);
		var rawNum  = (raw === '')  ? null : parseFloat(raw.replace(',', '.'));
		if (prevNum === rawNum) return;
		if (prevNum === null && rawNum === null) return;

		var v = validateOpen(raw);
		if (!v.ok) {
			input.classList.add('tn-points-err');
			input.value = prev;
			// #55: surface WHY it was rejected via the cell's status tooltip (the same
			// affordance postSave uses for save errors), not just a silent red flash.
			var st = cell.querySelector('.tn-points-status');
			if (st) {
				st.className = 'tn-points-status tn-error';
				st.setAttribute('data-tip', v.error || 'Invalid value');
				setTimeout(function(){ st.className = 'tn-points-status'; st.removeAttribute('data-tip'); }, 2500);
			}
			setTimeout(function(){ input.classList.remove('tn-points-err'); }, 800);
			// Say it under the cell and in a toast: "1.234" or "1000" is never silently undone.
			var m = cell.querySelector('.tn-points-msg');
			if (!m) { m = document.createElement('div'); m.className = 'tn-points-msg'; m.setAttribute('role', 'alert'); cell.appendChild(m); }
			m.textContent = (v.error || 'Invalid value') + ' "' + raw + '" was not saved.';
			clearTimeout(m._tnT);
			m._tnT = setTimeout(function() { if (m.parentNode) m.parentNode.removeChild(m); }, 8000);
			if (window.tnToast) window.tnToast('Score not saved: ' + (v.error || 'invalid value'), 5000);
			return;
		}
		input.classList.remove('tn-points-err');

		if (typeof window.tnPointsPostSave === 'function') {
			cell.dataset.tnSaving = '1';
			window.tnPointsPostSave(bid, pid, round, v.value, cell);
		} else {
			console.log('[points] tnPointsPostSave not available');
		}
	}

	document.addEventListener('blur', function(ev){
		var t = ev.target;
		if (t && t.classList && t.classList.contains('tn-points-input')) {
			commit(t);
		}
	}, true);

	document.addEventListener('keydown', function(ev){
		if (ev.key !== 'Enter') return;
		var t = ev.target;
		if (t && t.classList && t.classList.contains('tn-points-input')) {
			ev.preventDefault();
			t.blur();
		}
	});

	document.addEventListener('input', function(ev){
		var t = ev.target;
		if (!(t && t.classList && t.classList.contains('tn-points-input'))) return;
		// Digits, separators and a minus sign only. A minus or a second separator is kept
		// as typed so the save can say why it is refused ("-5" must never become 5).
		var cleaned = (t.value || '').replace(/[^\d.,\-\u2212]/g, '');
		if (cleaned !== t.value) t.value = cleaned;
	});
})();

// =============================================
// Task 12 — Points-bracket Add Round button
// POSTs addpointsround, then repaints the grid with the new round.
// =============================================
window.tnPointsAddRound = function(bid, srcBtn) {
	// On a phone, move to the round just added.
	var _wantRound = function(b, n) { if (window.tnPointsPickRound) window.tnPointsPickRound(b, n); };
	// Resolve the grid the '+' was clicked in (Run view or Brackets-tab card).
	var wrap = (srcBtn && srcBtn.closest && srcBtn.closest('.tn-points-wrap'))
	        || document.querySelector('#tn-bv-container .tn-points-wrap[data-bid="' + bid + '"]')
	        || document.querySelector('.tn-points-wrap[data-bid="' + bid + '"]');
	if (!wrap) return;
	var btn = srcBtn;
	if (btn) btn.disabled = true;

	var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
	if (window.tnRegisterAction) window.tnRegisterAction(actionId);
	if (window.tnCollabNudge) window.tnCollabNudge();
	var fd = new FormData();
	fd.append('BracketId', bid);
	fd.append('ActionId', actionId);
	var url = TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/addpointsround';

	fetch(url, { method:'POST', body:fd, credentials:'same-origin' })
		.then(function(r){ return r.json(); })
		.then(function(j){
			if (j.status !== 0) { var _re = new Error(j.error || 'Add round failed'); _re.tnServer = true; throw _re; }
			if (typeof j.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(j.seq);
			var newRound = (j.detail && j.detail.PointRounds) ? j.detail.PointRounds : null;
			if (!newRound) return;

			var _abd = TnConfig.bracketData[bid];
			if (_abd && _abd.Bracket) _abd.Bracket.PointRounds = newRound;
			_wantRound(bid, newRound);
			// Brackets-tab card grid gets the new round column too.
			if (window.tnAfterResultRecorded) window.tnAfterResultRecorded(bid);
			// Run view: repaint so the new round also offers "Remove" while it is empty.
			if (wrap.closest('#tn-bv-container')) window.tnPointsSafeRender(bid);
		})
		.catch(function(e){
			console.log('[points] add round failed', e);
			if (e && e.tnServer) window.tnToast('Could not add a round: ' + e.message);
			else window.tnLost('the round may or may not have been added', { bids: bid });
		})
		.finally(function(){
			if (btn) btn.disabled = false;
		});
};



// Take an empty last round off a Points bracket (server refuses if it has scores).
window.tnPointsRemoveRound = function(bid, srcBtn) {
	bid = parseInt(bid, 10) || 0;
	if (srcBtn) srcBtn.disabled = true;
	var fd = new FormData();
	fd.append('BracketId', bid);
	if (window.tnTagAction) window.tnTagAction(fd);
	if (window.tnCollabNudge) window.tnCollabNudge();
	fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/removepointsround', { method: 'POST', body: fd, credentials: 'same-origin' })
		.then(function(r) { return r.json(); })
		.then(function(j) {
			if (srcBtn) srcBtn.disabled = false;
			if (!j || j.status !== 0) { window.tnToast((j && j.error) || 'Could not remove the round.'); return; }
			if (typeof j.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(j.seq);
			var bd = TnConfig.bracketData[bid];
			if (bd && bd.Bracket && j.detail && j.detail.PointRounds) bd.Bracket.PointRounds = j.detail.PointRounds;
			window.tnBracketChanged(bid);
		})
		.catch(function() { if (srcBtn) srcBtn.disabled = false; window.tnLost('the round may or may not have been removed', { bids: bid }); });
};
// Finalize an active points bracket (no final match ever completes one). Uses the
// same completebracket endpoint as the elimination waive paths; the refresh then
// brings the Run view (read-only grid), the Brackets-tab card and stats in step.
window.tnFinalizePointsBracket = function(bid) {
	bid = parseInt(bid, 10) || 0;
	if (!bid || !(TnConfig.canManage || TnConfig.isOrganizerReeve)) return;
	// Name the empty scores before locking the grid.
	var _gap = window.tnPointsGaps ? window.tnPointsGaps(TnConfig.bracketData[bid]) : { empty: 0 };
	var _uns = _gap.unscored || [];
	tnConfirm({
		title: _gap.empty > 0 ? 'Finalize with empty scores?' : 'Finalize bracket?',
		body: (_gap.empty > 0 ? '<strong>' + _gap.empty + ' score' + (_gap.empty === 1 ? ' is' : 's are') + ' still empty' + (_gap.rounds ? ' in round ' + _gap.rounds : '') + '.</strong> ' : '')
			+ (_uns.length ? '<p class="tn-confirm-warn"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> ' + _uns.length + ' fighter' + (_uns.length === 1 ? ' has' : 's have') + ' no score and will be unplaced: ' + tnEsc(_uns.join(', ')) + '. Cancel to score them first.</p>' : '')
			+ 'Finalizing locks scoring and records the final standings. Disqualified fighters are not placed. You can reopen the bracket later to correct a score.',
		confirmLabel: _gap.empty > 0 ? 'Finalize anyway' : 'Finalize',
		danger: _gap.empty > 0,
		onConfirm: function() {
			var fd = new FormData();
			fd.append('BracketId', bid);
			if (window.tnTagAction) window.tnTagAction(fd);
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/completebracket', { method:'POST', body:fd, credentials:'same-origin' })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					if (d.status !== 0) { window.tnToast('Error: ' + (d.error || 'Could not finalize bracket.')); return; }
					window.tnToast('Bracket finalized.');
					if (typeof window.tnRefreshAndRender === 'function') window.tnRefreshAndRender(bid);
					else if (window.tnRefreshBracketCard) window.tnRefreshBracketCard(bid);
				})
				.catch(function() { window.tnLost('the bracket may or may not have been finalized', { bids: bid }); });
		}
	});
};
