// Tournament page: Add and Edit Bracket, on the desktop form and as phone steps.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// Open a dialog: a bottom sheet on a phone, a centered modal otherwise.
window.tnOpenAsSheet = function(overlayId, opts) {
	var el = document.getElementById(overlayId);
	if (TnMobile.isMobile()) {
		if (el) { _tnApplyDialogA11y(el); el._tnPrevFocus = document.activeElement; }   // sheet path bypasses tnOpenModal
		TnMobile.sheet.open(el, opts || {});
	} else {
		tnOpenModal(overlayId);
	}
};

// ---- Add and Edit Bracket ----
// The hints describe what Tournament::GenerateMatches and generate_swiss do.
var TN_FORMAT_HINT = {
	'single': 'Lose once and you are out. When the field is not a power of two, the top seeds get first-round byes.',
	'double': 'Lose twice and you are out. A first loss drops you to the Second Chance bracket; its winner meets the winners’ champion in the Grand Final.',
	'swiss': 'Nobody is knocked out. Round 1 is drawn from the seeding; each later round pairs fighters with similar records.',
	'round-robin': 'Everyone fights everyone once. Standings rank by match points (3 per win, 1 per tie).',
	'ironman': 'King of the hill: whoever holds the ring stays on until beaten. Most wins takes it; set a time limit below if you want one.',
	'points': 'No head-to-head draw. Each fighter gets a score every round and the highest total wins.'
};
var TN_SEED_HINT = {
	'random': 'Shuffled when you generate the draw.',
	'manual': 'Generated in the order you drag fighters into on the bracket card.',
	'warrior': 'Most Orders of the Warrior first; Warlord and Knight of the Sword rank above 10. Teams: highest combined level first.',
	'glicko2': 'This bracket was set to Performance Score seeding, which the ORK no longer offers: there are no performance ratings, so fighters are seeded in the order they were added.',
	'random-manual': 'Shuffled when you generate the draw, unless you drag fighters into an order on the bracket card first. Once you have dragged them, that order is the draw.',
	'glicko2-manual': 'Generated in the order on the bracket card (the order fighters were added); drag fighters to adjust it before generating.'
};

