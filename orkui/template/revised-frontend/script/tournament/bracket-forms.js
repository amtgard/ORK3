// Tournament page: Add and Edit Bracket, on the desktop form and as phone steps.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// Shared opener (de-duped): on mobile present the overlay as a bottom sheet
// via the foundation; otherwise fall through to the legacy centered modal.
// Used by every modal opener.
window.tnOpenAsSheet = function(overlayId, opts) {
	var el = document.getElementById(overlayId);
	if (window.TnMobile && TnMobile.sheet && TnMobile.viewMode && TnMobile.viewMode.isMobile && TnMobile.viewMode.isMobile()) {
		if (el) { _tnApplyDialogA11y(el); el._tnPrevFocus = document.activeElement; }   // sheet path bypasses tnOpenModal (#104)
		TnMobile.sheet.open(el, opts || {});
	} else {
		tnOpenModal(overlayId);
	}
};

// ---- Add Bracket Modal ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-addbracket-overlay';
	var ADD_URL = TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/addbracket';

	window.tnOpenAddBracketModal = function() {
		tnHideFeedback('tn-addbracket-feedback');
		var d = document.getElementById('tn-addbracket-duration'); if (d) d.value = 0;
		var mSel = document.getElementById('tn-addbracket-method');
		var dFld = document.getElementById('tn-addbracket-duration-field');
		if (dFld && mSel) dFld.style.display = (mSel.value === 'ironman') ? '' : 'none';
		var _riA = document.getElementById('tn-addbracket-rings'); if (_riA) _riA._tnTouched = false;
		if (window.tnSyncBracketForm) window.tnSyncBracketForm('tn-addbracket');
		// Mobile: present as a bottom sheet (swipe-down dismiss, sticky footer,
		// leak teardown via the foundation); desktop falls through to the legacy
		// centered overlay so behavior is byte-identical. The B1 wizard layers
		// its step UI on top after this returns (see the wizard module).
		tnOpenAsSheet(OVERLAY, {});
	};

	(function() {
		var mSel = document.getElementById('tn-addbracket-method');
		var dFld = document.getElementById('tn-addbracket-duration-field');
		function tnGateAddTeam(isIronman) {
			var seg = document.getElementById('tn-addbracket-participants'); if (!seg) return;
			var teamBtn = seg.querySelector('.tn-seg-btn[data-val="team"]'); if (!teamBtn) return;
			teamBtn.disabled = isIronman;
			teamBtn.style.opacity = isIronman ? '0.4' : '';
			teamBtn.style.cursor  = isIronman ? 'not-allowed' : '';
			if (isIronman && tnSegGet('tn-addbracket-participants') === 'team') tnSegSet('tn-addbracket-participants', 'individual');
		}
		function tnToggleAddDuration() {
			var isIronman = !!(mSel && mSel.value === 'ironman');
			if (dFld) dFld.style.display = isIronman ? '' : 'none';
			tnGateAddTeam(isIronman);
		}
		if (mSel) mSel.addEventListener('change', tnToggleAddDuration);
		tnToggleAddDuration();
	})();
	['tn-addbracket-close','tn-addbracket-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});

	var ov = document.getElementById(OVERLAY);
	if (ov) {
		ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });
	}

	var submitBtn = document.getElementById('tn-addbracket-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn   = this;
			var style = document.getElementById('tn-addbracket-style').value;
			var method = document.getElementById('tn-addbracket-method').value;
			if (!style || !method) { tnShowFeedback('tn-addbracket-feedback', 'Style and format are required.', false); return; }
			if (method === 'points' && window.tnAddBracketScaleError) {
				var _scaleErr = window.tnAddBracketScaleError();
				if (_scaleErr) { tnShowFeedback('tn-addbracket-feedback', _scaleErr, false); return; }
			}

			tnHideFeedback('tn-addbracket-feedback');   // clear a stale error before resubmitting
			btn.disabled = true;
			var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
			if (window.tnRegisterAction) window.tnRegisterAction(actionId);
			if (window.tnCollabNudge) window.tnCollabNudge();
			var fd = new FormData();
			fd.append('Style',        style);
			fd.append('Method',       method);
			fd.append('Participants', tnSegGet('tn-addbracket-participants') || 'individual');
			fd.append('Rings',        document.getElementById('tn-addbracket-rings').value || 1);
			fd.append('Seeding',      document.getElementById('tn-addbracket-seeding').value);
			fd.append('StyleNote',    document.getElementById('tn-addbracket-stylenote').value);
			fd.append('DurationMinutes', document.getElementById('tn-addbracket-duration').value || 0);
			fd.append('BestOf',       document.getElementById('tn-addbracket-bestof').value || 1);
			fd.append('ActionId',     actionId);
				if (window.tnAddBracketIsPoints && window.tnAddBracketIsPoints()) {
					window.tnAddBracketAppendPointsFields(fd);
				}

			fetch(ADD_URL, { method:'POST', body:fd })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					btn.disabled = false;
					if (d && d.status === 0) {
						tnShowFeedback('tn-addbracket-feedback', 'Bracket added!', true);
						var _newBid = (d && d.bracketId) ? d.bracketId : 0;
						setTimeout(function() { tnCloseModal(OVERLAY); sessionStorage.setItem('tnOpenTab','brackets'); if (_newBid) sessionStorage.setItem('tnScrollBracket', _newBid); window.location.reload(); }, 800);
					} else {
						tnShowFeedback('tn-addbracket-feedback', (d && d.error) ? d.error : 'Failed to add bracket.', false);
					}
				})
				.catch(function() { btn.disabled = false; tnShowFeedback('tn-addbracket-feedback', window.tnLostText('the bracket may or may not have been added', { reload: true }), false); window.tnResync({ reload: true }); });
		});
	}
