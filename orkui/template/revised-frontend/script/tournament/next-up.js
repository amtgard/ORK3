// Tournament page: Run tab: the Next Up queue, Quick Win, Track Fights and the match list.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

(function(){
	'use strict';
	function $(id){ return document.getElementById(id); }

	// ================================================================
	// TASK 11 · PASTE ROSTER
	// Bulk-adds participants one line at a time via the existing
	// TournamentAjax/bracket/{bid}/addparticipant endpoint. Shows inline
	// progress, single reload at the end.
	// ================================================================
	window.tnOpenBulkAddModal = function(bracketId, tournamentId){
		if (!TnConfig.canManage) return;
		$('tn-bulkadd-bracket-id').value    = bracketId;
		$('tn-bulkadd-tournament-id').value = tournamentId;
		$('tn-bulkadd-text').value = '';
		$('tn-bulkadd-feedback').style.display = 'none';
		$('tn-bulkadd-feedback').style.whiteSpace = '';
		$('tn-bulkadd-progress').style.display = 'none';
		$('tn-bulkadd-submit').disabled = false;
		tnUpdateBulkCount();
		// Mobile: near-full-height bottom sheet (textarea flex:1, sticky footer);
		// desktop: legacy centered overlay (unchanged).
		tnOpenAsSheet('tn-bulkadd-overlay', {});
		setTimeout(function(){ var t = $('tn-bulkadd-text'); if (t) t.focus(); }, 80);
	};
	function closeBulkAdd(){ tnCloseModal('tn-bulkadd-overlay'); }
	// Set after a partially-successful paste: the next close of the modal (any
	// path — buttons, backdrop, Esc, swipe) reloads so the successful adds appear.
	var _bulkReloadOnClose = false;
	function tnBulkReload(){
		_bulkReloadOnClose = false;
		try { sessionStorage.setItem('tnOpenTab', 'brackets'); } catch (e) {}
		window.location.reload();
	}
	// Live line-count -> Add button label ("Add 12 fighters"). Counts only
	// non-blank lines (matches the submit-time filter at the bulk handler).
	window.tnUpdateBulkCount = function(){
		var ta = $('tn-bulkadd-text'); var btn = $('tn-bulkadd-submit');
		if (!ta || !btn) return;
		var n = (ta.value || '').split(/\r?\n/).filter(function(l){ return l.trim().length > 0; }).length;
		var label = n > 0 ? ('Add ' + n + ' fighter' + (n === 1 ? '' : 's')) : 'Add All';
		btn.innerHTML = '<i class="fas fa-users"></i> ' + label;
	};
	var _bulkTa = $('tn-bulkadd-text');
	if (_bulkTa) _bulkTa.addEventListener('input', window.tnUpdateBulkCount);
	['tn-bulkadd-close','tn-bulkadd-cancel'].forEach(function(id){
		var el = $(id); if (el) el.addEventListener('click', closeBulkAdd);
	});
	var _bulkOv = $('tn-bulkadd-overlay');
	if (_bulkOv) _bulkOv.addEventListener('click', function(e){ if (e.target === _bulkOv) closeBulkAdd(); });
	if (_bulkOv && window.MutationObserver) new MutationObserver(function(){
		if (_bulkReloadOnClose && !_bulkOv.classList.contains('tn-open')) tnBulkReload();
	}).observe(_bulkOv, { attributes: true, attributeFilter: ['class'] });

	// ================================================================
	// TASK 15 · DEFAULT to Run Tournament tab when matches exist
	// The Brackets tab is the default landing surface, which makes
	// sense during setup. Once any bracket has generated matches,
	// the tournament is running and the marshal almost always wants
	// the Run Tournament tab instead. Honors a #hash override so
	// deep links still land where they aim.
	// ================================================================
	(function(){
		if (window.location.hash){
			var h = window.location.hash.replace('#','');
			// A tab-name hash deep-links to that tab (an explicit post-action tab still wins).
			if (['about','brackets','participants','bracketviz','standings'].indexOf(h) !== -1) {
				var activateHash = function(){
					if (window._tnTabExplicit) return;
					if (typeof window.tnActivateTab === 'function') window.tnActivateTab(h);
				};
				if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', activateHash);
				else activateHash();
				return;
			}
		}
		if (!TnConfig.bracketData) return;
		var anyMatches = false;
		for (var bid in TnConfig.bracketData){
			var bd = TnConfig.bracketData[bid];
			if (bd && (((bd.Matches || []).length > 0) || bd._hasMatches)){ anyMatches = true; break; }
		}
		if (!anyMatches) return;
		function activate(){
			// An explicit post-action navigation (e.g. just added a bracket) wins
			// over the "default to Run Tournament" heuristic.
			if (window._tnTabExplicit) return;
			if (typeof window.tnActivateTab === 'function') window.tnActivateTab('bracketviz');
		}
		if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', activate);
		else activate();
	})();

	// ================================================================
	// TASK 14 · NEXT-UP live strip
	// Pinned above the bracket visualization. Always shows up to 2
	// upcoming matches (labeled NOW and ON DECK), dynamically moving
	// forward as results come in. A header toggle flips between
	// "Quick Win" mode (P1/P2/Tie buttons → one tap commits) and
	// "Track Fights" mode (green/red bout pips → auto-commits on
	// mathematical majority). Mode choice persists across reloads.
	// ================================================================
	(function(){
		var nuHost = null;
		var mode = 'quick';            // 'quick' | 'track'
		var trackState = Object.create(null); // matchId -> [null|'1'|'2', × bestOf]
		var activeBestOf = 1;          // effective best-of for the currently rendered bracket
		var activeMethod = '';         // method of the currently rendered bracket (tie suppression, #13)
		var activeBid = 0;             // bracket the deck is showing (round names)
		var MODE_KEY = 'tn_nu_mode_' + (TnConfig.tournamentId || 0);

		// --- Mobile Match Deck (Track R) ---------------------------------------
		// On mobile, the Next-Up flow is presented through the TnMobile.deck
		// primitive: a 3-item window (current fight + next 2 on-deck). The deck
		// mounts INTO the SAME #tn-nextup host (nuHost), so the existing card
		// builders (quickCardHTML / trackCardHTML), pip handlers, repaintCardPips
		// and updateEndButton all keep working unchanged (they query nuHost and
		// match on data-mid). Only ONE rendering ever occupies #tn-nextup at a
		// time — the desktop grid OR the mobile deck — so there is no data-mid
		// collision. The deck handle is torn down whenever we leave mobile.
		var deckHandle = null;          // TnMobile.deck.mount() return, or null when desktop
		var deckBid = 0;                // bracket id the deck is currently rendering
		function isMobileView(){ return !!(window.TnMobile && TnMobile.isMobile()); }
		function destroyDeck(){
			if (deckHandle){ try { deckHandle.destroy(); } catch(e){} deckHandle = null; }
		}
		// Side label for compact on-deck cards: R{n}W / R{n}L for double-elim,
		// GF for grand-final, 3rd for the third-place tiebreaker, plain R{n} else.
		// (_side is already lowercased by the sequencer.)
		function tnDeckSideLabel(m){
			var side = (m && m._side) || '';
			var r = (m && m._round) || 0;
			if (side === 'tiebreaker') return 'Tiebreaker';
			return tnRoundName((m && m.BracketId) || activeBid, side || 'winners', r);
		}

		function bestOfForBracket(bd){
			var n = parseInt((bd && bd.Bracket && bd.Bracket.BestOf) || 1, 10);
			return ([1,3,5,7,9].indexOf(n) !== -1) ? n : 1;
		}
		function emptyBouts(n){
			var a = []; for (var i = 0; i < n; i++) a.push(null); return a;
		}
		try {
			var saved = localStorage.getItem(MODE_KEY);
			if (saved === 'quick' || saved === 'track') mode = saved;
		} catch(e){}

		function parseRoundOrder(str){
			var s = String(str || '');
			var r = parseInt((s.match(/Round\s*(\d+)/i) || [])[1] || 0, 10);
			var o = parseInt((s.match(/Match\s*(\d+)/i) || [])[1] || 0, 10);
			return { round: r, order: o };
		}

		// tnBoutStage — assigns each match a global integer "stage" reflecting the
		// REAL fought order of a double-elimination tournament, where the Losers
		// Bracket opens after Winners R1 and both brackets advance in lockstep:
		//   WB1=1, WB2=3, WB3=6, WB4=9 ...          (winners / '' / single-elim)
		//   LB1=2, LB2=4, LB3=5, LB4=7, LB5=8, LB6=10 ...   (losers)
		//   grand-final after everything (game then reset), then 3rd-place TB last.
		// Verified against generate_double_elim() round numbering and the WR-loser
		// routing in PostMatchResult (WR1 losers -> LB1; WR round r>=2 -> LB (r-1)*2).
		function tnBoutStage(side, round){
			side = String(side || '').toLowerCase();
			var r = parseInt(round, 10) || 0;
			if (side === 'grand-final')   return 1e6 + r;
			if (side === 'tiebreaker-3rd') return 2e6 + r;
			if (side === 'losers'){
				if (r === 1) return 2;
				return 3 * Math.floor(r / 2) + 1 + (r % 2 === 1 ? 1 : 0);
			}
			if (side === 'winners' || side === ''){
				return (r === 1) ? 1 : 3 * (r - 1);
			}
			return 3e6 + r; // defensive: round-robin 'tiebreaker' / unknown sides
		}

		// tnSequencedBouts — SINGLE SOURCE OF TRUTH for bout ordering. Returns ALL of
		// the bracket's matches (mapped with the same _round/_order/_side fields the
		// deck/next-up consume) sorted by (stage ASC, then match order ASC).
		function tnSequencedBouts(bd){
			var matches = (bd && bd.Matches) || [];
			var ms = matches.map(function(m){
				var ro = parseRoundOrder(m.Match);
				var round = m.Round || ro.round;
				var side = (m.BracketSide || '').toLowerCase();
				return Object.assign({}, m, {
					_round: parseInt(round, 10) || 0,
					// The API returns m.Match as a plain integer; the regex is only a fallback.
					_order: parseInt(m.Match, 10) || parseInt(ro.order, 10) || 0,
					_side:  side,
					_stage: tnBoutStage(side, round)
				});
			});
			ms.sort(function(a, b){
				if (a._stage !== b._stage) return a._stage - b._stage;
				return a._order - b._order;
			});
			return ms;
		}

		// Ready matches (no result, not void, both participants present) in true fought
		// order. A void match (annulled, two withdrawn fighters) is never fought: never NOW.
		function nextUnresolved(bd){
			return tnSequencedBouts(bd).filter(function(m){ return window.tnMatchRecordable(m); });
		}

		function participantLookup(bd){
			var map = {};
			(bd && bd.Participants || []).forEach(function(p){ map[p.ParticipantId] = p; });
			return map;
		}

		// ========================================================================
		// Track R2 · Bout List jump sheet
		// A scrollable list of EVERY bout from tnSequencedBouts(bd) (true fought
		// order — the SAME source of truth the deck uses), each row tagged with a
		// status derived from nextUnresolved(bd): index 0 = current (deck lead),
		// 1..2 = on-deck, rest of the ready set = upcoming, matches with an empty
		// participant slot = not-ready, matches with a Result = done. Tapping a
		// ready row jumps the deck to lead with that bout (tnDeckFocus) and closes
		// the sheet; done rows re-open the Record Result modal; not-ready rows are
		// inert. Rebuilt from the live bd on every open so it can never go stale.
		// ========================================================================

		// tnDeckFocus(matchId) — Bout-List contract: make `matchId` the deck's
		// current lead (NOW). The tapped bout may sit beyond the current 3-item
		// window, so we re-window nextUnresolved() to lead with it (pin tapped as
		// NOW, then the next canonical ready bouts) and re-render the deck, then
		// setLead to guarantee it is the full lead. Exposed on window so the sheet
		// (built outside this IIFE's render closures) can reach the live handle.
		window.tnDeckFocus = function(matchId){
			if (!isMobileView()) return;
			var bid = deckBid;
			if (!bid || !TnConfig.bracketData || !TnConfig.bracketData[bid]) return;
			var bd = TnConfig.bracketData[bid];
			var ready = nextUnresolved(bd);
			var lead = null, rest = [];
			ready.forEach(function(m){
				if (String(m.MatchId) === String(matchId)) lead = m;
				else rest.push(m);
			});
			if (!lead) return;                       // not a ready bout -> ignore
			var pMap = participantLookup(bd);
			renderNextUpDeck(bid, bd, pMap, [lead].concat(rest).slice(0, 3));
			if (deckHandle) deckHandle.setLead(matchId);
		};

		// Winner/loser names + bout score for a resolved match (done rows).
		function tnBoutListResult(m, pMap){
			var p1 = pMap[m.Participant1Id] || {};
			var p2 = pMap[m.Participant2Id] || {};
			var p1Name = m.Participant1Alias || p1.Alias || p1.Persona || '\u2014';
			var p2Name = m.Participant2Alias || p2.Alias || p2.Persona || '\u2014';
			var r = m.Result;
			var winName, loseName, verb = 'def.';
			var side = tnWinnerSide(r);
			if (side === 2) { winName = p2Name; loseName = p1Name; }
			else            { winName = p1Name; loseName = p2Name; }
			if (/forfeit/.test(r || ''))           verb = 'def. (FF)';
			else if (/disqualified/.test(r || '')) verb = 'def. (DQ)';
			else if (r === 'tie')                  verb = 'tied';
			// A bye has no opponent: say so instead of "def. —".
			if (!(parseInt(m.Participant1Id, 10) > 0) || !(parseInt(m.Participant2Id, 10) > 0)) {
				winName = (parseInt(m.Participant1Id, 10) > 0) ? p1Name : p2Name;
				return { winName: winName, loseName: '', verb: 'advanced (bye)', score: '' };
			}
			var score = '';
			try {
				var ba = (m.Bouts && m.Bouts !== '[]') ? JSON.parse(m.Bouts) : [];
				if (ba.length){
					var w1 = ba.filter(function(b){ return b === '1'; }).length;
					var w2 = ba.filter(function(b){ return b === '2'; }).length;
					var winW = (side === 2) ? w2 : w1;
					var loseW = (side === 2) ? w1 : w2;
					score = winW + '-' + loseW;
				}
			} catch(e){}
			return { winName: winName, loseName: loseName, verb: verb, score: score };
		}

		// Team member-count chip with roster tooltip (data-tip, never title=).
		function tnTeamChip(p){
			if (!p || !p.IsTeam || !p.Members || !p.Members.length) return '';
			var names = p.Members.map(function(m){ return tnEsc(m.Persona || ''); }).filter(Boolean).join(', ');
			return '<span class="tn-team-count-chip" data-tip="Team members: ' + names + '" aria-label="' + p.Members.length + ' team members"><i class="fas fa-users" aria-hidden="true"></i> ' + p.Members.length + '</span>';
		}

		// Seed pill + name (reusing the deck's seed lookup pattern).
		function tnPidShieldHTML(n){
				n = parseInt(n, 10) || 0;
				if (n <= 0) return '';
				return '<span class="tn-pid" data-tip="Player #' + n + ' — same number across every bracket">' + n + '</span>';
			}

			function tnBoutListName(name, seed, members){
			var pidn = (members && members.ParticipantNumber) ? parseInt(members.ParticipantNumber, 10) : 0;
				var shield = pidn ? tnPidShieldHTML(pidn) : '';
				var s = seed ? '<span class="tn-boutlist-seed" data-tip="Seed"><i class="fas fa-seedling tn-seedling"></i>' + parseInt(seed, 10) + '</span>' : '';
			var chip = (members && members.IsTeam) ? tnTeamChip(members) : '';
			return shield + s + tnEsc(name) + chip;
		}

		// Build (fresh, every open) the Bout List sheet overlay element from the
		// current bracket's bd. Returns the overlay; caller opens via TnMobile.sheet.
		function buildBoutListSheet(bid, bd){
			// A bye is not a bout: a round robin sits one fighter out each round (an
			// unrecorded one-sided row), and an elimination slot nobody will reach is a bye.
			var _blRR = !!(bd.Bracket && bd.Bracket.Method === 'round-robin');
			var all = tnSequencedBouts(bd).filter(function(m){
				var a = (parseInt(m.Participant1Id, 10) || 0) > 0, b = (parseInt(m.Participant2Id, 10) || 0) > 0;
				if (m.Result || a === b) return true;
				return !(_blRR || m.Slot1State === 'bye' || m.Slot2State === 'bye');
			});
			// `ready` is the unresolved subset of `all` — identical to
			// nextUnresolved(bd) (same filter, same order) but reuses the
			// already-computed `all` instead of re-sequencing.
			var readyIds = all.filter(function(m){ return window.tnMatchRecordable(m); }).map(function(m){ return String(m.MatchId); });
			var pMap = participantLookup(bd);

			var rows = all.map(function(m){
				var side = tnEsc(tnDeckSideLabel(m));
				var p1 = pMap[m.Participant1Id] || {};
				var p2 = pMap[m.Participant2Id] || {};
				var hasP1 = !!m.Participant1Id, hasP2 = !!m.Participant2Id;
				var status, glyph, statusPill = '', trailing = '', tappable = false;

				if (m.Result){
					status = 'done';
					glyph = '<i class="fas fa-check" aria-hidden="true"></i>';
					var res = tnBoutListResult(m, pMap);
					var namesHTML = '<span>' + tnEsc(res.winName) + '</span>' +
						'<span class="tn-boutlist-vs">' + res.verb + '</span>' +
						'<span>' + tnEsc(res.loseName) + '</span>';
					if (res.score) trailing = '<span class="tn-boutlist-scorepill" data-tip="Bout score (winner-loser)">' + tnEsc(res.score) + '</span>';
					tappable = true;                                    // re-open result
					return rowHTML(m, 'done', glyph, side, namesHTML, trailing, tappable);
				}

				if (m.Voided && m.Voided !== '0' && parseInt(m.Voided, 10) !== 0){
					// Void (annulled / two withdrawn fighters): listed, never fought.
					var vn1 = hasP1 ? tnEsc(m.Participant1Alias || p1.Alias || p1.Persona || '\u2014') : '\u2014';
					var vn2 = hasP2 ? tnEsc(m.Participant2Alias || p2.Alias || p2.Persona || '\u2014') : '\u2014';
					return rowHTML(m, 'notready', '<i class="fas fa-ban" aria-hidden="true"></i>', side,
						'<span>' + vn1 + '</span><span class="tn-boutlist-vs">vs</span><span>' + vn2 + '</span>',
						'<span class="tn-boutlist-statuspill" data-tip="This match does not count (a fighter withdrew with it annulled, or both withdrew).">Void</span>', false);
				}
				if (!hasP1 || !hasP2){
					status = 'notready';
					glyph = '<i class="far fa-circle" aria-hidden="true"></i>';
					var n1 = hasP1 ? tnBoutListName(m.Participant1Alias || p1.Alias || p1.Persona || '\u2014', p1.Seed, p1) : '<span class="tn-boutlist-tbd">TBD</span>';
					var n2 = hasP2 ? tnBoutListName(m.Participant2Alias || p2.Alias || p2.Persona || '\u2014', p2.Seed, p2) : '<span class="tn-boutlist-tbd">TBD</span>';
					var namesNR = '<span>' + n1 + '</span><span class="tn-boutlist-vs">vs</span><span>' + n2 + '</span>';
					return rowHTML(m, 'notready', glyph, side, namesNR, '', false);
				}

				// Ready (both participants, no result) — current / on-deck / upcoming.
				var idx = readyIds.indexOf(String(m.MatchId));
				if (idx === 0){ status = 'current'; glyph = '<i class="fas fa-play" aria-hidden="true"></i>'; statusPill = '<span class="tn-boutlist-statuspill">\u25cf Now</span>'; }
				else if (idx === 1 || idx === 2){ status = 'ondeck'; glyph = '<i class="far fa-clock" aria-hidden="true"></i>'; statusPill = '<span class="tn-boutlist-statuspill">On deck</span>'; }
				else { status = 'upcoming'; glyph = '<i class="far fa-clock" aria-hidden="true"></i>'; statusPill = '<span class="tn-boutlist-statuspill">Upcoming</span>'; }
				var rn1 = tnBoutListName(m.Participant1Alias || p1.Alias || p1.Persona || '\u2014', p1.Seed, p1);
				var rn2 = tnBoutListName(m.Participant2Alias || p2.Alias || p2.Persona || '\u2014', p2.Seed, p2);
				var namesR = '<span>' + rn1 + '</span><span class="tn-boutlist-vs">vs</span><span>' + rn2 + '</span>';
				return rowHTML(m, status, glyph, side, namesR, statusPill, true);
			}).join('');

			if (!rows) rows = '<div class="tn-boutlist-empty">No bouts in this bracket yet.</div>';

			var overlay = document.createElement('div');
			overlay.className = 'tn-overlay tn-sheet';
			overlay.innerHTML =
				'<div class="tn-modal-box tn-boutlist-box">' +
					'<div class="tn-modal-header">' +
						'<span class="tn-modal-title">Bout List <span class="tn-boutlist-count">' + all.length + ' bout' + (all.length === 1 ? '' : 's') + '</span></span>' +
						'<button type="button" class="tn-modal-close" aria-label="Close" data-tn-boutlist-close="1">&times;</button>' +
					'</div>' +
					'<div class="tn-modal-body">' +
						'<div class="tn-boutlist-list">' + rows + '</div>' +
					'</div>' +
				'</div>';

			// Close button.
			var closeBtn = overlay.querySelector('[data-tn-boutlist-close]');
			if (closeBtn) closeBtn.addEventListener('click', function(){ TnMobile.sheet.close(overlay); });

			// Row taps. Ready rows -> tnDeckFocus + close; done rows -> re-open
			// Record Result modal (after close so the sheet's teardown runs).
			overlay.querySelectorAll('.tn-boutlist-row[data-mid]').forEach(function(row){
				if (row.classList.contains('tn-boutlist-row--notready')) return;
				row.addEventListener('click', function(){
					var mid = row.getAttribute('data-mid');
					var st  = row.getAttribute('data-status');
					if (st === 'done'){
						TnMobile.sheet.close(overlay);
						var mo = (bd.Matches || []).find(function(mm){ return String(mm.MatchId) === String(mid); });
						if (mo && typeof window.tnOpenRecordResult === 'function'){
							if (mo.BracketId == null) mo.BracketId = bid; // ensure modal can resolve best-of/method
							window.tnOpenRecordResult(mo, pMap[mo.Participant1Id], pMap[mo.Participant2Id]);
						}
						return;
					}
					if (typeof window.tnDeckFocus === 'function') window.tnDeckFocus(mid);
					TnMobile.sheet.close(overlay);
				});
			});

			return overlay;
		}

		// Single Bout List row builder. status drives the modifier class + glyph
		// styling; tappable rows get role/tabindex for keyboard access.
		function rowHTML(m, status, glyph, side, namesHTML, trailing, tappable){
			var trailWrap = trailing ? '<span class="tn-boutlist-trail">' + trailing + '</span>' : '';
			return '<button type="button" class="tn-boutlist-row tn-boutlist-row--' + status + '"' +
				' data-mid="' + tnEsc(String(m.MatchId)) + '" data-status="' + status + '"' +
				(tappable ? '' : ' tabindex="-1" disabled') + '>' +
				'<span class="tn-boutlist-glyph">' + glyph + '</span>' +
				'<span class="tn-boutlist-side">' + side + '</span>' +
				'<span class="tn-boutlist-bout"><span class="tn-boutlist-names">' + namesHTML + '</span></span>' +
				trailWrap +
			'</button>';
		}

		// Open the Bout List for the current bracket. Rebuilds from live bd. On mobile
		// the bracket is the deck's (deckBid); on desktop (#56) the deck never mounts,
		// so fall back to the on-screen bracket from the viz selector. Reuses the SAME
		// buildBoutListSheet + tnSequencedBouts + status logic in both layouts. On
		// desktop it presents as a centered panel (TnMobile.sheet.open centers when not
		// mobile) and we add the backdrop/Esc dismissal that sheet.open only wires on mobile.
		function openBoutListSheet(){
			var bid = deckBid;
			if (!bid){ var bsel = $('tn-bv-bracket-select'); bid = bsel ? parseInt(bsel.value, 10) : 0; }
			if (!bid || !TnConfig.bracketData || !TnConfig.bracketData[bid]) return;
			var bd = TnConfig.bracketData[bid];
			if (!window.TnMobile || !TnMobile.sheet) return;
			var overlay = buildBoutListSheet(bid, bd);
			document.body.appendChild(overlay);
			void overlay.offsetWidth;                  // reflow for slide-up
			var isDesk = !isMobileView();
			function deskBackdrop(ev){ if (ev.target === overlay) TnMobile.sheet.close(overlay); }
			function deskKey(ev){ if (ev.key === 'Escape'){ ev.preventDefault(); TnMobile.sheet.close(overlay); } }
			TnMobile.sheet.open(overlay, { onDismiss: function(){
				if (isDesk){ overlay.removeEventListener('click', deskBackdrop); document.removeEventListener('keydown', deskKey); }
				if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
			}});
			if (isDesk){
				overlay.addEventListener('click', deskBackdrop);
				document.addEventListener('keydown', deskKey);
			}
			// Land on the current bout, not the top of a long list. The rect delta
			// is invariant under the sheet's slide-up transform; double rAF lets
			// layout settle first.
			requestAnimationFrame(function(){ requestAnimationFrame(function(){
				var body = overlay.querySelector('.tn-modal-body');
				var cur  = overlay.querySelector('.tn-boutlist-row--current');
				if (!body || !cur) return;
				var bodyRect = body.getBoundingClientRect(), curRect = cur.getBoundingClientRect();
				body.scrollTop += (curRect.top - bodyRect.top) - (body.clientHeight / 2) + (curRect.height / 2);
			}); });
		}

		function pipRowHTML(side, matchId, name){
			var bouts = trackState[matchId] || emptyBouts(activeBestOf);
			var row = '<div class="tn-nu-track-pips" data-side="' + side + '">';
			for (var i = 0; i < activeBestOf; i++){
				var cls = 'tn-bout-pip';
				if (bouts[i] === side) cls += ' tn-pip-win';
				else if (bouts[i] != null) cls += ' tn-pip-loss';
				row += '<button type="button" class="' + cls + '" data-side="' + side + '" data-idx="' + i + '" aria-label="Bout ' + (i + 1) + ': ' + name + ' won" aria-pressed="' + (bouts[i] === side) + '"></button>';
			}
			row += '</div>';
			return row;
		}

		function headLine(m, posLabel){
			var rn = m._side === 'tiebreaker' ? 'Tiebreaker' : tnRoundName(m.BracketId || activeBid, m._side || 'winners', m._round);
			return '<span class="tn-nu-pos-label ' + (posLabel === 'NOW' ? 'tn-nu-now' : 'tn-nu-deck') + '">' + posLabel + '</span>' +
				'<span class="tn-nu-match-num">' + tnEsc(rn) + ' &middot; Match ' + m._order + '</span>';
		}

		function quickCardHTML(m, pMap, posLabel){
			var p1 = pMap[m.Participant1Id] || {};
			var p2 = pMap[m.Participant2Id] || {};
			var p1Name = tnEsc(m.Participant1Alias || p1.Alias || p1.Persona || '—');
			var p2Name = tnEsc(m.Participant2Alias || p2.Alias || p2.Persona || '—');
			var p1Seed = p1.Seed ? '<span class="tn-nu-p-seed">' + parseInt(p1.Seed, 10) + '</span>' : '';
			var p2Seed = p2.Seed ? '<span class="tn-nu-p-seed">' + parseInt(p2.Seed, 10) + '</span>' : '';
			var p1Chip = tnTeamChip(p1);
			var p2Chip = tnTeamChip(p2);
			return (
				'<div class="tn-nu-card" data-mid="' + parseInt(m.MatchId, 10) + '">' +
					headLine(m, posLabel) +
					'<div class="tn-nu-body">' +
						'<div class="tn-nu-players"><span class="tn-nu-p">' + p1Seed + p1Name + p1Chip + '</span><span class="tn-nu-vs">vs</span><span class="tn-nu-p">' + p2Seed + p2Name + p2Chip + '</span></div>' +
					'</div>' +
					(TnConfig.canRecordResult
						? '<div class="tn-nu-actions">' +
							'<button class="tn-nu-btn tn-nu-btn-p1" data-mid="' + parseInt(m.MatchId, 10) + '" data-r="1-wins" data-tip="' + p1Name + ' wins">' + p1Name + ' wins</button>' +
							'<button class="tn-nu-btn tn-nu-btn-p2" data-mid="' + parseInt(m.MatchId, 10) + '" data-r="2-wins" data-tip="' + p2Name + ' wins">' + p2Name + ' wins</button>' +
							// Tie lives with forfeit/DQ behind "More" so the two winners are the only quick choices.
							'<button class="tn-nu-btn tn-nu-btn-more" data-mid="' + parseInt(m.MatchId, 10) + '" data-more="1" data-tip="' + ((window.tnMethodAllowsTie && window.tnMethodAllowsTie(activeMethod)) ? 'Tie, forfeit, DQ or bout scores' : 'Forfeit, DQ or bout scores') + '" data-tip-right>Other result\u2026</button>' +
						'</div>'
						: '') +
				'</div>'
			);
		}

		function trackCardHTML(m, pMap, posLabel){
			var p1 = pMap[m.Participant1Id] || {};
			var p2 = pMap[m.Participant2Id] || {};
			var p1Name = tnEsc(m.Participant1Alias || p1.Alias || p1.Persona || '—');
			var p2Name = tnEsc(m.Participant2Alias || p2.Alias || p2.Persona || '—');
			var p1Seed = p1.Seed ? '<span class="tn-nu-p-seed">' + parseInt(p1.Seed, 10) + '</span>' : '';
			var p2Seed = p2.Seed ? '<span class="tn-nu-p-seed">' + parseInt(p2.Seed, 10) + '</span>' : '';
			var p1Chip = tnTeamChip(p1);
			var p2Chip = tnTeamChip(p2);
			return (
				'<div class="tn-nu-card tn-nu-card-track" data-mid="' + parseInt(m.MatchId, 10) + '" data-p1-name="' + p1Name + '" data-p2-name="' + p2Name + '">' +
					headLine(m, posLabel) +
					'<div class="tn-nu-mini-name tn-nu-mini-name-1">' + p1Seed + '<span>' + p1Name + '</span>' + p1Chip + '</div>' +
					pipRowHTML('1', m.MatchId, p1Name) +
					'<span class="tn-nu-mini-vs">vs</span>' +
					pipRowHTML('2', m.MatchId, p2Name) +
					'<div class="tn-nu-mini-name tn-nu-mini-name-2">' + p2Seed + '<span>' + p2Name + '</span>' + p2Chip + '</div>' +
					(TnConfig.canRecordResult
						? '<button class="tn-nu-btn tn-nu-btn-end" data-mid="' + parseInt(m.MatchId, 10) + '" data-end="1">End</button>' +
						  '<button class="tn-nu-btn tn-nu-btn-more" data-mid="' + parseInt(m.MatchId, 10) + '" data-more="1" aria-label="Other result" data-tip="Forfeit, DQ or bout scores. Tap a pip to record a bout." data-tip-right>Other result\u2026</button>'
						: '') +
				'</div>'
			);
		}

		// Compact on-deck card for the mobile deck: a dense one-line row of
		// fighter names + seeds + a side label (R2W / R1L / GF / 3rd). Tapping it
		// is wired by the deck primitive (data-tn-deck-id) to promote-to-lead.
		function deckCompactHTML(m, pMap){
			var p1 = pMap[m.Participant1Id] || {};
			var p2 = pMap[m.Participant2Id] || {};
			var p1Name = tnEsc(m.Participant1Alias || p1.Alias || p1.Persona || '\u2014');
			var p2Name = tnEsc(m.Participant2Alias || p2.Alias || p2.Persona || '\u2014');
			var p1Seed = p1.Seed ? '<span class="tn-nu-p-seed">' + parseInt(p1.Seed, 10) + '</span>' : '';
			var p2Seed = p2.Seed ? '<span class="tn-nu-p-seed">' + parseInt(p2.Seed, 10) + '</span>' : '';
			var p1Chip = tnTeamChip(p1);
			var p2Chip = tnTeamChip(p2);
			return (
				'<div class="tn-deck-compact-row" data-mid="' + parseInt(m.MatchId, 10) + '">' +
					'<span class="tn-deck-compact-side">' + tnEsc(tnDeckSideLabel(m)) + '</span>' +
					'<span class="tn-deck-compact-vs"><span class="tn-deck-compact-p">' + p1Seed + p1Name + p1Chip + '</span>' +
					'<span class="tn-deck-compact-x">vs</span>' +
					'<span class="tn-deck-compact-p">' + p2Seed + p2Name + p2Chip + '</span></span>' +
				'</div>'
			);
		}

		function repaintCardPips(matchId){
			if (!nuHost) return;
			var card = nuHost.querySelector('.tn-nu-card-track[data-mid="' + matchId + '"]');
			if (!card) return;
			var bouts = trackState[matchId] || emptyBouts(activeBestOf);
			for (var i = 0; i < activeBestOf; i++){
				var pip1 = card.querySelector('.tn-nu-track-pips[data-side="1"] [data-idx="' + i + '"]');
				var pip2 = card.querySelector('.tn-nu-track-pips[data-side="2"] [data-idx="' + i + '"]');
				if (!pip1 || !pip2) continue;
				pip1.className = 'tn-bout-pip';
				pip2.className = 'tn-bout-pip';
				if (bouts[i] === '1'){ pip1.classList.add('tn-pip-win'); pip2.classList.add('tn-pip-loss'); }
				else if (bouts[i] === '2'){ pip2.classList.add('tn-pip-win'); pip1.classList.add('tn-pip-loss'); }
				pip1.setAttribute('aria-pressed', bouts[i] === '1');
				pip2.setAttribute('aria-pressed', bouts[i] === '2');
			}
			updateEndButton(matchId);
		}

		function updateEndButton(matchId){
			if (!nuHost) return;
			var card = nuHost.querySelector('.tn-nu-card-track[data-mid="' + matchId + '"]');
			if (!card) return;
			var btn = card.querySelector('.tn-nu-btn-end');
			if (!btn) return;
			var bouts = trackState[matchId] || [];
			var p1 = bouts.filter(function(b){ return b === '1'; }).length;
			var p2 = bouts.filter(function(b){ return b === '2'; }).length;
			var total = p1 + p2;
			if (total === 0){
				btn.classList.remove('tn-nu-btn-end-show', 'tn-nu-btn-end-tie');
				btn.textContent = 'End';
				return;
			}
			var p1Name = card.getAttribute('data-p1-name') || 'P1';
			var p2Name = card.getAttribute('data-p2-name') || 'P2';
			btn.classList.add('tn-nu-btn-end-show');
			if (p1 > p2){
				btn.classList.remove('tn-nu-btn-end-tie');
				btn.textContent = 'End · ' + p1Name + ' wins';
			} else if (p2 > p1){
				btn.classList.remove('tn-nu-btn-end-tie');
				btn.textContent = 'End · ' + p2Name + ' wins';
			} else if (window.tnMethodAllowsTie && window.tnMethodAllowsTie(activeMethod)) {
				btn.classList.add('tn-nu-btn-end-tie');
				btn.textContent = 'End · Tie';
			} else {
				// Elimination: a tie can't end the match — hide End until a side leads (#13).
				btn.classList.remove('tn-nu-btn-end-show', 'tn-nu-btn-end-tie');
				btn.textContent = 'End';
			}
		}

		function handleEndClick(ev){
			var btn = ev.target.closest('.tn-nu-btn-end');
			if (!btn) return;
			ev.preventDefault();
			ev.stopPropagation();
			var matchId = btn.getAttribute('data-mid');
			if (!matchId) return;
			var bouts = trackState[matchId] || [];
			var p1 = bouts.filter(function(b){ return b === '1'; }).length;
			var p2 = bouts.filter(function(b){ return b === '2'; }).length;
			if (p1 + p2 === 0) return;
			// #13: never commit a tie in an elimination format — it strands the match.
			if (p1 === p2 && !(window.tnMethodAllowsTie && window.tnMethodAllowsTie(activeMethod))) return;
			cancelPendingCommit(matchId);
			var result = p1 > p2 ? '1-wins' : (p2 > p1 ? '2-wins' : 'tie');
			submitWithBouts(matchId, result);
		}

		// #51: a short toast-based undo window before an auto-detected result actually
		// commits, mirroring the Record Result modal's brief countdown. Reaching majority
		// on a pip click no longer commits instantly with no way back.
		// matchId -> { timer, bid, result, hide }. The bracket is kept with it: the reeve may
		// have moved to another bracket by the time the countdown ends.
		var _pendingCommit = Object.create(null);
		function shownBid(){ var s = $('tn-bv-bracket-select'); return deckBid || (s ? parseInt(s.value, 10) || 0 : 0); }
		function cancelPendingCommit(matchId){
			var p = _pendingCommit[matchId];
			if (!p) return;
			clearTimeout(p.timer);
			delete _pendingCommit[matchId];
			if (p.hide) p.hide();
		}
		function cancelAllPending(){ Object.keys(_pendingCommit).forEach(cancelPendingCommit); }
		function commitWithUndo(matchId, result){
			cancelPendingCommit(matchId);
			var card = nuHost && nuHost.querySelector('.tn-nu-card-track[data-mid="' + matchId + '"]');
			var winnerLabel = 'a tie';
			if (result === '1-wins') winnerLabel = ((card && card.getAttribute('data-p1-name')) || 'P1') + ' wins';
			else if (result === '2-wins') winnerLabel = ((card && card.getAttribute('data-p2-name')) || 'P2') + ' wins';
			var p = _pendingCommit[matchId] = { bid: shownBid(), result: result };
			p.timer = setTimeout(function(){
				delete _pendingCommit[matchId];
				submitWithBouts(matchId, result, true, p.bid); // #35: pre-commit undo already shown
			}, 2500);
			if (window.tnToast) p.hide = window.tnToast('Recording ' + winnerLabel + '… tap to cancel', 2500, { onClick: function(){ cancelPendingCommit(matchId); } });
		}

		function evaluateMajority(matchId){
			// The pips changed: a countdown started by the old score no longer applies.
			cancelPendingCommit(matchId);
			var bouts = trackState[matchId] || [];
			var p1 = bouts.filter(function(b){ return b === '1'; }).length;
			var p2 = bouts.filter(function(b){ return b === '2'; }).length;
			var total = p1 + p2;
			var remaining = activeBestOf - total;
			var allowTie = !!(window.tnMethodAllowsTie && window.tnMethodAllowsTie(activeMethod));
			var decided = null;
			if (p1 > p2 && (p1 - p2) > remaining) decided = '1-wins';
			else if (p2 > p1 && (p2 - p1) > remaining) decided = '2-wins';
			// #13: only auto-resolve an even split as a tie where a tie is legal; in
			// elimination the organizer must add a decider bout instead.
			else if (total >= activeBestOf) decided = (p1 > p2) ? '1-wins' : (p2 > p1 ? '2-wins' : (allowTie ? 'tie' : null));
			if (decided) commitWithUndo(matchId, decided);
		}

		function submitWithBouts(matchId, result, skipUndoToast, forBid){
			var bouts = trackState[matchId] || [];
			// Preserve a snapshot; do NOT delete trackState until the server
			// confirms — a failed save would otherwise lose the bout pips.
			var savedBouts = bouts.slice();
			var compact = bouts.filter(function(b){ return b !== null; });
			var actionId = window.tnNewActionId ? window.tnNewActionId() : '';
			if (window.tnRegisterAction) window.tnRegisterAction(actionId);
			if (window.tnCollabNudge) window.tnCollabNudge();
			var fd = new FormData();
			fd.append('Result', result);
			fd.append('Score', '');
			fd.append('Bouts', JSON.stringify(compact));
			fd.append('ActionId', actionId);
			// The fighters on the card: refused (stale) if the match changed on another device.
			var _dkBid = forBid || shownBid();
			var _dkM = (_dkBid && TnConfig.bracketData[_dkBid] && TnConfig.bracketData[_dkBid].Matches || []).find(function(mm){ return String(mm.MatchId) === String(matchId); });
			if (_dkM) { fd.append('Participant1Id', parseInt(_dkM.Participant1Id, 10) || 0); fd.append('Participant2Id', parseInt(_dkM.Participant2Id, 10) || 0); }
			// #32: surface WHY the save failed. Pass the server's error (or the
			// desktop concurrent-edit copy) so the organizer isn't left with only a
			// red flash and no reason.
			function restoreBouts(reason){
				trackState[matchId] = savedBouts;
				repaintCardPips(matchId);
				if (nuHost){
					var card = nuHost.querySelector('.tn-nu-card-track[data-mid="' + matchId + '"]');
					if (card){ card.classList.add('tn-nu-card-error'); setTimeout(function(){ card.classList.remove('tn-nu-card-error'); }, 1200); }
				}
				if (window.tnToast) window.tnToast(reason || 'Not saved — it may have just been recorded by someone else.');
			}
			fetch(TnConfig.uir + 'TournamentAjax/match/' + matchId + '/' + TnConfig.tournamentId, { method:'POST', body: fd })
				.then(function(r){ return r.json(); })
				.then(function(d){
					if (d && d.status === 0){
						if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
						delete trackState[matchId];
						refreshBracket(_dkBid);
						// settled: a fighter here had withdrawn; the server settled the match itself.
						if (d.settled) { window.tnToast(d.settled, 8000); skipUndoToast = true; }
						// The toast below runs the shared post-result hook; when it is
						// skipped (#51 auto-commit), run the hook directly.
						if (skipUndoToast && window.tnAfterResultRecorded) window.tnAfterResultRecorded(_dkBid);
						// #35: offer a tap-to-undo (unless the auto-commit path already
						// showed its own pre-commit undo window, #51).
						if (!skipUndoToast && window.tnResultRecordedToast) window.tnResultRecordedToast(matchId, _dkBid);
					} else {
						if (window.tnUnregisterAction) window.tnUnregisterAction(actionId);
						if (d && d.stale) { delete trackState[matchId]; window.tnHandleStaleResult(d, _dkBid); return; }
						restoreBouts(d && d.error ? d.error : null);
					}
				})
				.catch(function(){ restoreBouts(window.tnLostText('the result may or may not have saved')); window.tnResync({ bids: _dkBid }); });
		}

		function refreshBracket(bid){
			if (!bid || !TnConfig.bracketData[bid]) return;
			var tid = TnConfig.tournamentId;
			var _rt = window.tnBvReqBegin ? window.tnBvReqBegin(bid) : 0;
			Promise.all([
				fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/matches').then(function(r){ return r.json(); }),
				fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/brackets').then(function(r){ return r.json(); })
			]).then(function(results){
				var md = results[0], bd = results[1];
				var _rtCur = !window.tnBvReqCurrent || window.tnBvReqCurrent(bid, _rt); // a newer fetch of this bracket writes + paints
				if (_rtCur && md && md.status === 0) TnConfig.bracketData[bid].Matches = md.matches;
				if (_rtCur && bd && bd.status === 0 && bd.brackets && TnConfig.bracketData[bid]){
					var br = bd.brackets.find(function(b){ return parseInt(b.BracketId) === parseInt(bid); });
					if (br) TnConfig.bracketData[bid].Bracket = br;
				}
				if (!_rtCur || bid !== shownBid()){
					// superseded (the newer fetch paints), or the reeve is on another bracket now
				} else if (typeof window.tnRenderBracketViz === 'function'){
					window.tnRenderBracketViz(bid);
				} else {
					window.tnRenderNextUp(bid);
				}
			}).catch(function(err){ console.warn('[tn] refresh failed', err); if (window.tnShowStaleWarning) tnShowStaleWarning(); });
		}

		function handlePipClick(ev){
			var pip = ev.target.closest('.tn-bout-pip');
			if (!pip) return;
			ev.preventDefault();
			ev.stopPropagation();
			var card = pip.closest('.tn-nu-card-track');
			if (!card) return;
			var matchId = card.getAttribute('data-mid');
			if (!matchId) return;
			var side = pip.getAttribute('data-side');
			var idx = parseInt(pip.getAttribute('data-idx'), 10);
			var bouts = trackState[matchId] || (trackState[matchId] = emptyBouts(activeBestOf));
			bouts[idx] = (bouts[idx] === side) ? null : side;
			repaintCardPips(matchId);
			evaluateMajority(matchId);
		}

		function bindQuickButtons(bd, pMap){
			nuHost.querySelectorAll('.tn-nu-btn').forEach(function(btn){
				btn.addEventListener('click', function(ev){
					ev.preventDefault();
					var mid = btn.getAttribute('data-mid');
					if (btn.getAttribute('data-more') === '1'){
						var matchObj = (bd.Matches || []).find(function(mm){ return String(mm.MatchId) === String(mid); });
						if (matchObj){
							var p1 = pMap[matchObj.Participant1Id];
							var p2 = pMap[matchObj.Participant2Id];
							if (typeof window.tnOpenRecordResult === 'function') window.tnOpenRecordResult(matchObj, p1, p2);
						}
						return;
					}
					var r = btn.getAttribute('data-r');
					if (typeof window.tnSubmitQuickResult === 'function'){
						window.tnSubmitQuickResult(mid, r, ev);
					}
				});
			});
		}

		function bindToggle(bracketId){
			nuHost.querySelectorAll('.tn-nu-toggle-btn').forEach(function(btn){
				btn.addEventListener('click', function(){
					var newMode = btn.getAttribute('data-mode');
					if (newMode === mode) return;
					mode = newMode;
					// Clear any partial pip state when leaving track mode so
					// we never half-commit a prior click path.
					cancelAllPending();
					trackState = Object.create(null);
					try { localStorage.setItem(MODE_KEY, mode); } catch(e){}
					window.tnRenderNextUp(bracketId);
				});
			});
		}

		window.tnRenderNextUp = function(bracketId){
			nuHost = nuHost || $('tn-nextup');
			if (!nuHost) return;
			// Result-entry tool: hidden entirely from spectators / non-result-recorders.
			if (!TnConfig.canRecordResult) { destroyDeck(); nuHost.innerHTML = ''; return; }
			var bid = parseInt(bracketId, 10);
			if (!bid || !TnConfig.bracketData || !TnConfig.bracketData[bid]){
				destroyDeck(); nuHost.innerHTML = '';
				return;
			}
			var bd = TnConfig.bracketData[bid];
			var method = (bd.Bracket && bd.Bracket.Method) || '';
			// Ironman fights are recorded on the Run view's pad (a tile per fighter on each
			// ring), on phones too; points brackets have no matches. Nothing is "next up".
			if (method === 'ironman' || method === 'points'){ destroyDeck(); nuHost.innerHTML = ''; return; }
			var status = (bd.Bracket && bd.Bracket.Status) || '';
			if (status === 'setup' || status === 'complete' || status === 'finalized'){
				destroyDeck(); nuHost.innerHTML = '';
				return;
			}
			activeBestOf = bestOfForBracket(bd);
			activeMethod = method;
			activeBid = parseInt(bracketId, 10) || 0;
			var unresolved = nextUnresolved(bd);
			// Purge track state for matches that no longer exist in the queue.
			Object.keys(trackState).forEach(function(mid){
				if (!unresolved.some(function(m){ return String(m.MatchId) === String(mid); })){
					delete trackState[mid];
				}
			});

			var toggleHTML =
				'<div class="tn-nu-toggle" role="tablist" aria-label="Next Up mode">' +
					'<button class="tn-nu-toggle-btn' + (mode === 'quick' ? ' tn-nu-toggle-on' : '') + '" data-mode="quick" role="tab" aria-selected="' + (mode === 'quick') + '" data-tip="One tap records the winner of the whole match.">Quick Win</button>' +
					'<button class="tn-nu-toggle-btn' + (mode === 'track' ? ' tn-nu-toggle-on' : '') + '" data-mode="track" role="tab" aria-selected="' + (mode === 'track') + '" data-tip="Tap a pip after each bout; the match records itself once someone has won the majority." data-tip-right>Track Fights</button>' +
				'</div>' +
				'<span class="tn-nu-modehint">' + (mode === 'track' ? 'Track Fights: tap a pip after each bout; the match records when someone wins the majority.' : 'Quick Win: one tap records who won the match.') + '</span>';

			if (!unresolved.length){
				destroyDeck();
				nuHost.innerHTML =
					'<div class="tn-nu-wrap"><div class="tn-nu-header">' +
					'<span class="tn-nu-title">Next up</span>' +
					'<span class="tn-nu-sub">&mdash; all ready matches are recorded. Waiting on later rounds.</span>' +
					toggleHTML +
					'</div></div>';
				bindToggle(bid);
				return;
			}

			var pMap = participantLookup(bd);
			var cardFn = (mode === 'track') ? trackCardHTML : quickCardHTML;

			// ---- Mobile: swipeable Match Deck -------------------------------
			// current fight (full) + next 2 on-deck (compact), windowed HERE to 3.
			if (isMobileView() && window.TnMobile && TnMobile.deck){
				renderNextUpDeck(bid, bd, pMap, unresolved.slice(0, 3));
				return;
			}
			// Leaving mobile (or never mobile): make sure no stale deck lingers.
			destroyDeck();

			var show = unresolved.slice(0, 2);
			var labels = ['NOW', 'ON DECK'];

			// #56: expose the same scrollable, status-tagged bout queue the mobile deck
			// has, reachable from the desktop Next-Up strip. Reuses buildBoutListSheet.
			var boutListBtn = '<button type="button" class="tn-boutlist-trigger" data-tn-boutlist-open="1" aria-label="Open bout list"><i class="fas fa-list" aria-hidden="true"></i> List</button>';
			nuHost.innerHTML =
				'<div class="tn-nu-wrap">' +
					'<div class="tn-nu-header">' +
						'<span class="tn-nu-title">Next up</span>' +
						'<span class="tn-nu-sub">&mdash; updates after each result</span>' +
						boutListBtn +
						toggleHTML +
					'</div>' +
					'<div class="tn-nu-grid">' +
						show.map(function(m, i){ return cardFn(m, pMap, labels[i]); }).join('') +
					'</div>' +
				'</div>';

			bindToggle(bid);
			var _blBtn = nuHost.querySelector('[data-tn-boutlist-open]');
			if (_blBtn) _blBtn.addEventListener('click', function(ev){ ev.preventDefault(); openBoutListSheet(); });
			bindNuCardHandlers(bid, bd, pMap);
		};

		// Wire the per-card recording handlers (pips / End / ⋯ more / quick-win
		// buttons) on whatever .tn-nu-card markup is currently inside nuHost.
		// Shared by the desktop grid render AND the mobile deck render — the deck
		// mounts its FULL card into nuHost (same data-mid scoping), so the exact
		// same handlers and the exact same submit path apply in both layouts.
		function bindNuCardHandlers(bid, bd, pMap){
			if (!nuHost) return;
			if (mode === 'track'){
				nuHost.querySelectorAll('.tn-nu-card-track .tn-bout-pip').forEach(function(pip){
					pip.addEventListener('click', handlePipClick);
				});
				// End buttons — early-finish commit per card
				nuHost.querySelectorAll('.tn-nu-card-track .tn-nu-btn-end').forEach(function(btn){
					btn.addEventListener('click', handleEndClick);
				});
				// The ⋯ more button still works in track mode
				nuHost.querySelectorAll('.tn-nu-card-track .tn-nu-btn[data-more="1"]').forEach(function(btn){
					btn.addEventListener('click', function(ev){
						ev.preventDefault();
						var mid = btn.getAttribute('data-mid');
						var matchObj = (bd.Matches || []).find(function(mm){ return String(mm.MatchId) === String(mid); });
						if (matchObj){
							var p1 = pMap[matchObj.Participant1Id];
							var p2 = pMap[matchObj.Participant2Id];
							if (typeof window.tnOpenRecordResult === 'function') window.tnOpenRecordResult(matchObj, p1, p2);
						}
					});
				});
				// Seed button visibility for any pre-existing pip state (e.g. after a refresh preserves trackState)
				nuHost.querySelectorAll('.tn-nu-card-track').forEach(function(card){
					updateEndButton(card.getAttribute('data-mid'));
				});
			} else {
				bindQuickButtons(bd, pMap);
			}
		}

		// Live data the mounted deck's render closures read. Updated on every
		// renderNextUpDeck() call so deckHandle.update() re-renders with current
		// participants without needing a remount. deckMode tracks the Quick/Track
		// mode the deck was mounted with — a mode flip forces a remount.
		var deckBd = null, deckPMap = null, deckMode = null;

		// Mount-or-update the mobile Match Deck. items = pre-sliced window (current
		// + next 2). A Quick/Track toggle header (same markup + bindToggle as
		// desktop) sits above a #tn-deck-host child of nuHost; the deck mounts INTO
		// that child. Because the host stays a descendant of nuHost, every existing
		// nuHost.querySelector('.tn-nu-card-track[data-mid=...]') (repaintCardPips,
		// updateEndButton, the pip/End/more bindings) keeps matching. The FULL lead
		// card reuses the SAME builder as desktop (quickCardHTML / trackCardHTML),
		// so recording, bout pips and the submit path are byte-identical; compact
		// cards use deckCompactHTML.
		function renderNextUpDeck(bid, bd, pMap, items){
			deckBd = bd; deckPMap = pMap;
			var deckItems = items.map(function(m){ return Object.assign({ id: m.MatchId }, m); });

			// Re-bind the per-card recording handlers + repaint pips after each deck
			// (re)render. The deck rebuilds DOM on mount / setLead / update, so the
			// FULL card's pip/End/more/quick listeners must be re-attached.
			function afterRender(){
				if (deckBd && deckPMap) bindNuCardHandlers(deckBid, deckBd, deckPMap);
			}

			// Same bracket AND same mode -> just refresh the deck (preserves lead).
			var host = $('tn-deck-host');
			if (deckHandle && host && deckBid === bid && deckMode === mode){
				deckHandle.update(deckItems);
				afterRender();
				return;
			}

			// Fresh mount (first time / bracket changed / mode toggled). Render the
			// mode toggle header + an empty deck host, then mount the deck into it.
			destroyDeck();
			deckBid = bid;
			deckMode = mode;
			var toggleHTML =
				'<div class="tn-nu-toggle" role="tablist" aria-label="Next Up mode">' +
					'<button class="tn-nu-toggle-btn' + (mode === 'quick' ? ' tn-nu-toggle-on' : '') + '" data-mode="quick" role="tab" aria-selected="' + (mode === 'quick') + '" data-tip="One tap records the winner of the whole match.">Quick Win</button>' +
					'<button class="tn-nu-toggle-btn' + (mode === 'track' ? ' tn-nu-toggle-on' : '') + '" data-mode="track" role="tab" aria-selected="' + (mode === 'track') + '" data-tip="Tap a pip after each bout; the match records itself once someone has won the majority." data-tip-right>Track Fights</button>' +
				'</div>' +
				'<span class="tn-nu-modehint">' + (mode === 'track' ? 'Track Fights: tap a pip after each bout; the match records when someone wins the majority.' : 'Quick Win: one tap records who won the match.') + '</span>';
			// Bout List pill — mobile-only "where am I" jump sheet trigger.
			var boutListBtn = '<button type="button" class="tn-boutlist-trigger" data-tn-boutlist-open="1" aria-label="Open bout list"><i class="fas fa-list" aria-hidden="true"></i> List</button>';
			nuHost.innerHTML =
				'<div class="tn-nu-wrap">' +
					'<div class="tn-nu-header"><span class="tn-nu-title">Next up</span>' +
					'<span class="tn-nu-sub">&mdash; swipe for on-deck</span>' + boutListBtn + toggleHTML + '</div>' +
					'<div id="tn-deck-host"></div>' +
				'</div>';
			bindToggle(bid);
			var blBtn = nuHost.querySelector('[data-tn-boutlist-open]');
			if (blBtn) blBtn.addEventListener('click', function(ev){ ev.preventDefault(); openBoutListSheet(); });
			host = $('tn-deck-host');
			deckHandle = TnMobile.deck.mount(host, {
				items: deckItems,
				renderFull: function(item){
					var fn = (deckMode === 'track') ? trackCardHTML : quickCardHTML;
					return fn(item, deckPMap || pMap, 'NOW');
				},
				renderCompact: function(item){
					return deckCompactHTML(item, deckPMap || pMap);
				},
				// Fires on swipe / tap-to-promote (lead actually moved) — re-bind so
				// the newly-promoted full card's recording handlers work.
				onLeadChange: function(){ afterRender(); }
			});
			afterRender();
		}

		// Wrap the base bracket viz renderer so Next-Up repaints on every
		// refresh (initial render + every match submit).
		(function wrapRender(){
			function attempt(){
				if (typeof window.tnRenderBracketViz !== 'function'){
					setTimeout(attempt, 60); return;
				}
				var original = window.tnRenderBracketViz;
				window.tnRenderBracketViz = function(bid){
					var ret = original.apply(this, arguments);
					try { window.tnRenderNextUp(bid); } catch(e){ console.warn('[tn-nextup] render failed', e); }
					return ret;
				};
				var sel = $('tn-bv-bracket-select');
				if (sel && sel.value) window.tnRenderNextUp(parseInt(sel.value, 10));
			}
			if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', attempt);
			else attempt();
		})();

		// Switch Next-Up between the desktop grid and the mobile Match Deck when
		// the view mode flips. tnRenderNextUp re-enters the correct branch:
		// mobile -> mount/refresh the deck; desktop -> destroyDeck() then the grid.
		// We re-render against the currently selected bracket.
		(function bindViewModeSwitch(){
			var root = document.getElementById('tn-root');
			if (!root) return;
			root.addEventListener('tn:viewmodechange', function(){
				var sel = $('tn-bv-bracket-select');
				if (sel && sel.value){
					try { window.tnRenderNextUp(parseInt(sel.value, 10)); }
					catch(e){ console.warn('[tn-nextup] viewmode re-render failed', e); }
				}
			});
		})();
	})();

	// ================================================================
	// TASK 13 · Pip majority → soft auto-commit
	// The Record Result modal already mirrors pip state to the result
	// dropdown. What it does not do is save without a button click.
	// When one fighter reaches mathematical majority (3+ of 5, or any
	// state where the other side can no longer tie), we start a 2s
	// visible countdown and auto-click the submit button. Any pip
	// click or a modal close cancels.
	// ================================================================
	(function(){
		var rrOverlay  = $('tn-recordresult-overlay');
		var scoreEl    = $('tn-rr-bout-score');
		if (!rrOverlay || !scoreEl) return;

		var commitTimer = null;
		var countdownTimer = null;

		function countWins(side){
			return document.querySelectorAll('#tn-rr-pips-' + side + ' .tn-pip-win').length;
		}

		function cancelCommit(){
			if (commitTimer){ clearTimeout(commitTimer); commitTimer = null; }
			if (countdownTimer){ clearInterval(countdownTimer); countdownTimer = null; }
			if (scoreEl.dataset.tnAutocommit === '1'){
				scoreEl.dataset.tnAutocommit = '';
				scoreEl.style.color = '';
				// let renderPips / updateScoreDisplay repaint naturally on the next click
			}
		}

		var commitSide = 0;
		function startCommit(winnerLabel, side){
			cancelCommit();
			commitSide = side || 0;
			scoreEl.dataset.tnAutocommit = '1';
			scoreEl.style.color = '#276749';
			var remaining = 2;
			// Build stable DOM ONCE so the cancel link doesn't race user clicks.
			scoreEl.innerHTML = '';
			var winStrong = document.createElement('strong');
			winStrong.textContent = winnerLabel;
			scoreEl.appendChild(winStrong);
			scoreEl.appendChild(document.createTextNode(' · saving in '));
			var numSpan = document.createElement('span');
			numSpan.className = 'tn-rr-countdown-num';
			numSpan.textContent = String(remaining);
			scoreEl.appendChild(numSpan);
			scoreEl.appendChild(document.createTextNode('s · '));
			var cancelLink = document.createElement('a');
			cancelLink.href = '#';
			cancelLink.id = 'tn-rr-cancel-commit';
			cancelLink.style.color = '#e53e3e';
			cancelLink.style.textDecoration = 'underline';
			cancelLink.textContent = 'cancel';
			cancelLink.addEventListener('click', function(e){ e.preventDefault(); cancelCommit(); });
			scoreEl.appendChild(cancelLink);
			countdownTimer = setInterval(function(){
				remaining--;
				if (remaining <= 0){ clearInterval(countdownTimer); countdownTimer = null; return; }
				numSpan.textContent = String(remaining);
			}, 1000);
			commitTimer = setTimeout(function(){
				commitTimer = null;
				scoreEl.dataset.tnAutocommit = '';
				scoreEl.style.color = '';
				// Abort if modal was closed mid-countdown.
				if (!rrOverlay.classList.contains('tn-open')) return;
				var sb = $('tn-recordresult-submit');
				if (sb && !sb.disabled) sb.click();
			}, 2000);
		}

		function evaluate(){
			var p1 = countWins(1);
			var p2 = countWins(2);
			var total = p1 + p2;
			if (total === 0){ cancelCommit(); return; }
			// Effective best-of is stashed on the overlay by tnOpenRecordResult.
			var bestOf = parseInt(rrOverlay.getAttribute('data-best-of') || '5', 10);
			if ([1,3,5,7,9].indexOf(bestOf) === -1) bestOf = 5;
			var remaining = bestOf - total;
			if (p1 > p2 && (p1 - p2) > remaining){
				var n1 = $('tn-rr-p1-name') ? $('tn-rr-p1-name').textContent : 'Player 1';
				startCommit(n1 + ' wins', 1);
			} else if (p2 > p1 && (p2 - p1) > remaining){
				var n2 = $('tn-rr-p2-name') ? $('tn-rr-p2-name').textContent : 'Player 2';
				startCommit(n2 + ' wins', 2);
			} else {
				cancelCommit();
			}
		}

		// Piggyback on pip clicks: the existing click handler fires first
		// (it was attached with addEventListener during IIFE init), then
		// our bubble-phase listener reads the freshly-painted pip classes.
		['tn-rr-pips-1','tn-rr-pips-2'].forEach(function(id){
			var el = $(id);
			if (!el) return;
			el.addEventListener('click', function(){
				setTimeout(evaluate, 0); // after existing handler completes
			});
		});

		// The reeve picks a different result by hand (winner button or the Other result
		// select) while the countdown runs: stop it and show the bout score again, so the
		// line never says "F4 wins, saving" beside a different selection.
		function onManualPick(){
			if (scoreEl.dataset.tnAutocommit !== '1') return;
			var sel = $('tn-rr-result');
			if (sel && sel.value === commitSide + '-wins') return;
			cancelCommit();
			var a = countWins(1), b = countWins(2);
			scoreEl.textContent = (a + b > 0) ? (a + ' \u2013 ' + b) : '';
		}
		rrOverlay.querySelectorAll('.tn-win').forEach(function(b){ b.addEventListener('click', function(){ setTimeout(onManualPick, 0); }); });
		var _rrSel = $('tn-rr-result');
		if (_rrSel) _rrSel.addEventListener('change', function(){ setTimeout(onManualPick, 0); });

		// Closing the modal cancels any pending commit
		var mo = new MutationObserver(function(){
			if (!rrOverlay.classList.contains('tn-open')) cancelCommit();
		});
		mo.observe(rrOverlay, { attributes: true, attributeFilter: ['class'] });
	})();

	// Regenerate: the server checks, clears and draws in one transaction, so a refusal
	// leaves the recorded results as they were. `onError` runs before the message (lets
	// the caller re-enable its armed button).
	window.tnRegenFetch = function(bid, tid, onError){
		var fd = new FormData();
		fd.append('BracketId', bid);
		var actionId = window.tnTagAction(fd);
		if (window.tnCollabNudge) window.tnCollabNudge();
		fetch(TnConfig.uir + 'TournamentAjax/tournament/' + tid + '/regenerate', { method: 'POST', body: fd })
			.then(function(r){ return r.json(); })
			.then(function(d){
				if (!d || d.status !== 0) { var _ge = new Error((d && d.error) || 'please try again.'); _ge.tnServer = true; throw _ge; }
				window.location.reload();
			})
			.catch(function(err){
				if (typeof onError === 'function') onError(err);
				if (err && err.tnServer) {
					window.tnUnregisterAction(actionId);
					window.tnToast('Not regenerated, and nothing was changed: ' + err.message, 6000);
				} else window.tnLost('the bracket may or may not have been regenerated', { bids: bid });
			});
	};

	// ================================================================
	// TASK 12 · UNDO-TOAST Re-generate
	// Clicking Re-generate arms a 4s countdown on the button itself.
	// At the end of the countdown it commits automatically. Clicking
	// the explicit "cancel" link inside the button during the
	// countdown aborts. Clicking the body of the button again while
	// armed is a no-op (the countdown is already doing the work).
	// Click-anywhere-else does not cancel — only the explicit cancel.
	// ================================================================
	(function(){
		var armedBtn = null;
		var tickTimer = null;
		var armedOriginal = null;

		function disarm(){
			if (!armedBtn) return;
			armedBtn.innerHTML = armedOriginal;
			armedBtn.classList.remove('tn-btn-danger');
			armedBtn.classList.add('tn-btn-primary');
			armedBtn.removeAttribute('data-armed');
			armedBtn.removeAttribute('aria-live');
			armedBtn = null;
			armedOriginal = null;
			if (tickTimer){ clearTimeout(tickTimer); tickTimer = null; }
		}

		function commit(bid, tid){
			// Capture the button before disarm() clears the reference, then
			// disable it so a double-click can't fire a second clear+generate.
			var cBtn = armedBtn;
			disarm();
			if (cBtn) cBtn.disabled = true;
			// Shared clear+generate chain; on error re-enable the armed button.
			window.tnRegenFetch(bid, tid, function(){ if (cBtn) cBtn.disabled = false; });
		}

		// Mobile path: a styled confirm sheet calls this directly (no armed
		// button, no countdown). Same clear+generate commit chain as desktop's
		// auto-commit (see commit() above); only the countdown UI is bypassed on touch.
		window.tnRegenCommit = function(bid, tid){
			window.tnRegenFetch(bid, tid);
		};

		window.tnRegenArm = function(btn, ev){
			if (ev) { ev.preventDefault(); ev.stopPropagation(); }
			if (!btn) return false;
			var bid = parseInt(btn.getAttribute('data-bid'), 10);
			var tid = parseInt(btn.getAttribute('data-tid'), 10);
			var n   = parseInt(btn.getAttribute('data-match-count'), 10) || 0;
			var unit = btn.getAttribute('data-match-unit') === 'fight' ? 'fight' : 'match';

			// Second click while armed. The "cancel" link disarms; a click anywhere
			// else on the armed button is the explicit confirmation that commits the
			// destructive wipe. We NEVER auto-commit on a timer (#50).
			if (btn.getAttribute('data-armed') === '1'){
				if (ev && ev.target && ev.target.closest('.tn-regen-cancel')){
					disarm();
				} else {
					commit(bid, tid);
				}
				return false;
			}

			// First click — arm + require an explicit second click to confirm. The
			// countdown counts down to CANCEL (auto-disarm), never to a commit.
			if (armedBtn && armedBtn !== btn) disarm();
			armedBtn = btn;
			armedOriginal = btn.innerHTML;
			btn.classList.remove('tn-btn-primary');
			btn.classList.add('tn-btn-danger');
			btn.setAttribute('data-armed', '1');
			btn.setAttribute('aria-live', 'assertive');
			var remaining = 4;
			function render(){
				btn.innerHTML =
					'<i class="fas fa-exclamation-triangle"></i> ' +
					'Click again to wipe ' + n + ' ' + unit + (n===1?'':(unit==='match'?'es':'s')) + ' — cancels in ' + remaining + 's ' +
					'<span class="tn-regen-cancel" style="text-decoration:underline;margin-left:10px;font-weight:700;cursor:pointer">cancel</span>';
			}
			render();
			var tick = function(){
				remaining--;
				if (remaining <= 0){ disarm(); return; }
				render();
				tickTimer = setTimeout(tick, 1000);
			};
			tickTimer = setTimeout(tick, 1000);
			return false;
		};
	})();

	var _bulkBtn = $('tn-bulkadd-submit');
	if (_bulkBtn) _bulkBtn.addEventListener('click', function(){
		var text = $('tn-bulkadd-text').value || '';
		var bid  = $('tn-bulkadd-bracket-id').value;
		var tid  = $('tn-bulkadd-tournament-id').value;
		var fb   = $('tn-bulkadd-feedback');
		var prog = $('tn-bulkadd-progress');
		var lines = text.split(/\r?\n/).map(function(l){ return l.trim(); }).filter(function(l){ return l.length > 0; });
		if (!lines.length){
			tnShowFeedback('tn-bulkadd-feedback', 'Paste at least one alias.', false);
			return;
		}
		_bulkBtn.disabled = true;
		fb.style.display = 'none';
		prog.style.display = '';
		var ok = 0, fail = 0, done = 0;
		var total = lines.length;
		var failed = [];   // [{alias, error}] — kept for retry + per-line reasons
		function addOne(alias){
			var fd = new FormData();
			fd.append('Alias', alias);
			fd.append('TournamentId', tid);
			return fetch(TnConfig.uir + 'TournamentAjax/bracket/' + bid + '/addparticipant', { method:'POST', body: fd })
				.then(function(r){ return r.json(); })
				.then(function(d){
					if (d && d.status === 0) ok++;
					else { fail++; failed.push({ alias: alias, error: (d && d.error) || 'Unknown error.' }); }
				})
				.catch(function(){ fail++; failed.push({ alias: alias, error: 'No reply: may or may not have been added. Check the roster before adding again.' }); _bulkReloadOnClose = true; window.tnResync({ bids: bid }); })
				.finally(function(){ done++; prog.textContent = 'Adding ' + done + ' of ' + total + '…'; });
		}
		// Post one at a time so participant numbers follow the paste order.
		lines.reduce(function(p, alias){
			return p.then(function(){ return addOne(alias); });
		}, Promise.resolve()).then(function(){
			prog.textContent = 'Done — added ' + ok + (fail ? ', ' + fail + ' not confirmed' : '') + '.';
			if (!fail) {
				setTimeout(function(){ closeBulkAdd(); tnBulkReload(); }, 500);
				return;
			}
			// Partial/total failure: keep the modal open with only the failed
			// aliases back in the textarea so they can be fixed and retried.
			// Successful adds show up when the modal is closed (reload then).
			if (ok > 0) _bulkReloadOnClose = true;
			$('tn-bulkadd-text').value = failed.map(function(f){ return f.alias; }).join('\n');
			tnUpdateBulkCount();
			tnShowFeedback('tn-bulkadd-feedback',
				fail + ' line' + (fail === 1 ? ' was' : 's were') + ' not confirmed as added' + (ok ? ' (' + ok + ' added)' : '') + ':\n' +
				failed.map(function(f){ return '• ' + f.alias + ' — ' + f.error; }).join('\n'), false);
			fb.style.whiteSpace = 'pre-line';
			_bulkBtn.disabled = false;
		});
	});

})();