// One form (tournament/bracket_form.tpl) on the page twice, with ids tn-addbracket-* and
// tn-editbracket-*. tnBracketForm drives either one:
//   o.path, o.saved, o.failed, o.lost: where it is sent and what is said afterwards.
//   o.extra(fields): adds to what is sent.   o.refuse(): text that stops the save, or ''.
//   o.onSaved(reply): runs before the page reloads.
// Edit marks its overlay data-draw-locked="1" once the draw is made; the fields the draw fixes
// are then left out of what is sent.
function tnBracketForm(prefix, o) {
	var OVERLAY = prefix + '-overlay', FEEDBACK = prefix + '-feedback';
	function el(name) { return document.getElementById(prefix + '-' + name); }
	function modes() { return document.querySelectorAll('input[name="' + prefix + '-point-mode"]'); }
	function mode() {
		var r = document.querySelector('input[name="' + prefix + '-point-mode"]:checked');
		return r ? r.value : 'fixed';
	}
	var ringsTyped = false;   // a number typed in Rings since the dialog opened is left alone
	function drawLocked() { return el('overlay').getAttribute('data-draw-locked') === '1'; }

	// Show the fields the chosen format uses.
	function sync() {
		var method = el('method').value, ironman = method === 'ironman', points = method === 'points';
		el('duration-field').style.display = ironman ? '' : 'none';
		el('points-config').style.display = points ? '' : 'none';
		el('point-scale-row').style.display = (points && mode() === 'fixed') ? '' : 'none';
		// Ironman has no teams.
		var team = el('participants').querySelector('.tn-seg-btn[data-val="team"]');
		team.disabled = ironman;
		team.style.opacity = ironman ? '0.4' : '';
		team.style.cursor = ironman ? 'not-allowed' : '';
		if (ironman && tnSegGet(prefix + '-participants') === 'team') tnSegSet(prefix + '-participants', 'individual');
		el('method-hint').textContent = TN_FORMAT_HINT[method] || '';
		syncSeedingHint();
		syncRings(method);
		el('bestof-field').style.display = (points || ironman) ? 'none' : '';
	}
	function syncSeedingHint() { el('seeding-hint').textContent = TN_SEED_HINT[el('seeding').value] || ''; }

	// The Rings number means rounds in a Swiss and rings in an ironman. The other formats have
	// no use for it: the field is hidden, but still sent.
	function syncRings(method) {
		var swiss = method === 'swiss', ironman = method === 'ironman';
		var input = el('rings'), hint = el('rings-hint');
		var bd = el('bid') ? TnConfig.bracketData[parseInt(el('bid').value, 10) || 0] : null;   // Edit only
		el('rings-field').style.display = (swiss || ironman) ? '' : 'none';
		input.disabled = false;
		if (swiss) {
			var n = (bd && bd.Participants || []).length, rec = n >= 2 ? Math.ceil(Math.log(n) / Math.LN2) : 0;
			el('rings-label').textContent = 'Swiss rounds';
			// 1 (or empty) means "work it out from the field size": show that as an
			// empty box reading "Auto", so the recommendation is visible, not a bare 1.
			if (!ringsTyped && (parseInt(input.value, 10) || 0) <= 1) input.value = '';
			input.min = '0';
			input.placeholder = rec ? 'Auto (' + rec + ')' : 'Auto';
			hint.innerHTML = (rec
				? 'Leave empty for the recommended <strong>' + rec + ' rounds</strong> for ' + n + ' fighters.'
				: 'Leave empty to use the recommended number:')
				+ ' 3 rounds for 5–8 fighters, 4 for 9–16, 5 for 17–32. Type a number to set it yourself.';
			return;
		}
		if (input.value === '') input.value = '1';
		input.min = '1';
		input.max = ironman ? '8' : '20';
		input.placeholder = '';
		if (!ironman) return;
		if ((parseInt(input.value, 10) || 0) > 8) input.value = '8';
		el('rings-label').textContent = 'Rings fighting at once';
		hint.textContent = 'Each ring has its own king of the hill (up to 8 rings).';
		// A running ironman can open or close rings, but never close one that has fights;
		// a finished one keeps its rings until it is reopened.
		var status = (bd && bd.Bracket && bd.Bracket.Status) || 'setup', used = 0;
		(bd && bd.Matches || []).forEach(function(m) { if (m.Result && !tnIsVoid(m)) used = Math.max(used, parseInt(m.RingNumber, 10) || 1); });
		if (status === 'complete' || status === 'finalized') {
			input.disabled = true;
			hint.textContent = 'This ironman is finished, so its rings are locked. Reopen it to change its rings.';
		} else if (used > 1) {
			input.min = String(used);
			if ((parseInt(input.value, 10) || 0) < used) input.value = String(used);
			hint.textContent = 'Each ring has its own king of the hill (up to 8 rings). Ring ' + used + ' already has fights, so at least ' + used + ' rings stay open.';
		}
	}

	// Draw the point scale as pips. Returns '' when it is valid, else what is wrong with it.
	function previewScale() {
		var prev = el('point-scale-preview'), err = el('point-scale-err');
		var raw = el('point-scale').value.trim(), parts = raw ? raw.split(',').map(function(v) { return v.trim(); }) : [];
		var seen = {}, bad = '';
		parts.some(function(v) {
			if (!/^\d+(\.\d{1,2})?$/.test(v) || +v > 999.99) bad = 'Invalid value: "' + v + '"';
			else if (seen[(+v).toFixed(2)]) bad = 'Duplicate value: "' + v + '"';
			else seen[(+v).toFixed(2)] = true;
			return bad;
		});
		if (!bad && parts.length > 16) bad = 'Must have 1-16 values';
		prev.innerHTML = bad ? '' : parts.map(function(v) { return '<span class="tn-pip tn-pip-preview">' + tnEsc(v) + '</span>'; }).join('');
		err.textContent = bad;
		err.style.display = bad ? '' : 'none';
		return bad;
	}

	function fields() {
		var method = el('method').value, locked = drawLocked();
		var fd = {
			Style: el('style').value,
			Method: method,
			StyleNote: el('stylenote').value,
			DurationMinutes: el('duration').value || 0,
			BestOf: el('bestof').value || 1
		};
		if (!locked) {
			fd.Participants = tnSegGet(prefix + '-participants') || 'individual';
			fd.Seeding = el('seeding').value;
		}
		// A running ironman can still open or close rings.
		if (!locked || method === 'ironman') fd.Rings = el('rings').value || 1;
		if (method === 'points') {
			fd.PointRounds = el('point-rounds').value || '0';
			fd.PointMode = mode();
			if (mode() === 'fixed') fd.PointScale = el('point-scale').value;
		}
		if (o.extra) o.extra(fd);
		return fd;
	}

	tnWireDialog(OVERLAY, prefix);
	el('method').addEventListener('change', sync);
	// Only the hint: a full sync would unlock what the draw has locked.
	el('seeding').addEventListener('change', syncSeedingHint);
	el('rings').addEventListener('input', function() { ringsTyped = true; });
	modes().forEach(function(r) { r.addEventListener('change', sync); });
	// A now-valid scale also clears the stale error of the last attempt to save.
	el('point-scale').addEventListener('input', function() { if (!previewScale()) tnHideFeedback(FEEDBACK); });
	sync();
	previewScale();

	el('submit').addEventListener('click', function() {
		var btn = this, method = el('method').value;
		function say(text, good) { tnShowFeedback(FEEDBACK, text, !!good); }
		if (!el('style').value || !method) { say('Style and format are required.'); return; }
		var bad = (method === 'points' && mode() === 'fixed' && previewScale()) || (o.refuse && o.refuse()) || '';
		if (bad) { say(bad); return; }
		tnHideFeedback(FEEDBACK);   // clear a stale error before resubmitting
		btn.disabled = true;
		var fd = fields();
		fd.ActionId = tnOwnAction();
		tnPost(o.path, fd).then(function(d) {
			btn.disabled = false;
			if (!d || d.status !== 0) { say((d && d.error) || o.failed); return; }
			say(o.saved, true);
			setTimeout(function() {
				tnCloseModal(OVERLAY);
				sessionStorage.setItem('tnOpenTab', 'brackets');
				if (o.onSaved) o.onSaved(d);
				window.location.reload();
			}, 800);
		}).catch(function() {
			btn.disabled = false;
			say(window.tnLostText(o.lost, { reload: true }));
			window.tnResync({ reload: true });
		});
	});

	return {
		el: el, modes: modes, sync: sync, previewScale: previewScale, drawLocked: drawLocked,
		open: function() {
			ringsTyped = false;
			sync();
			previewScale();
		},
		show: function() {
			tnOpenAsSheet(OVERLAY, {});
			window.tnBracketSteps(prefix);
		}
	};
}