// ---- Points Bracket Config (visibility + pip preview + form hooks) ----
(function(){
	if (!TnConfig.canManage) return;
	function tnPtsById(id) { return document.getElementById(id); }
	function tnPtsModeRadio() {
		var r = document.querySelector('input[name="tn-addbracket-point-mode"]:checked');
		return r ? r.value : 'fixed';
	}
	function tnSyncPointsVisibility() {
		var sel = tnPtsById('tn-addbracket-method');
		if (!sel) return;
		var isPoints = (sel.value === 'points');
		var cfg   = tnPtsById('tn-addbracket-points-config');
		var scale = tnPtsById('tn-addbracket-point-scale-row');
		if (cfg)   cfg.style.display   = isPoints ? '' : 'none';
		if (scale) scale.style.display = (isPoints && tnPtsModeRadio() === 'fixed') ? '' : 'none';
		// Swiss reuses the "rings" field as the ROUND count — relabel to match.
		var rlab = document.querySelector('label[for="tn-addbracket-rings"]');
		if (window.tnSyncBracketForm) window.tnSyncBracketForm('tn-addbracket'); else if (rlab) rlab.textContent = (sel.value === 'swiss') ? 'Swiss rounds' : 'Rings (concurrent)';
	}
	function tnRenderScalePreview() {
		var prev = tnPtsById('tn-addbracket-point-scale-preview');
		var err  = tnPtsById('tn-addbracket-point-scale-err');
		var inp  = tnPtsById('tn-addbracket-point-scale');
		if (!prev || !inp) return true;
		prev.innerHTML = '';
		if (err) err.style.display = 'none';
		var raw = (inp.value || '').trim();
		if (!raw) return true;
		var parts = raw.split(',').map(function(s){ return s.trim(); });
		var seen = {};
		for (var i = 0; i < parts.length; i++) {
			var v = parts[i];
			if (!/^\d+(\.\d{1,2})?$/.test(v) || +v < 0 || +v > 999.99) {
				if (err) { err.textContent = 'Invalid value: "' + v + '"'; err.style.display = ''; }
				return false;
			}
			var k = (+v).toFixed(2);
			if (seen[k]) {
				if (err) { err.textContent = 'Duplicate value: "' + v + '"'; err.style.display = ''; }
				return false;
			}
			seen[k] = true;
		}
		if (parts.length < 1 || parts.length > 16) {
			if (err) { err.textContent = 'Must have 1-16 values'; err.style.display = ''; }
			return false;
		}
		parts.forEach(function(v){
			var s = document.createElement('span');
			s.className = 'tn-pip tn-pip-preview';
			s.textContent = v;
			prev.appendChild(s);
		});
		return true;
	}

	// Bind via DOMContentLoaded — the modal HTML is present at page load, just hidden.
	// (getElementById is safe inside event handlers, not as IIFE-load guards.)
	document.addEventListener('DOMContentLoaded', function(){
		var sel = tnPtsById('tn-addbracket-method');
		if (!sel) return;
		sel.addEventListener('change', tnSyncPointsVisibility);
		document.querySelectorAll('input[name="tn-addbracket-point-mode"]').forEach(function(r){
			r.addEventListener('change', tnSyncPointsVisibility);
		});
		var scale = tnPtsById('tn-addbracket-point-scale');
		// A now-valid scale also clears the stale submit error in the modal feedback.
		if (scale) scale.addEventListener('input', function(){ if (tnRenderScalePreview()) tnHideFeedback('tn-addbracket-feedback'); });
		tnSyncPointsVisibility();
		tnRenderScalePreview();
	});

	// Expose for form-submit augmentation (used inside the addbracket submit listener)
	window.tnAddBracketIsPoints = function(){
		var sel = tnPtsById('tn-addbracket-method');
		return sel && sel.value === 'points';
	};
	// Returns '' when the point scale is valid (or not in play), else the error text.
	window.tnAddBracketScaleError = function(){
		if (tnPtsModeRadio() !== 'fixed' || tnRenderScalePreview()) return '';
		var err = tnPtsById('tn-addbracket-point-scale-err');
		return (err && err.textContent) || 'Invalid point scale.';
	};
	window.tnAddBracketAppendPointsFields = function(fd){
		fd.append('PointRounds', (tnPtsById('tn-addbracket-point-rounds') || {}).value || '0');
		var mode = (document.querySelector('input[name="tn-addbracket-point-mode"]:checked') || {}).value || 'fixed';
		fd.append('PointMode', mode);
		if (mode === 'fixed') {
			fd.append('PointScale', (tnPtsById('tn-addbracket-point-scale') || {}).value || '');
		}
	};
})();

})();