(function() {
	if (!TnConfig.canManage) return;
	var form = tnBracketForm('tn-addbracket', {
		path: 'tournament/addbracket', saved: 'Bracket added!', failed: 'Failed to add bracket.',
		lost: 'the bracket may or may not have been added',
		onSaved: function(d) { if (d.bracketId) sessionStorage.setItem('tnScrollBracket', d.bracketId); }
	});
	window.tnOpenAddBracketModal = function() {
		tnHideFeedback('tn-addbracket-feedback');
		form.el('duration').value = 0;
		form.open();
		form.show();
	};
})();

(function() {
	if (!TnConfig.canManage) return;
	var COPY_HOWTO = 'To use other settings, copy the bracket (Copy bracket in its More menu, Duplicate bracket on a phone: a new bracket in setup with the same fighters, no results), change the copy, then delete this one.';
	var LOCK = '<i class="fas fa-lock" aria-hidden="true"></i> ';
	var drawn = null;   // the values the draw fixed, as the form shows them

	var form = tnBracketForm('tn-editbracket', {
		path: 'tournament/updatebracket', saved: 'Bracket updated!', failed: 'Failed to update bracket.',
		lost: 'the changes may or may not have saved',
		extra: function(fd) {
			fd.BracketId = el('bid').value;
			// Sent only when the choice was offered (one is lit); otherwise the server keeps its value.
			var first = tnSegGet('tn-editbracket-firstround');
			if (first) fd.FirstRoundMode = first;
		},
		// The phone's steps can still pick what the draw has fixed: say so, with the way forward.
		refuse: function() {
			if (!form.drawLocked()) return '';
			var now = shown(), changed = [];
			if (now.method !== drawn.method) changed.push('format');
			if (now.participants !== drawn.participants) changed.push('fighters or teams');
			if (now.seeding !== drawn.seeding) changed.push('seeding');
			var rounds = now.method === 'swiss' && now.rings !== drawn.rings;
			if (rounds) changed.push('number of rounds');
			return changed.length ? 'The draw is made, so the ' + changed.join(', ') + ' cannot change. ' + COPY_HOWTO + (rounds ? ' To stop early, use More > End after this round.' : '') : '';
		}
	});
	var el = form.el;
	function shown() {
		return {
			method: el('method').value, participants: tnSegGet('tn-editbracket-participants') || 'individual',
			seeding: el('seeding').value, rings: Math.max(1, parseInt(el('rings').value, 10) || 1)
		};
	}
	el('firstround').addEventListener('click', function(e) {
		var b = e.target.closest('.tn-seg-btn');
		if (b) tnSegSet('tn-editbracket-firstround', b.getAttribute('data-val'));
	});

	// Play-in fights or byes: offered only when byes would fill much of round 1.
	function offerFirstRound(method, bd) {
		var n = (bd.Participants || []).length, offered = tnShouldOfferPlayIn(method, n);
		el('firstround-field').style.display = offered ? '' : 'none';
		tnSegSet('tn-editbracket-firstround', offered ? (bd.Bracket && bd.Bracket.FirstRoundMode) || 'play-in' : '');
		if (!offered) return;
		var size = 1;
		while (size < n) size *= 2;
		el('firstround-hint').textContent = 'This bracket would otherwise show ' + (size - n) + ' byes in round 1.';
	}

	// A finished points bracket keeps its rounds and scoring (reopen it to change them); once
	// anyone has a score, the scoring mode and scale are fixed.
	function lockPoints(points, bd, status) {
		var final = points && (status === 'finalized' || status === 'complete');
		var scored = points && (bd.PointStandings || []).some(function(row) {
			return (row.RoundScores || []).some(function(v) { return v != null && v !== ''; });
		});
		el('point-rounds').disabled = final;
		form.modes().forEach(function(r) { r.disabled = final || scored; });
		el('point-scale').disabled = final || scored;
		el('points-lock').hidden = !(final || scored);
		el('points-lock').innerHTML = LOCK + (final
			? 'Scoring is finalized, so rounds and scoring are locked. Reopen the bracket (More &gt; Reopen bracket) to change them.'
			: 'Scoring has started, so the scoring mode and scale are locked. Clear every score to change them. Rounds can still be added, or removed while empty.');
	}

	// Once the draw is made, the format, fighters or teams, seeding and Swiss rounds are fixed
	// (the server refuses a change): lock them and say how to change them.
	function lockDraw(method, locked, rings) {
		var swiss = method === 'swiss';
		el('overlay').setAttribute('data-draw-locked', locked ? '1' : '');
		drawn = shown();
		drawn.rings = Math.max(1, parseInt(rings, 10) || 1);
		el('method').disabled = locked;
		el('seeding').disabled = locked;
		el('participants').querySelectorAll('.tn-seg-btn').forEach(function(b) {
			b.disabled = locked || (b.getAttribute('data-val') === 'team' && method === 'ironman');
		});
		if (locked && method !== 'ironman') el('rings').disabled = true;
		el('draw-lock').hidden = !locked;
		el('draw-lock').innerHTML = LOCK + 'The draw is made, so the format, fighters or teams, seeding' + (swiss ? ' and number of rounds are' : ' are') + ' locked. ' + COPY_HOWTO
			+ (swiss ? ' To stop early, use More &gt; End after this round.' : '');
	}

	window.tnOpenEditBracketModal = function(bracketId, data) {
		var bd = (TnConfig.bracketData || {})[bracketId] || {}, status = (bd.Bracket && bd.Bracket.Status) || 'setup';
		tnHideFeedback('tn-editbracket-feedback');
		el('bid').value = bracketId;
		el('style').value = data.style || '';
		el('method').value = data.method || 'single';
		tnSegSet('tn-editbracket-participants', data.participants || 'individual');
		el('rings').value = data.rings || 1;
		// Retired seedings (Performance Score) are offered only to a bracket already set to one.
		el('seeding').querySelectorAll('option[data-tn-legacy]').forEach(function(opt) {
			opt.hidden = opt.disabled = opt.value !== data.seeding;
		});
		el('seeding').value = data.seeding || 'random';
		el('stylenote').value = data.styleNote || '';
		el('bestof').value = String(data.bestOf || 1);
		el('duration').value = data.durationMinutes || 0;
		el('point-rounds').value = data.pointRounds || 3;
		el('point-scale').value = data.pointScale || '5,3,1,0';
		form.modes().forEach(function(r) { r.checked = r.value === (data.pointMode || 'fixed'); });
		offerFirstRound(data.method, bd);
		form.open();
		lockPoints(data.method === 'points', bd, status);
		lockDraw(data.method, status !== 'setup', data.rings);
		form.show();
	};
})();

// =============================================================
// The phone's step view of the Add and Edit Bracket dialogs. Its controls read and write the
// desktop form's own fields (hidden by CSS while the steps show), and its last button clicks
// the form's submit, so checks, locks and saving are the form's.
// =============================================================
(function() {
	if (!TnConfig.canManage) return;

	// Ironman has no teams: disable the Team choice, and move off it.
	function tnWizGateParticipants(ctrl, prefix, isIronman) {
		var panel = ctrl.stepEls.participants;
		if (!panel) return;
		var teamBtn = panel.querySelector('.tn-wiz-opt[data-val="team"]');
		if (teamBtn) {
			teamBtn.disabled = isIronman;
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
	var STYLE_OPTS = Object.keys(TnConfig.styleLabels || {}).map(function(k) { return [k, TnConfig.styleLabels[k]]; });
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

	// Build the steps for one dialog the first time it opens; kept on its overlay for the next.
	function buildWizard(prefix) {
		var overlay = fld(prefix, 'overlay');
		if (overlay._tnWiz) return overlay._tnWiz;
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

		// Its own footer: CSS hides the form's .tn-modal-footer while the steps show.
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
			overlay: overlay, prefix: prefix,
			root: root, count: count, dots: dots, stepsWrap: stepsWrap,
			footer: footer, backBtn: backBtn, nextBtn: nextBtn,
			steps: [], stepEls: {}, idx: 0
		};

		// ---- Step builders: each returns a panel whose controls write the form's fields. ----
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
			return panel;
		}

		// Style.
		ctrl.stepEls.style = radioStep('style','Weapon Style','Choose the weapon form for this bracket.', STYLE_OPTS, 'style', false);

		// Format: decides which steps follow. A note explains the extra ironman step.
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

		// Rings (± stepper).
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
				var method = fld(prefix, 'method').value, swiss = method === 'swiss';
				MAX = method === 'ironman' ? 8 : 20;
				if (input) input.max = MAX;
				var v = parseInt(input && input.value, 10); if (isNaN(v) || v < MIN) v = MIN; if (v > MAX) v = MAX;
				if (input) input.value = v;
				// Swiss: this is the round count, and 1 means "pick it from the field size".
				val.textContent = (swiss && v <= 1) ? 'Auto' : v;
				var tEl = panel.querySelector('.tn-wiz-step-title'), hEl = panel.querySelector('.tn-wiz-step-hint');
				if (tEl) tEl.textContent = swiss ? 'Swiss rounds' : 'Concurrent Rings';
				if (hEl) hEl.textContent = swiss ? 'Auto picks the usual count: 3 rounds for 5–8 fighters, 4 for 9–16, 5 for 17–32. Tap + to set it yourself.' : 'How many matches run at once?';
				minus.disabled = (v <= MIN); plus.disabled = (v >= MAX);
			}
			minus.addEventListener('click', function() { var v = parseInt(input.value,10)||1; input.value = Math.max(MIN, v-1); render(); });
			plus.addEventListener('click', function() { var v = parseInt(input.value,10)||1; input.value = Math.min(MAX, v+1); render(); });
			panel._sync = render;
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
			panel._summary = function() { var n = parseInt(rounds && rounds.value, 10) || 1; return n + (n === 1 ? ' round' : ' rounds') + ' \u00b7 ' + (mode() === 'fixed' ? 'Scores ' + tnEsc(scale ? scale.value : '') : 'Open points'); };
			panel._sync = render;
			return panel;
		})();

		// Best-of.
		ctrl.stepEls.bestof = radioStep('bestof','Bouts per Match','Number of bouts to decide each match.', BESTOF_OPTS, 'bestof', false);

		// Duration (ironman only): chip presets + custom stepper, in minutes. 0 = Unlimited.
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
				lines.push('<div class="tn-wiz-review-line"><strong>' + tnEsc(styleLabel(style)) + '</strong> \u00b7 ' + tnEsc(methodLabel(method)) + '</div>');
				lines.push('<div class="tn-wiz-review-line">' + (parts === 'team' ? 'Team' : 'Individual') + (method === 'points' ? '' : ' \u00b7 ' + tnEsc(seedingLabel(seeding)) + ' seeding') + '</div>');
				var _rv = parseInt(rings, 10) || 1;
				var ringTxt = method === 'swiss' ? (_rv <= 1 ? 'Auto rounds' : _rv + ' Swiss rounds')
					: (method === 'ironman' ? _rv + (_rv === 1 ? ' ring' : ' rings') : '');
				var how = method === 'points' ? ctrl.stepEls.points._summary()
					: method === 'ironman' ? ringTxt + ' \u00b7 ' + durationLabel(dur)
					: (ringTxt ? ringTxt + ' \u00b7 ' : '') + bestOfLabel(bestof);
				lines.push('<div class="tn-wiz-review-line">' + how + '</div>');
				if (sn) lines.push('<div class="tn-wiz-review-line">Style note: \u201c' + tnEsc(sn) + '\u201d</div>');
				card.innerHTML = lines.join('');
				var isManual = method !== 'points' && (seeding === 'manual' || seeding === 'random-manual' || seeding === 'glicko2-manual');
				note.style.display = isManual ? '' : 'none';
			};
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

		// Attach the steps this format uses, staying on the current step if it is still one of
		// them. What was entered is kept: it lives in the form's fields.
		function rebuildSteps() {
			var keys = activeStepKeys();
			var curKey = ctrl.steps[ctrl.idx];
			ctrl.steps = keys;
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
				fld(prefix, 'submit').click();
				return;
			}
			if (!validateCurrent()) return;
			ctrl.idx++;
			renderStep();
		});
		ctrl.backBtn.addEventListener('click', function() {
			if (ctrl.idx > 0) { ctrl.idx--; renderStep(); }
		});

		// Swipe left = Next (if valid), right = Back.
		TnMobile.swipe(root, {
			onLeft: function() { if (ctrl.idx < ctrl.steps.length - 1 && validateCurrent()) { ctrl.idx++; renderStep(); } },
			onRight: function() { if (ctrl.idx > 0) { ctrl.idx--; renderStep(); } },
			threshold: 50
		});

		// From the first step, whichever step the dialog was closed on.
		ctrl.start = function() {
			ctrl.steps = [];
			ctrl.idx = 0;
			rebuildSteps();
		};

		overlay._tnWiz = ctrl;
		return ctrl;
	}

	// Called once a dialog is open and filled: steps on a phone, the plain form otherwise.
	window.tnBracketSteps = function(prefix) {
		var overlay = fld(prefix, 'overlay');
		if (!TnMobile.isMobile()) { overlay.classList.remove('tn-wiz-active'); return; }
		var ctrl = buildWizard(prefix);
		if (!ctrl) return;
		overlay.classList.add('tn-wiz-active');
		ctrl.start();
	};

	// Switched to desktop view with a dialog open: show the plain form.
	document.addEventListener('tn:viewmodechange', function(e) {
		if (e.detail && e.detail.isMobile) return;
		['tn-addbracket', 'tn-editbracket'].forEach(function(prefix) { fld(prefix, 'overlay').classList.remove('tn-wiz-active'); });
	});
})();