// ---- Edit Bracket Modal ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY  = 'tn-editbracket-overlay';
	var EDIT_URL = TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/updatebracket';

	window.tnOpenEditBracketModal = function(bracketId, data) {
		tnHideFeedback('tn-editbracket-feedback');
		document.getElementById('tn-editbracket-bid').value = bracketId;
		document.getElementById('tn-editbracket-style').value        = data.style        || '';
		document.getElementById('tn-editbracket-method').value       = data.method       || 'single';
		tnSegSet('tn-editbracket-participants', data.participants || 'individual');
		document.getElementById('tn-editbracket-rings').value         = data.rings        || 1;
		// Retired seedings (Performance Score) are offered only to a bracket already set to one.
		document.querySelectorAll('#tn-editbracket-seeding option[data-tn-legacy]').forEach(function(o) {
			var cur = o.value === (data.seeding || '');
			o.hidden = !cur; o.disabled = !cur;
		});
		document.getElementById('tn-editbracket-seeding').value       = data.seeding      || 'random';
		document.getElementById('tn-editbracket-stylenote').value     = data.styleNote    || '';
		var _ebo = document.getElementById('tn-editbracket-bestof');
		if (_ebo) _ebo.value = String(data.bestOf || 1);
		var _edur = document.getElementById('tn-editbracket-duration');
		var _edFld = document.getElementById('tn-editbracket-duration-field');
		if (_edur) _edur.value = data.durationMinutes || 0;
		if (_edFld) _edFld.style.display = (data.method === 'ironman') ? '' : 'none';
		// First-round mode (play-in vs byes): offer only when byes would dominate.
		(function(){
			var fld = document.getElementById('tn-editbracket-firstround-field');
			var seg = document.getElementById('tn-editbracket-firstround');
			var hint = document.getElementById('tn-editbracket-firstround-hint');
			if (!fld || !seg) return;
			var bd = (TnConfig.bracketData || {})[bracketId];
			var n = (bd && bd.Participants) ? bd.Participants.length : 0;
			if (!tnShouldOfferPlayIn(data.method, n)) {
				Array.prototype.forEach.call(seg.querySelectorAll('.tn-seg-btn'), function(x){ x.classList.remove('tn-seg-active'); });
				fld.style.display = 'none'; return;
			}
			fld.style.display = '';
			var P = 1; while (P < n) P *= 2;
			var byes = P - n;
			if (hint) hint.textContent = 'This bracket would otherwise show ' + byes + ' byes in round 1.';
			var saved = (bd && bd.Bracket && bd.Bracket.FirstRoundMode) ? bd.Bracket.FirstRoundMode : 'play-in';
			Array.prototype.forEach.call(seg.querySelectorAll('.tn-seg-btn'), function(b){
				b.classList.toggle('tn-seg-active', b.getAttribute('data-val') === saved);
			});
		})();
		// Trigger change so the ironman/team gate re-evaluates for the loaded data.
		var _emSel = document.getElementById('tn-editbracket-method');
		if (_emSel) _emSel.dispatchEvent(new Event('change'));
		// Populate Points fields and sync visibility for existing Points brackets
		(function(){
			var pr = document.getElementById('tn-editbracket-point-rounds');
			var ps = document.getElementById('tn-editbracket-point-scale');
			var pm = document.querySelectorAll('input[name="tn-editbracket-point-mode"]');
			if (pr) pr.value = data.pointRounds || 3;
			if (ps) ps.value = data.pointScale  || '5,3,1,0';
			var modeVal = data.pointMode || 'fixed';
			pm.forEach(function(r){ r.checked = (r.value === modeVal); });
			if (window.tnSyncEditPointsVisibility) tnSyncEditPointsVisibility();
			if (window.tnRenderEditScalePreview) tnRenderEditScalePreview();
			// Locked fields: a finished bracket keeps its rounds and scoring (reopen it to
			// change them); once anyone has a score, the scoring mode and scale are fixed.
			var _pbd = (TnConfig.bracketData || {})[bracketId] || {};
			var _pst = (_pbd.Bracket && _pbd.Bracket.Status) || 'setup';
			var _pScored = (_pbd.PointStandings || []).some(function(rw) { return (rw.RoundScores || []).some(function(v) { return v != null && v !== ''; }); });
			var _pFinal = (_pst === 'finalized' || _pst === 'complete');
			var _lockScoring = data.method === 'points' && (_pFinal || _pScored);
			if (pr) pr.disabled = data.method === 'points' && _pFinal;
			pm.forEach(function(r){ r.disabled = _lockScoring; });
			if (ps) ps.disabled = _lockScoring;
			var _lockNote = document.getElementById('tn-editbracket-points-lock');
			if (_lockNote) {
				_lockNote.hidden = !_lockScoring;
				_lockNote.innerHTML = '<i class="fas fa-lock" aria-hidden="true"></i> ' + (_pFinal
					? 'Scoring is finalized, so rounds and scoring are locked. Reopen the bracket (More &gt; Reopen bracket) to change them.'
					: 'Scoring has started, so the scoring mode and scale are locked. Clear every score to change them. Rounds can still be added, or removed while empty.');
			}
			})();
		var _riE = document.getElementById('tn-editbracket-rings'); if (_riE) _riE._tnTouched = false;
		// Format/seeding descriptions and the Rings/Best Of fields follow the method.
		if (window.tnSyncBracketForm) window.tnSyncBracketForm('tn-editbracket');
		// Once the draw is made, the format, fighters/teams, seeding and Swiss rounds are
		// fixed (the server refuses a change): lock them and say how to change them. A
		// running ironman can still open or close rings.
		(function(){
			var _dbd = (TnConfig.bracketData || {})[bracketId] || {};
			var _dst = (_dbd.Bracket && _dbd.Bracket.Status) || 'setup';
			var locked = !(_dst === 'setup' || _dst === '');
			var mEl = document.getElementById('tn-editbracket-method'), sEl = document.getElementById('tn-editbracket-seeding');
			var ov = document.getElementById(OVERLAY);
			if (ov) {
				ov.setAttribute('data-draw-locked', locked ? '1' : '');
				// As the form shows them (a stored value the form has no option for reads as shown).
				ov._tnDrawOrig = { method: mEl ? mEl.value : (data.method || ''), participants: tnSegGet('tn-editbracket-participants') || 'individual',
					seeding: sEl ? sEl.value : (data.seeding || ''), rings: parseInt(data.rings, 10) || 1 };
			}
			if (mEl) mEl.disabled = locked;
			if (sEl) sEl.disabled = locked;
			document.querySelectorAll('#tn-editbracket-participants .tn-seg-btn').forEach(function(b){
				b.disabled = locked || (b.getAttribute('data-val') === 'team' && data.method === 'ironman');
			});
			var ri = document.getElementById('tn-editbracket-rings');
			if (ri && locked && data.method !== 'ironman') ri.disabled = true;
			var note = document.getElementById('tn-editbracket-draw-lock');
			if (note) {
				note.hidden = !locked;
				note.innerHTML = '<i class="fas fa-lock" aria-hidden="true"></i> The draw is made, so the format, fighters or teams, seeding'
					+ (data.method === 'swiss' ? ' and number of rounds are' : ' are') + ' locked. To use other settings, copy the bracket (Copy bracket in its More menu, Duplicate bracket on a phone: a new bracket in setup with the same fighters, no results), change the copy, then delete this one.'
					+ (data.method === 'swiss' ? ' To stop early, use More &gt; End after this round.' : '');
			}
		})();
		// Mobile: present as a bottom sheet (foundation handles dismiss/teardown);
		// desktop falls through to the legacy centered overlay unchanged. The B1
		// wizard layers its step UI on top after this returns.
		tnOpenAsSheet(OVERLAY, {});
	};

	(function() {
		var mSel = document.getElementById('tn-editbracket-method');
		var dFld = document.getElementById('tn-editbracket-duration-field');
		function tnGateEditTeam(isIronman) {
			var seg = document.getElementById('tn-editbracket-participants'); if (!seg) return;
			var teamBtn = seg.querySelector('.tn-seg-btn[data-val="team"]'); if (!teamBtn) return;
			teamBtn.disabled = isIronman;
			teamBtn.style.opacity = isIronman ? '0.4' : '';
			teamBtn.style.cursor  = isIronman ? 'not-allowed' : '';
			if (isIronman && tnSegGet('tn-editbracket-participants') === 'team') tnSegSet('tn-editbracket-participants', 'individual');
		}
		if (mSel) mSel.addEventListener('change', function() {
			var isIronman = (mSel.value === 'ironman');
			if (dFld) dFld.style.display = isIronman ? '' : 'none';
			tnGateEditTeam(isIronman);
		});
	})();
	['tn-editbracket-close', 'tn-editbracket-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});

	var ov = document.getElementById(OVERLAY);
	if (ov) {
		ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });
	}

	(function(){
		var seg = document.getElementById('tn-editbracket-firstround');
		if (!seg) return;
		seg.addEventListener('click', function(e){
			var b = e.target.closest('.tn-seg-btn'); if (!b) return;
			Array.prototype.forEach.call(seg.querySelectorAll('.tn-seg-btn'), function(x){ x.classList.remove('tn-seg-active'); });
			b.classList.add('tn-seg-active');
		});
	})();
	var submitBtn = document.getElementById('tn-editbracket-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn    = this;
			var style  = document.getElementById('tn-editbracket-style').value;
			var method = document.getElementById('tn-editbracket-method').value;
			if (!style || !method) { tnShowFeedback('tn-editbracket-feedback', 'Style and format are required.', false); return; }
			if (method === 'points' && window.tnEditBracketScaleError) {
				var _scaleErr = window.tnEditBracketScaleError();
				if (_scaleErr) { tnShowFeedback('tn-editbracket-feedback', _scaleErr, false); return; }
			}

			// A made draw locks these (shown disabled; the phone wizard can still pick them):
			// a change is refused here with the way forward, and they are left out of the save.
			var _ovE = document.getElementById(OVERLAY);
			var _drawLocked = !!(_ovE && _ovE.getAttribute('data-draw-locked') === '1');
			if (_drawLocked && _ovE._tnDrawOrig) {
				var _o = _ovE._tnDrawOrig, _chg = [];
				if (method !== _o.method) _chg.push('format');
				if ((tnSegGet('tn-editbracket-participants') || 'individual') !== _o.participants) _chg.push('fighters or teams');
				if (document.getElementById('tn-editbracket-seeding').value !== _o.seeding) _chg.push('seeding');
				if (method === 'swiss' && Math.max(1, parseInt(document.getElementById('tn-editbracket-rings').value, 10) || 1) !== Math.max(1, _o.rings)) _chg.push('number of rounds');
				if (_chg.length) {
					tnShowFeedback('tn-editbracket-feedback', 'The draw is made, so the ' + _chg.join(', ') + ' cannot change. To use other settings, copy the bracket (Copy bracket in its More menu, Duplicate bracket on a phone: a new bracket in setup with the same fighters, no results), change the copy, then delete this one.' + (_chg.indexOf('number of rounds') >= 0 ? ' To stop early, use More > End after this round.' : ''), false);
					return;
				}
			}
			tnHideFeedback('tn-editbracket-feedback');   // clear a stale error before resubmitting
			btn.disabled = true;
			var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
			if (window.tnRegisterAction) window.tnRegisterAction(actionId);
			if (window.tnCollabNudge) window.tnCollabNudge();
			var fd = new FormData();
			fd.append('BracketId',    document.getElementById('tn-editbracket-bid').value);
			fd.append('Style',        style);
			fd.append('Method',       method);
			if (!_drawLocked) {
				fd.append('Participants', tnSegGet('tn-editbracket-participants') || 'individual');
				fd.append('Seeding',      document.getElementById('tn-editbracket-seeding').value);
			}
			if (!_drawLocked || method === 'ironman') fd.append('Rings', document.getElementById('tn-editbracket-rings').value || 1);
			fd.append('StyleNote',    document.getElementById('tn-editbracket-stylenote').value);
			fd.append('DurationMinutes', document.getElementById('tn-editbracket-duration').value || 0);
			fd.append('BestOf',       document.getElementById('tn-editbracket-bestof').value || 1);
			fd.append('ActionId',     actionId);
				if (window.tnEditBracketIsPoints && window.tnEditBracketIsPoints()) {
					window.tnEditBracketAppendPointsFields(fd);
				}
			// Only send FirstRoundMode when the control was actually offered (a segment
			// is active); otherwise omit it so the server preserves the existing value.
			var _fr = document.querySelector('#tn-editbracket-firstround .tn-seg-btn.tn-seg-active');
			if (_fr) fd.append('FirstRoundMode', _fr.getAttribute('data-val'));

			fetch(EDIT_URL, { method:'POST', body:fd })
				.then(function(r) { return r.json(); })
				.then(function(d) {
					btn.disabled = false;
					if (d && d.status === 0) {
						tnShowFeedback('tn-editbracket-feedback', 'Bracket updated!', true);
						setTimeout(function() { tnCloseModal(OVERLAY); sessionStorage.setItem('tnOpenTab','brackets'); window.location.reload(); }, 800);
					} else {
						tnShowFeedback('tn-editbracket-feedback', (d && d.error) ? d.error : 'Failed to update bracket.', false);
					}
				})
				.catch(function() { btn.disabled = false; tnShowFeedback('tn-editbracket-feedback', window.tnLostText('the changes may or may not have saved', { reload: true }), false); window.tnResync({ reload: true }); });
		});
	}
// ---- Points Bracket Config — Edit Modal ----
(function(){
	if (!TnConfig.canManage) return;
	function tnEPtsById(id) { return document.getElementById(id); }
	function tnEPtsModeRadio() {
		var r = document.querySelector('input[name="tn-editbracket-point-mode"]:checked');
		return r ? r.value : 'fixed';
	}
	function tnSyncEditPointsVisibility() {
		var sel = tnEPtsById('tn-editbracket-method');
		if (!sel) return;
		var isPoints = (sel.value === 'points');
		var cfg   = tnEPtsById('tn-editbracket-points-config');
		var scale = tnEPtsById('tn-editbracket-point-scale-row');
		if (cfg)   cfg.style.display   = isPoints ? '' : 'none';
		if (scale) scale.style.display = (isPoints && tnEPtsModeRadio() === 'fixed') ? '' : 'none';
		// Swiss reuses the "rings" field as the ROUND count — relabel to match.
		var rlab = document.querySelector('label[for="tn-editbracket-rings"]');
		if (window.tnSyncBracketForm) window.tnSyncBracketForm('tn-editbracket'); else if (rlab) rlab.textContent = (sel.value === 'swiss') ? 'Swiss rounds' : 'Rings (concurrent)';
	}
	function tnRenderEditScalePreview() {
		var prev = tnEPtsById('tn-editbracket-point-scale-preview');
		var err  = tnEPtsById('tn-editbracket-point-scale-err');
		var inp  = tnEPtsById('tn-editbracket-point-scale');
		if (!prev || !inp) return true;
		prev.innerHTML = '';
		if (err) err.style.display = 'none';
		var raw = (inp.value || '').trim();
		if (!raw) return true;
		var parts = raw.split(',').map(function(s){ return s.trim(); });
		var seen = {};
		for (var i = 0; i < parts.length; i++) {
			var v = parts[i];
			if (!/^\d+(\.\d{1,2})?$/.test(v) || +v < 0 || +v > 999.99) {
				if (err) { err.textContent = 'Invalid value: "' + v + '"'; err.style.display = ''; }
				return false;
			}
			var k = (+v).toFixed(2);
			if (seen[k]) {
				if (err) { err.textContent = 'Duplicate value: "' + v + '"'; err.style.display = ''; }
				return false;
			}
			seen[k] = true;
		}
		if (parts.length < 1 || parts.length > 16) {
			if (err) { err.textContent = 'Must have 1-16 values'; err.style.display = ''; }
			return false;
		}
		parts.forEach(function(v){
			var s = document.createElement('span');
			s.className = 'tn-pip tn-pip-preview';
			s.textContent = v;
			prev.appendChild(s);
		});
		return true;
	}

	document.addEventListener('DOMContentLoaded', function(){
		var sel = tnEPtsById('tn-editbracket-method');
		if (!sel) return;
		sel.addEventListener('change', tnSyncEditPointsVisibility);
		document.querySelectorAll('input[name="tn-editbracket-point-mode"]').forEach(function(r){
			r.addEventListener('change', tnSyncEditPointsVisibility);
		});
		var scale = tnEPtsById('tn-editbracket-point-scale');
		// A now-valid scale also clears the stale submit error in the modal feedback.
		if (scale) scale.addEventListener('input', function(){ if (tnRenderEditScalePreview()) tnHideFeedback('tn-editbracket-feedback'); });
	});

	window.tnEditBracketIsPoints = function(){
		var sel = tnEPtsById('tn-editbracket-method');
		return sel && sel.value === 'points';
	};
	// Returns '' when the point scale is valid (or not in play), else the error text.
	window.tnEditBracketScaleError = function(){
		if (tnEPtsModeRadio() !== 'fixed' || tnRenderEditScalePreview()) return '';
		var err = tnEPtsById('tn-editbracket-point-scale-err');
		return (err && err.textContent) || 'Invalid point scale.';
	};
	window.tnEditBracketAppendPointsFields = function(fd){
		fd.append('PointRounds', (tnEPtsById('tn-editbracket-point-rounds') || {}).value || '0');
		var mode = (document.querySelector('input[name="tn-editbracket-point-mode"]:checked') || {}).value || 'fixed';
		fd.append('PointMode', mode);
		if (mode === 'fixed') {
			fd.append('PointScale', (tnEPtsById('tn-editbracket-point-scale') || {}).value || '');
		}
	};
	// Also sync when tnOpenEditBracketModal populates the form
	window.tnSyncEditPointsVisibility = tnSyncEditPointsVisibility;
	window.tnRenderEditScalePreview = tnRenderEditScalePreview;
})();

})();

// =============================================================
// B1 — Bracket generation step-wizard (mobile only).
// A presentation layer over the EXISTING Add/Edit Bracket overlays.
// It does NOT introduce a new submit path or endpoint: every wizard
// control reads/writes the SAME hidden inputs the desktop modal uses
// (#tn-{add,edit}bracket-style / -method / -participants / -rings /
// -seeding / -bestof / -duration / -stylenote), and the final
// "Generate" button clicks the EXISTING submit button
// (#tn-addbracket-submit / #tn-editbracket-submit), so the existing
// click handlers (addbracket / updatebracket fetch) run UNCHANGED.
//
// On desktop, and whenever .tn-mobile is not active, the wizard never
// engages — tnOpenAddBracketModal / tnOpenEditBracketModal fall through
// to their original behavior (all fields shown at once). Guarded on
// TnConfig.canManage + the runtime mobile check, never on element
// presence (the overlays are server-rendered, so this file's load
// order is irrelevant).
// =============================================================
(function() {
	if (!window.TnConfig || !TnConfig.canManage) return;

	function isMobileNow() { return !!(window.TnMobile && TnMobile.isMobile()); }

	// Disable/re-enable the Team wizard button and hidden input when ironman is active.
	function tnWizGateParticipants(ctrl, prefix, isIronman) {
		var panel = ctrl.stepEls.participants;
		if (!panel) return;
		var teamBtn = panel.querySelector('.tn-wiz-opt[data-val="team"]');
		if (teamBtn) {
			teamBtn.disabled = isIronman;
			teamBtn.classList.toggle('tn-wiz-opt--disabled', isIronman);
			if (isIronman && teamBtn.classList.contains('tn-wiz-opt--sel')) {
				teamBtn.classList.remove('tn-wiz-opt--sel');
				var indiBtn = panel.querySelector('.tn-wiz-opt[data-val="individual"]');
				if (indiBtn) indiBtn.classList.add('tn-wiz-opt--sel');
				var inp = document.getElementById(prefix + '-participants');
				if (inp) inp.value = 'individual';
			}
		}
	}

	// Per-overlay field id prefix ("tn-addbracket" | "tn-editbracket").
	function fld(prefix, name) { return document.getElementById(prefix + '-' + name); }

	// Option metadata (label + one-line helper) for the radio-row steps.
	var STYLE_OPTS = [
		['Single Sword','Single Sword'], ['Florentine','Florentine'],
		['Sword and Shield','Sword & Shield'], ['Great Weapon','Great Weapon'],
		['Missile','Missile'], ['Jugging','Jugging'], ['Battlegame','Battlegame'],
		['Quest','Quest'], ['Open Weapons','Open Weapons'], ['Other','Other']
	];
	var METHOD_OPTS = [
		['single','Single Elimination','One loss and you are out'],
		['double','Double Elimination','Two losses to be eliminated'],
		['swiss','Swiss','Fixed rounds, paired by record'],
		['round-robin','Round Robin','Everyone fights everyone'],
		['ironman','Ironman','Winner stays on; most wins takes it'],
		['points','Points','Score per round, totals win']
	];
	var PARTICIPANT_OPTS = [
		['individual','Individual','One fighter per slot'],
		['team','Team','Teams compete as a unit']
	];
	var SEEDING_OPTS = [
		['random','Random','Shuffle the field'],
		['manual','Manual','Arrange every seed by hand'],
		['warrior','Orders of the Warrior','Seed by Warrior rank'],
		['random-manual','Random + Manual Adjust','Shuffled, unless you drag an order'],
		// No longer offered (no performance ratings exist): shown only for a bracket already set to it.
		['glicko2','Entry order (was Performance Score)','In the order fighters were added', true],
		['glicko2-manual','Entry order + Manual Adjust','Added order, then drag', true]
	];
	var BESTOF_OPTS = [
		['1','Single bout'], ['3','Best of 3'], ['5','Best of 5'],
		['7','Best of 7'], ['9','Best of 9']
	];
	var DURATION_CHIPS = [5,10,15,20,30];

	function methodLabel(v) { for (var i=0;i<METHOD_OPTS.length;i++) if (METHOD_OPTS[i][0]===v) return METHOD_OPTS[i][1]; return v; }
	function styleLabel(v) { for (var i=0;i<STYLE_OPTS.length;i++) if (STYLE_OPTS[i][0]===v) return STYLE_OPTS[i][1]; return v; }
	function seedingLabel(v) { for (var i=0;i<SEEDING_OPTS.length;i++) if (SEEDING_OPTS[i][0]===v) return SEEDING_OPTS[i][1]; return v; }
	function durationLabel(min) { min = parseInt(min,10)||0; return min <= 0 ? 'Unlimited' : (min + ' min'); }
	function bestOfLabel(v) { v = parseInt(v,10)||1; return v <= 1 ? 'Single bout' : ('Best of ' + v); }

	// Build the wizard DOM for one overlay (lazily, once). Stores controllers
	// on the overlay element so re-opens reuse the same nodes (and the same
	// hidden-input writes).
	function buildWizard(prefix, overlayId, submitBtnId) {
		var overlay = document.getElementById(overlayId);
		if (!overlay || overlay._tnWiz) return overlay && overlay._tnWiz;
		var body = overlay.querySelector('.tn-modal-body');
		if (!body) return null;

		var root = document.createElement('div');
		root.className = 'tn-bracket-wizard';

		// Progress header.
		var progress = document.createElement('div');
		progress.className = 'tn-wiz-progress';
		var count = document.createElement('div'); count.className = 'tn-wiz-count';
		var dots = document.createElement('div'); dots.className = 'tn-wiz-dots';
		progress.appendChild(count); progress.appendChild(dots);
		root.appendChild(progress);

		var stepsWrap = document.createElement('div');
		root.appendChild(stepsWrap);
		body.appendChild(root);

		// Footer (injected once, sibling of the legacy .tn-modal-footer which is
		// CSS-hidden while the wizard is active).
		var footer = document.createElement('div');
		footer.className = 'tn-wiz-footer';
		var backBtn = document.createElement('button');
		backBtn.type = 'button'; backBtn.className = 'tn-btn tn-btn-ghost tn-wiz-back'; backBtn.textContent = 'Back';
		var nextBtn = document.createElement('button');
		nextBtn.type = 'button'; nextBtn.className = 'tn-btn tn-btn-primary tn-wiz-next';
		footer.appendChild(backBtn); footer.appendChild(nextBtn);
		var modalBox = overlay.querySelector('.tn-modal-box');
		modalBox.appendChild(footer);

		var ctrl = {
			overlay: overlay, prefix: prefix, submitBtnId: submitBtnId,
			root: root, count: count, dots: dots, stepsWrap: stepsWrap,
			footer: footer, backBtn: backBtn, nextBtn: nextBtn,
			steps: [], stepEls: {}, idx: 0
		};

		// ---- Step builders. Each returns a panel element and wires its
		//      controls to write the EXISTING hidden inputs. ----
		function radioStep(key, title, hint, opts, inputName, withSub) {
			var panel = document.createElement('div');
			panel.className = 'tn-wiz-step';
			var h = document.createElement('div'); h.className = 'tn-wiz-step-title'; h.textContent = title;
			panel.appendChild(h);
			if (hint) { var ht = document.createElement('p'); ht.className = 'tn-wiz-step-hint'; ht.textContent = hint; panel.appendChild(ht); }
			var list = document.createElement('div'); list.className = 'tn-wiz-opts';
			var input = fld(prefix, inputName);
			opts.forEach(function(o) {
				var btn = document.createElement('button');
				btn.type = 'button'; btn.className = 'tn-wiz-opt'; btn.setAttribute('data-val', o[0]);
				// A retired option (o[3]) shows only while it is the current value.
				if (o[3]) { btn.hidden = true; btn.setAttribute('data-tn-legacy', '1'); }
				var main = document.createElement('span'); main.className = 'tn-wiz-opt-main';
				var lbl = document.createElement('span'); lbl.className = 'tn-wiz-opt-label'; lbl.textContent = o[1];
				main.appendChild(lbl);
				if (withSub && o[2]) { var sub = document.createElement('span'); sub.className = 'tn-wiz-opt-sub'; sub.textContent = o[2]; main.appendChild(sub); }
				var radio = document.createElement('span'); radio.className = 'tn-wiz-opt-radio';
				btn.appendChild(main); btn.appendChild(radio);
				btn.addEventListener('click', function() {
					if (input) input.value = o[0];
					list.querySelectorAll('.tn-wiz-opt').forEach(function(x) { x.classList.remove('tn-wiz-opt--sel'); });
					btn.classList.add('tn-wiz-opt--sel');
					if (typeof panel._onPick === 'function') panel._onPick(o[0]);
				});
				list.appendChild(btn);
			});
			panel.appendChild(list);
			// Reflect-from-input on (re)entry.
			panel._sync = function() {
				var v = input ? input.value : '';
				list.querySelectorAll('.tn-wiz-opt').forEach(function(x) {
					x.classList.toggle('tn-wiz-opt--sel', x.getAttribute('data-val') === v);
					if (x.hasAttribute('data-tn-legacy')) x.hidden = x.getAttribute('data-val') !== v;
				});
			};
			panel._extra = function() {};
			return panel;
		}

		// Style.
		ctrl.stepEls.style = radioStep('style','Weapon Style','Choose the weapon form for this bracket.', STYLE_OPTS, 'style', false);

		// Format/Method (drives the conditional Duration step). Includes an info
		// box (data-tip pattern, NOT title=) that appears for ironman.
		ctrl.stepEls.method = (function() {
			var panel = radioStep('method','Format','Pick the tournament format.', METHOD_OPTS, 'method', true);
			var info = document.createElement('div');
			info.className = 'tn-wiz-info'; info.style.display = 'none';
			info.innerHTML = '<i class="fas fa-info-circle"></i><span>Ironman adds a Duration step before Review.</span>';
			panel.appendChild(info);
			panel._onPick = function(v) {
				info.style.display = (v === 'ironman') ? '' : 'none';
				rebuildSteps();   // re-map step list; preserves all entered values
				// Gate: disable Team option in participants step when ironman selected.
				tnWizGateParticipants(ctrl, prefix, v === 'ironman');
			};
			var origSync = panel._sync;
			panel._sync = function() {
				origSync();
				var input = fld(prefix,'method');
				info.style.display = (input && input.value === 'ironman') ? '' : 'none';
			};
			return panel;
		})();

		// Participants.
		ctrl.stepEls.participants = (function() {
			var panel = radioStep('participants','Participants','Who competes in this bracket?', PARTICIPANT_OPTS, 'participants', true);
			var origSync = panel._sync;
			panel._sync = function() {
				origSync();
				// Re-apply ironman gate each time the step is rendered.
				var mEl = fld(prefix, 'method');
				tnWizGateParticipants(ctrl, prefix, !!(mEl && mEl.value === 'ironman'));
			};
			return panel;
		})();

		// Seeding.
		ctrl.stepEls.seeding = radioStep('seeding','Seeding','How are fighters placed in the bracket?', SEEDING_OPTS, 'seeding', true);

		// Rings (± stepper writing the existing number input).
		ctrl.stepEls.rings = (function() {
			var input = fld(prefix,'rings');
			var panel = document.createElement('div'); panel.className = 'tn-wiz-step';
			panel.innerHTML = '<div class="tn-wiz-step-title">Concurrent Rings</div>'
				+ '<p class="tn-wiz-step-hint">How many matches run at once? Swiss / Round Robin round counts derive from this.</p>';
			var wrap = document.createElement('div'); wrap.className = 'tn-wiz-stepper';
			var minus = document.createElement('button'); minus.type='button'; minus.className='tn-wiz-stepper-btn'; minus.textContent='\u2212';
			var val = document.createElement('div'); val.className = 'tn-wiz-stepper-val';
			var plus = document.createElement('button'); plus.type='button'; plus.className='tn-wiz-stepper-btn'; plus.textContent='+';
			wrap.appendChild(minus); wrap.appendChild(val); wrap.appendChild(plus);
			panel.appendChild(wrap);
			var MIN = 1, MAX = 20;
			function render() {
				// An ironman runs at most 8 rings at once (the server refuses more).
				var _mEl = fld(prefix, 'method');
				MAX = (_mEl && _mEl.value === 'ironman') ? 8 : 20;
				if (input) input.max = MAX;
				var v = parseInt(input && input.value, 10); if (isNaN(v) || v < MIN) v = MIN; if (v > MAX) v = MAX;
				if (input) input.value = v;
				// Swiss: this is the round count, and 1 means "pick it from the field size".
				var mEl2 = fld(prefix, 'method'), swiss = !!(mEl2 && mEl2.value === 'swiss');
				val.textContent = (swiss && v <= 1) ? 'Auto' : v;
				var tEl = panel.querySelector('.tn-wiz-step-title'), hEl = panel.querySelector('.tn-wiz-step-hint');
				if (tEl) tEl.textContent = swiss ? 'Swiss rounds' : 'Concurrent Rings';
				if (hEl) hEl.textContent = swiss ? 'Auto picks the usual count: 3 rounds for 5–8 fighters, 4 for 9–16, 5 for 17–32. Tap + to set it yourself.' : 'How many matches run at once?';
				minus.disabled = (v <= MIN); plus.disabled = (v >= MAX);
			}
			minus.addEventListener('click', function() { var v = parseInt(input.value,10)||1; input.value = Math.max(MIN, v-1); render(); });
			plus.addEventListener('click', function() { var v = parseInt(input.value,10)||1; input.value = Math.min(MAX, v+1); render(); });
			panel._sync = render;
			panel._extra = function() {};
			return panel;
		})();

		// Points only: rounds, how scores are given, and the scale. Works on the desktop form's
		// own fields, so its checks and locks (scoring already started) apply here too.
		ctrl.stepEls.points = (function() {
			var rounds = fld(prefix, 'point-rounds'), scale = fld(prefix, 'point-scale');
			var modes = Array.prototype.slice.call(document.querySelectorAll('input[name="' + prefix + '-point-mode"]'));
			var panel = document.createElement('div'); panel.className = 'tn-wiz-step';
			panel.innerHTML = '<div class="tn-wiz-step-title">Rounds and scoring</div>'
				+ '<p class="tn-wiz-step-hint tn-wiz-pts-lock" hidden></p>'
				+ '<div class="tn-wiz-pts-lbl">Rounds</div>'
				+ '<div class="tn-wiz-stepper"><button type="button" class="tn-wiz-stepper-btn" aria-label="One round fewer">\u2212</button><div class="tn-wiz-stepper-val" aria-live="polite"></div><button type="button" class="tn-wiz-stepper-btn" aria-label="One round more">+</button></div>'
				+ '<div class="tn-wiz-pts-lbl">Scores</div>'
				+ '<div class="tn-wiz-opts">'
				+ '<button type="button" class="tn-wiz-opt" data-val="fixed"><span class="tn-wiz-opt-main"><span class="tn-wiz-opt-label">Fixed points</span><span class="tn-wiz-opt-sub">Tap one of a few set scores</span></span><span class="tn-wiz-opt-radio"></span></button>'
				+ '<button type="button" class="tn-wiz-opt" data-val="open"><span class="tn-wiz-opt-main"><span class="tn-wiz-opt-label">Open points</span><span class="tn-wiz-opt-sub">Type any score</span></span><span class="tn-wiz-opt-radio"></span></button>'
				+ '</div>'
				+ '<div class="tn-wiz-pts-scale"><label class="tn-wiz-pts-lbl" for="' + prefix + '-wiz-scale">Scores to choose from, best first</label>'
				+ '<input type="text" id="' + prefix + '-wiz-scale" inputmode="text" autocomplete="off" aria-describedby="' + prefix + '-wiz-scale-err"><p class="tn-wiz-pts-err" id="' + prefix + '-wiz-scale-err" role="alert"></p></div>';
			var btns = panel.querySelectorAll('.tn-wiz-stepper-btn'), val = panel.querySelector('.tn-wiz-stepper-val');
			var opts = panel.querySelectorAll('.tn-wiz-opt'), box = panel.querySelector('.tn-wiz-pts-scale');
			var inp = box.querySelector('input'), err = box.querySelector('.tn-wiz-pts-err');
			function mode() { var m = modes.filter(function(x) { return x.checked; })[0]; return m ? m.value : 'fixed'; }
			function render() {
				var n = parseInt(rounds && rounds.value, 10) || 1, locked = !!(rounds && rounds.disabled);
				val.textContent = n;
				btns[0].disabled = locked || n <= (parseInt(rounds && rounds.min, 10) || 1);
				btns[1].disabled = locked || n >= 32;
				opts.forEach(function(o) {
					o.classList.toggle('tn-wiz-opt--sel', o.dataset.val === mode());
					o.disabled = !!(modes[0] && modes[0].disabled);
				});
				box.style.display = mode() === 'fixed' ? '' : 'none';
				if (document.activeElement !== inp) inp.value = scale ? scale.value : '';
				inp.disabled = !!(scale && scale.disabled);
				var note = document.getElementById(prefix + '-points-lock'), out = panel.querySelector('.tn-wiz-pts-lock');
				out.hidden = !note || note.hidden;
				if (note) out.textContent = note.textContent;
			}
			function step(d) { rounds.value = Math.max(1, Math.min(32, (parseInt(rounds.value, 10) || 1) + d)); rounds.dispatchEvent(new Event('change', { bubbles: true })); render(); }
			btns[0].addEventListener('click', function() { step(-1); });
			btns[1].addEventListener('click', function() { step(1); });
			opts.forEach(function(o) { o.addEventListener('click', function() {
				modes.forEach(function(m) { if (m.value === o.dataset.val && !m.checked) { m.checked = true; m.dispatchEvent(new Event('change', { bubbles: true })); } });
				render();
			}); });
			inp.addEventListener('input', function() {
				if (scale) { scale.value = inp.value; scale.dispatchEvent(new Event('input', { bubbles: true })); }
				err.textContent = '';
			});
			// '' when the step may be left.
			panel._error = function() {
				if (mode() !== 'fixed') return '';
				var e = fld(prefix, 'point-scale-err'), msg = !inp.value.trim() ? 'Enter at least one score.' : (e && e.style.display !== 'none' ? e.textContent : '');
				err.textContent = msg;
				return msg;
			};
			panel._summary = function() { var n = parseInt(rounds && rounds.value, 10) || 1; return n + (n === 1 ? ' round' : ' rounds') + ' \u00b7 ' + (mode() === 'fixed' ? 'Scores ' + String(scale ? scale.value : '').replace(/</g, '&lt;') : 'Open points'); };
			panel._sync = render;
			panel._extra = function() {};
			return panel;
		})();

		// Best-of (radio rows over the existing select).
		ctrl.stepEls.bestof = radioStep('bestof','Bouts per Match','Number of bouts to decide each match.', BESTOF_OPTS, 'bestof', false);

		// Duration (IRONMAN ONLY): chip presets + custom stepper, writing the
		// existing minutes input. 0 = Unlimited (human-readable label).
		ctrl.stepEls.duration = (function() {
			var input = fld(prefix,'duration');
			var panel = document.createElement('div'); panel.className = 'tn-wiz-step';
			panel.innerHTML = '<div class="tn-wiz-step-title">Max Duration</div>'
				+ '<p class="tn-wiz-step-hint">Time cap per ironman ring. 0 = Unlimited.</p>';
			var chips = document.createElement('div'); chips.className = 'tn-wiz-chips';
			var customChip;
			var stepperWrap = document.createElement('div'); stepperWrap.className = 'tn-wiz-stepper'; stepperWrap.style.display = 'none';
			var minus = document.createElement('button'); minus.type='button'; minus.className='tn-wiz-stepper-btn'; minus.textContent='\u2212';
			var sval = document.createElement('div'); sval.className='tn-wiz-stepper-val';
			var plus = document.createElement('button'); plus.type='button'; plus.className='tn-wiz-stepper-btn'; plus.textContent='+';
			stepperWrap.appendChild(minus); stepperWrap.appendChild(sval); stepperWrap.appendChild(plus);
			var readout = document.createElement('p'); readout.className = 'tn-wiz-step-hint'; readout.style.marginTop = '10px';
			function setVal(min) {
				min = parseInt(min,10); if (isNaN(min) || min < 0) min = 0; if (min > 480) min = 480;
				if (input) input.value = min;
				render();
			}
			function render() {
				var v = parseInt(input && input.value,10)||0;
				var preset = DURATION_CHIPS.indexOf(v) !== -1 || v === 0;
				chips.querySelectorAll('.tn-wiz-chip').forEach(function(c) {
					var cv = c.getAttribute('data-min');
					c.classList.toggle('tn-wiz-chip--sel', cv !== null && parseInt(cv,10) === v);
				});
				if (customChip) customChip.classList.toggle('tn-wiz-chip--sel', !preset);
				stepperWrap.style.display = preset ? 'none' : '';
				sval.textContent = v;
				readout.textContent = 'Selected: ' + durationLabel(v);
			}
			// Unlimited chip (0) first, then presets, then Custom.
			[[0,'Unlimited']].concat(DURATION_CHIPS.map(function(m){return [m, m+' min'];})).forEach(function(o) {
				var c = document.createElement('button'); c.type='button'; c.className='tn-wiz-chip'; c.setAttribute('data-min', o[0]); c.textContent = o[1];
				c.addEventListener('click', function() { setVal(o[0]); });
				chips.appendChild(c);
			});
			customChip = document.createElement('button'); customChip.type='button'; customChip.className='tn-wiz-chip'; customChip.textContent='Custom';
			customChip.addEventListener('click', function() {
				var v = parseInt(input && input.value,10)||0;
				if (DURATION_CHIPS.indexOf(v) !== -1 || v === 0) setVal(25); // jump to an off-preset start
				else render();
			});
			chips.appendChild(customChip);
			minus.addEventListener('click', function() { setVal((parseInt(input.value,10)||0) - 5); });
			plus.addEventListener('click', function() { setVal((parseInt(input.value,10)||0) + 5); });
			panel.appendChild(chips); panel.appendChild(stepperWrap); panel.appendChild(readout);
			panel._sync = render;
			panel._extra = function() {};
			return panel;
		})();

		// Review/Generate.
		ctrl.stepEls.review = (function() {
			var panel = document.createElement('div'); panel.className = 'tn-wiz-step';
			panel.innerHTML = '<div class="tn-wiz-step-title">Review</div>';
			var card = document.createElement('div'); card.className = 'tn-wiz-review';
			panel.appendChild(card);
			var note = document.createElement('div'); note.className = 'tn-wiz-info'; note.style.display = 'none';
			note.innerHTML = '<i class="fas fa-hand-pointer"></i><span>You will arrange seeds by dragging after creating the bracket.</span>';
			panel.appendChild(note);
			panel._sync = function() {
				var style = fld(prefix,'style').value;
				var method = fld(prefix,'method').value;
				var parts = fld(prefix,'participants').value;
				var seeding = fld(prefix,'seeding').value;
				var rings = fld(prefix,'rings').value;
				var bestof = fld(prefix,'bestof').value;
				var dur = fld(prefix,'duration').value;
				var snEl = fld(prefix,'stylenote'); var sn = snEl ? snEl.value.trim() : '';
				var lines = [];
				lines.push('<div class="tn-wiz-review-line"><strong>' + styleLabel(style) + '</strong> \u00b7 ' + methodLabel(method) + '</div>');
				lines.push('<div class="tn-wiz-review-line">' + (parts === 'team' ? 'Team' : 'Individual') + (method === 'points' ? '' : ' \u00b7 ' + seedingLabel(seeding) + ' seeding') + '</div>');
				var _rv = parseInt(rings, 10) || 1;
				var ringTxt = method === 'swiss' ? (_rv <= 1 ? 'Auto rounds' : _rv + ' Swiss rounds')
					: (method === 'ironman' ? _rv + (_rv === 1 ? ' ring' : ' rings') : '');
				var how = method === 'points' ? ctrl.stepEls.points._summary()
					: method === 'ironman' ? ringTxt + ' \u00b7 ' + durationLabel(dur)
					: (ringTxt ? ringTxt + ' \u00b7 ' : '') + bestOfLabel(bestof);
				lines.push('<div class="tn-wiz-review-line">' + how + '</div>');
				if (sn) lines.push('<div class="tn-wiz-review-line">Style note: \u201c' + sn.replace(/</g,'&lt;') + '\u201d</div>');
				card.innerHTML = lines.join('');
				var isManual = method !== 'points' && (seeding === 'manual' || seeding === 'random-manual' || seeding === 'glicko2-manual');
				note.style.display = isManual ? '' : 'none';
			};
			panel._extra = function() {};
			return panel;
		})();

		// Compute the active step list given the current Method (dynamic).
		function activeStepKeys() {
			var mEl = fld(prefix,'method');
			var m = mEl ? mEl.value : '';
			// Only what the format uses, as on the desktop form.
			var own = m === 'points' ? ['points']
				: m === 'ironman' ? ['seeding', 'rings', 'duration']
				: m === 'swiss' ? ['seeding', 'rings', 'bestof']
				: ['seeding', 'bestof'];
			return ['style', 'method', 'participants'].concat(own, ['review']);
		}

		// (Re)build the step sequence WITHOUT losing entered values (values live
		// in the persistent hidden inputs; we only re-attach the panels and
		// re-clamp idx). Called on Method change.
		function rebuildSteps() {
			var keys = activeStepKeys();
			// Preserve the key the user is currently on if it still exists.
			var curKey = ctrl.steps[ctrl.idx];
			ctrl.steps = keys;
			// Re-attach panels in order.
			ctrl.stepsWrap.innerHTML = '';
			keys.forEach(function(k) { ctrl.stepsWrap.appendChild(ctrl.stepEls[k]); });
			var newIdx = keys.indexOf(curKey);
			ctrl.idx = (newIdx === -1) ? Math.min(ctrl.idx, keys.length - 1) : newIdx;
			renderStep();
		}

		function renderDots() {
			ctrl.dots.innerHTML = '';
			ctrl.count.textContent = 'Step ' + (ctrl.idx + 1) + ' of ' + ctrl.steps.length;
			for (var i = 0; i < ctrl.steps.length; i++) {
				var d = document.createElement('div');
				d.className = 'tn-wiz-dot' + (i < ctrl.idx ? ' tn-wiz-dot--done' : (i === ctrl.idx ? ' tn-wiz-dot--cur' : ''));
				ctrl.dots.appendChild(d);
			}
		}

		function renderStep() {
			ctrl.steps.forEach(function(k, i) {
				ctrl.stepEls[k].classList.toggle('tn-wiz-step--active', i === ctrl.idx);
			});
			var panel = ctrl.stepEls[ctrl.steps[ctrl.idx]];
			if (panel && typeof panel._sync === 'function') panel._sync();
			renderDots();
			ctrl.backBtn.style.visibility = (ctrl.idx === 0) ? 'hidden' : '';
			var isLast = (ctrl.idx === ctrl.steps.length - 1);
			if (isLast) {
				ctrl.nextBtn.innerHTML = (prefix === 'tn-editbracket')
					? '<i class="fas fa-save"></i> Save Bracket'
					: '<i class="fas fa-check"></i> Create Bracket';
			} else {
				ctrl.nextBtn.innerHTML = 'Next <i class="fas fa-arrow-right"></i>';
			}
			// Scroll the body to top so the new step starts at the top.
			var b = overlay.querySelector('.tn-modal-body'); if (b) b.scrollTop = 0;
		}

		function validateCurrent() {
			var k = ctrl.steps[ctrl.idx];
			if (k === 'style' && !fld(prefix,'style').value) return false;
			if (k === 'method' && !fld(prefix,'method').value) return false;
			if (k === 'points' && ctrl.stepEls.points._error()) return false;
			return true;
		}

		ctrl.nextBtn.addEventListener('click', function() {
			if (ctrl.idx === ctrl.steps.length - 1) {
				// Final step → invoke the EXISTING submit handler/button.
				var sb = document.getElementById(submitBtnId);
				if (sb) sb.click();
				return;
			}
			if (!validateCurrent()) return;
			ctrl.idx++;
			renderStep();
		});
		ctrl.backBtn.addEventListener('click', function() {
			if (ctrl.idx > 0) { ctrl.idx--; renderStep(); }
		});

		// Swipe accelerators (foundation): left = Next (if valid), right = Back.
		if (window.TnMobile && TnMobile.swipe) {
			TnMobile.swipe(root, {
				onLeft: function() { if (ctrl.idx < ctrl.steps.length - 1 && validateCurrent()) { ctrl.idx++; renderStep(); } },
				onRight: function() { if (ctrl.idx > 0) { ctrl.idx--; renderStep(); } },
				threshold: 50
			});
		}

		ctrl.start = function() {
			ctrl.idx = 0;
			ctrl.steps = activeStepKeys();
			ctrl.stepsWrap.innerHTML = '';
			ctrl.steps.forEach(function(k) { ctrl.stepsWrap.appendChild(ctrl.stepEls[k]); });
			renderStep();
		};
		ctrl._rebuild = rebuildSteps;

		overlay._tnWiz = ctrl;
		return ctrl;
	}

	// Engage the wizard on an already-open overlay (called from the wrapped
	// open functions, AFTER they have populated the hidden inputs).
	function engage(prefix, overlayId, submitBtnId) {
		var overlay = document.getElementById(overlayId);
		if (!overlay) return;
		var ctrl = buildWizard(prefix, overlayId, submitBtnId);
		if (!ctrl) return;
		overlay.classList.add('tn-wiz-active');
		ctrl.start();
	}

	// Tear the wizard chrome down so the desktop modal renders normally if the
	// same overlay is later opened on desktop / after a view-mode flip.
	function disengage(overlayId) {
		var overlay = document.getElementById(overlayId);
		if (overlay) overlay.classList.remove('tn-wiz-active');
	}

	// ---- Wrap the existing open functions. The originals populate the hidden
	//      inputs and open the modal/sheet; we then layer the wizard on top
	//      (mobile only). Desktop falls through untouched. ----
	function wrap(fnName, prefix, overlayId, submitBtnId) {
		var orig = window[fnName];
		if (typeof orig !== 'function') return;
		window[fnName] = function() {
			var r = orig.apply(this, arguments);
			if (isMobileNow()) engage(prefix, overlayId, submitBtnId);
			else disengage(overlayId);
			return r;
		};
	}
	wrap('tnOpenAddBracketModal',  'tn-addbracket',  'tn-addbracket-overlay',  'tn-addbracket-submit');
	wrap('tnOpenEditBracketModal', 'tn-editbracket', 'tn-editbracket-overlay', 'tn-editbracket-submit');

	// On view-mode flip, drop the wizard chrome from any open bracket overlay so
	// it does not linger as a half-state when switching to desktop. The sheet
	// foundation handles the overlay's own sheet/centered reversion.
	document.addEventListener('tn:viewmodechange', function(e) {
		if (e.detail && e.detail.isMobile) return;
		disengage('tn-addbracket-overlay');
		disengage('tn-editbracket-overlay');
	});
})();
