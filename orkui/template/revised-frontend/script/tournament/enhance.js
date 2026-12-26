// Tournament page: After load: provisional standings, run view legend and hints, hero colour.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

(function () {
	'use strict';
	if (!window.TnConfig) return;
	function $(id) { return document.getElementById(id); }
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]; }); }
	function isPhone() { return document.body.classList.contains('tn-mobile'); }

	// ---------------------------------------------------------------------
	// Escape: mark keydowns that will be consumed by a child overlay so the
	// Focus-mode handler leaves Focus alone. Capture phase = runs first.
	// ---------------------------------------------------------------------
	function childOverlayOpen() {
		var sel = '.tn-overlay, .tn-sheet, [role="dialog"], .tn-status-menu, .kn-ac-results.kn-ac-open, .tn-qr-bar, details.tn-menu[open], .tn-bv-tooltip-show';
		var els = document.querySelectorAll(sel);
		for (var i = 0; i < els.length; i++) {
			var el = els[i];
			if (el.classList.contains('tn-qr-bar') || el.matches('details[open]')) return true;
			var cs = getComputedStyle(el);
			if (cs.display !== 'none' && cs.visibility !== 'hidden' && el.getClientRects().length && (el.classList.contains('kn-ac-open') || cs.opacity !== '0')) {
				if (el.classList.contains('tn-overlay') && !(el.classList.contains('tn-open') || el.classList.contains('active') || cs.display === 'flex' || cs.display === 'block')) continue;
				return true;
			}
		}
		var ae = document.activeElement;
		return !!(ae && ae.closest && ae.closest('input, textarea, select, .tn-qb-input'));
	}
	window.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape') return;
		if (childOverlayOpen()) e._tnChildOpen = true;
		// Close an open More menu ourselves.
		var open = document.querySelector('details.tn-menu[open]');
		if (open) { open.open = false; var s = open.querySelector('summary'); if (s) s.focus(); }
	}, true);
	// Clicking outside a More menu closes it.
	document.addEventListener('click', function (e) {
		document.querySelectorAll('details.tn-menu[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
	});

	// ---------------------------------------------------------------------
	// Add / Edit bracket: one-line descriptions, plain-words Rings, Best Of.
	// Wording checked against Tournament::GenerateMatches / generate_swiss.
	// ---------------------------------------------------------------------
	var FORMAT_HINT = {
		'single': 'Lose once and you are out. When the field is not a power of two, the top seeds get first-round byes.',
		'double': 'Lose twice and you are out. A first loss drops you to the Second Chance bracket; its winner meets the winners’ champion in the Grand Final.',
		'swiss': 'Nobody is knocked out. Round 1 is drawn from the seeding; each later round pairs fighters with similar records.',
		'round-robin': 'Everyone fights everyone once. Standings rank by match points (3 per win, 1 per tie).',
		'ironman': 'King of the hill: whoever holds the ring stays on until beaten. Most wins takes it; set a time limit below if you want one.',
		'points': 'No head-to-head draw. Each fighter gets a score every round and the highest total wins.'
	};
	var SEED_HINT = {
		'random': 'Shuffled when you generate the draw.',
		'manual': 'Generated in the order you drag fighters into on the bracket card.',
		'warrior': 'Most Orders of the Warrior first; Warlord and Knight of the Sword rank above 10. Teams: highest combined level first.',
		'glicko2': 'This bracket was set to Performance Score seeding, which the ORK no longer offers: there are no performance ratings, so fighters are seeded in the order they were added.',
		'random-manual': 'Shuffled when you generate the draw, unless you drag fighters into an order on the bracket card first. Once you have dragged them, that order is the draw.',
		'glicko2-manual': 'Generated in the order on the bracket card (the order fighters were added); drag fighters to adjust it before generating.'
	};
	function swissRec(n) { return n >= 2 ? Math.ceil(Math.log(n) / Math.LN2) : 0; }
	window.tnSyncBracketForm = function (prefix) {
		var m = $(prefix + '-method'); if (!m) return;
		var method = m.value;
		var mh = $(prefix + '-method-hint'); if (mh) mh.textContent = FORMAT_HINT[method] || '';
		var sd = $(prefix + '-seeding'), sh = $(prefix + '-seeding-hint');
		if (sd && sh) sh.textContent = SEED_HINT[sd.value] || '';
		var rf = $(prefix + '-rings-field'), rl = $(prefix + '-rings-label'), rh = $(prefix + '-rings-hint'), ri = $(prefix + '-rings');
		// Only Swiss (rounds) and ironman (rings) use this number; single, double and round
		// robin have no fighting-area assignment, so the field is not offered for them.
		if (rf) rf.style.display = (method === 'swiss' || method === 'ironman') ? '' : 'none';
		if (rl && rh) {
			if (method === 'swiss') {
				rl.textContent = 'Swiss rounds';
				var n = 0;
				if (prefix === 'tn-editbracket') {
					var bid = parseInt(($(prefix + '-bid') || {}).value, 10) || 0;
					var bd = TnConfig.bracketData[bid];
					n = bd && bd.Participants ? bd.Participants.length : 0;
				}
				var rec = swissRec(n);
				// 1 (or empty) means "work it out from the field size": show that as an
				// empty box reading "Auto", so the recommendation is visible, not a bare 1.
				if (ri && !ri._tnTouched && (parseInt(ri.value, 10) || 0) <= 1) ri.value = '';
				if (ri) { ri.min = '0'; ri.disabled = false; ri.placeholder = rec ? 'Auto (' + rec + ')' : 'Auto'; }
				rh.innerHTML = (rec
					? 'Leave empty for the recommended <strong>' + rec + ' rounds</strong> for ' + n + ' fighters.'
					: 'Leave empty to use the recommended number:')
					+ ' 3 rounds for 5–8 fighters, 4 for 9–16, 5 for 17–32. Type a number to set it yourself.';
			} else if (method === 'ironman') {
				if (ri && ri.value === '') ri.value = '1';
				if (ri) { ri.min = '1'; ri.max = '8'; ri.placeholder = ''; ri.disabled = false; if ((parseInt(ri.value, 10) || 0) > 8) ri.value = '8'; }
				rl.textContent = 'Rings fighting at once';
				rh.textContent = 'Each ring has its own king of the hill (up to 8 rings).';
				// A running ironman can open or close rings, but never close one that has fights;
				// a finished one keeps its rings until it is reopened.
				if (prefix === 'tn-editbracket' && ri) {
					var _ibid = parseInt(($(prefix + '-bid') || {}).value, 10) || 0;
					var _ibd = TnConfig.bracketData[_ibid];
					var _ist = (_ibd && _ibd.Bracket && _ibd.Bracket.Status) || 'setup';
					var _iMax = 0;
					((_ibd && _ibd.Matches) || []).forEach(function (mm) { if (mm.Result && !(mm.Voided && mm.Voided !== '0')) _iMax = Math.max(_iMax, parseInt(mm.RingNumber, 10) || 1); });
					if (_ist === 'complete' || _ist === 'finalized') {
						ri.disabled = true;
						rh.textContent = 'This ironman is finished, so its rings are locked. Reopen it to change its rings.';
					} else if (_iMax > 1) {
						ri.min = String(_iMax);
						if ((parseInt(ri.value, 10) || 0) < _iMax) ri.value = String(_iMax);
						rh.textContent = 'Each ring has its own king of the hill (up to 8 rings). Ring ' + _iMax + ' already has fights, so at least ' + _iMax + ' rings stay open.';
					}
				}
			} else {
				if (ri && ri.value === '') ri.value = '1';
				if (ri) { ri.min = '1'; ri.max = '20'; ri.placeholder = ''; ri.disabled = false; }
				rl.textContent = 'Matches at once';
				rh.textContent = 'How many fighting areas run matches at the same time.';
			}
		}
		var bf = $(prefix + '-bestof-field');
		if (bf) bf.style.display = (method === 'points' || method === 'ironman') ? 'none' : '';
	};
	['tn-addbracket', 'tn-editbracket'].forEach(function (pre) {
		['-method', '-seeding'].forEach(function (suf) {
			var el = $(pre + suf);
			if (el) el.addEventListener('change', function () { window.tnSyncBracketForm(pre); });
		});
		var ri = $(pre + '-rings'); if (ri) ri.addEventListener('input', function () { ri._tnTouched = true; });
		window.tnSyncBracketForm(pre);
	});

	// ---------------------------------------------------------------------
	// Points: empty-score count used by the Finalize gate.
	// ---------------------------------------------------------------------
	window.tnPointsGaps = function (bd) {
		var out = { empty: 0, rounds: '' };
		if (!bd || !bd.Bracket) return out;
		var rounds = parseInt(bd.Bracket.PointRounds, 10) || 0, which = {};
		(bd.PointStandings || []).forEach(function (row) {
			if (row.Status && row.Status !== 'active') return;
			for (var r = 0; r < rounds; r++) {
				var v = row.RoundScores ? row.RoundScores[r] : null;
				if (v == null || v === '') { out.empty++; which[r + 1] = true; }
			}
		});
		out.rounds = Object.keys(which).join(', ');
		// Fighters with no score at all are unplaced when the bracket is finalized.
		out.unscored = (bd.PointStandings || []).filter(function (row) {
			if (row.Status === 'disqualified') return false;
			if (row.Scored === false) return true;
			return !(row.RoundScores || []).some(function (v) { return v != null && v !== ''; });
		}).map(function (row) { return row.Alias || ('#' + (row.ParticipantNumber || '')); });
		return out;
		};
		// After a save: update the "N scores still empty" note and the Finalize button.
		window.tnPointsRefreshGap = function (bid, standings, cellEl) {
		var bd = TnConfig.bracketData[bid];
		if (!bd) return;
		if (standings) bd.PointStandings = standings;
		var wrap = (cellEl && cellEl.closest('.tn-points-wrap')) || document.querySelector('#tn-bv-container .tn-points-wrap[data-bid="' + bid + '"]');
		var bar = wrap && wrap.querySelector('.tn-points-finbar');
		if (!bar || !bar.querySelector('button[onclick^="tnFinalizePointsBracket"]')) return;
		bar.innerHTML = window.tnPointsFinbarHtml(bd, bid);
		};

	// ---------------------------------------------------------------------
	// Run view post-processing (after every render).
	// ---------------------------------------------------------------------
	function currentBid() { var s = $('tn-bv-bracket-select'); return s ? (parseInt(s.value, 10) || 0) : 0; }

	function stateLegend(container) {
		var vp = container.querySelector('.tn-bv-viewport');
		if (!vp || container.querySelector('.tn-state-legend')) return;
		var lg = document.createElement('div');
		lg.className = 'tn-state-legend';
		lg.innerHTML = '<span><i class="sw sw-ready" aria-hidden="true"></i> Ready to fight</span><span><i class="sw sw-wait" aria-hidden="true"></i> Waiting on an earlier match</span><span><i class="sw sw-done" aria-hidden="true"></i> Done</span>'
			+ (TnConfig.canRecordResult && vp.querySelector('.tn-bv-next-playable:not(.tn-bv-resolved)') ? '<span>Tap a ready match to record it.</span>' : '');
		vp.parentNode.insertBefore(lg, vp);
	}

	// The champion and confirm/tiebreaker banners are painted inside the zoomable,
	// side-scrolling tree, so on a phone they scale with it and run off the right edge.
	// Move them (listeners and all) above the viewport; every paint clears the container.
	function liftBanners(container) {
		var vp = container.querySelector('.tn-bv-viewport');
		var wrap = vp && vp.querySelector('.tn-bv-wrap');
		if (!wrap) return;
		Array.prototype.slice.call(wrap.querySelectorAll(':scope > .tn-bv-champion-banner, :scope > .tn-gf-confirm-banner')).forEach(function (b) {
			vp.parentNode.insertBefore(b, vp);
		});
	}

	// Big draws: never shrink text below its 12px floor. Fit first folds away
	// rounds that are fully decided (oldest first), then zooms out only as far as
	// the smallest bracket text allows; whatever is still too wide scrolls, with
	// labelled buttons for earlier/later rounds.
	function fitFloor(wrap) {
		var cur = parseFloat(wrap.style.zoom) || 1, min = 99;
		wrap.querySelectorAll('.tn-bv-name, .tn-pid, .tn-bv-seed, .tn-bv-round-label, .tn-bv-tbd-label, .tn-bv-result-pill').forEach(function (el) {
			var fs = parseFloat(getComputedStyle(el).fontSize) / cur;
			if (fs && fs < min) min = fs;
		});
		return min >= 99 ? 100 : Math.min(100, Math.ceil(1200 / min));
	}
	function roundDone(col) {
		var boxes = col.querySelectorAll('.tn-bv-match[data-matchid]');
		if (!boxes.length) return false;
		for (var i = 0; i < boxes.length; i++) if (!boxes[i].classList.contains('tn-bv-resolved') && !boxes[i].classList.contains('tn-bv-bye-match')) return false;
		return true;
	}
	function collapseRound(col) {
		if (col.classList.contains('tn-bv-round-collapsed')) return;
		col.classList.add('tn-bv-round-collapsed');
		var lbl = col.querySelector('.tn-bv-round-label');
		var b = document.createElement('button');
		b.type = 'button'; b.className = 'tn-bv-round-stub';
		b.setAttribute('data-tip', 'Decided. Show this round again');
		b.setAttribute('aria-label', 'Show ' + (lbl ? lbl.textContent : 'round') + ' again');
		b.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i><span>' + esc(lbl ? lbl.textContent : 'Round') + '</span>';
		b.onclick = function () { expandRound(col); };
		col.insertBefore(b, col.firstChild);
	}
	function expandRound(col) {
		col.classList.remove('tn-bv-round-collapsed');
		var b = col.querySelector(':scope > .tn-bv-round-stub'); if (b) b.remove();
		var c = col.closest('#tn-bv-container');
		if (c && !c.querySelector('.tn-bv-round-collapsed')) { try { sessionStorage.removeItem('tnFitFold_' + currentBid()); } catch (e) {} }
		if (c) { var zc = c.querySelector('.tn-bv-zoom-controls'); if (zc && zc._tnCue) zc._tnCue(); }
	}
	function autoFit(container, bid) {
		var vp = container.querySelector('.tn-bv-viewport');
		var wrap = vp && vp.querySelector('.tn-bv-wrap');
		var zc = container.querySelector('.tn-bv-zoom-controls');
		if (!vp || !wrap || !zc) return;
		var btns = zc.querySelectorAll('.tn-bv-zoom-btn');
		var zoomOut = btns[0];
		var foldKey = 'tnFitFold_' + bid;
		function over() { return vp.scrollWidth > vp.clientWidth + 4; }
		function fold() {
			// Oldest decided round first, never a tree's last round, until it fits.
			var trees = wrap.querySelectorAll('.tn-bv-tree');
			for (var guard = 0; guard < 20 && over(); guard++) {
				var did = false;
				for (var t = 0; t < trees.length && !did; t++) {
					var cols = trees[t].querySelectorAll(':scope > .tn-bv-round:not(.tn-bv-round-collapsed)');
					if (cols.length > 1 && roundDone(cols[0])) { collapseRound(cols[0]); did = true; }
				}
				if (!did) break;
			}
		}
		function fit() {
			try { sessionStorage.setItem(foldKey, '1'); } catch (e) {}
			fold();
			var cur = parseFloat(wrap.style.zoom) || 1;
			var natural = wrap.scrollWidth * cur;
			var avail = vp.clientWidth;
			if (natural && avail && over()) {
				var target = Math.max(fitFloor(wrap), Math.floor((avail / natural) * 100 / 10) * 10);
				var level = Math.round(cur * 100), g = 0;
				while (level - 10 >= target && g++ < 12) { zoomOut.click(); level -= 10; }
			}
			requestAnimationFrame(cue);
		}
		function step(dir) {
			var col = vp.querySelector('.tn-bv-round:not(.tn-bv-round-collapsed)');
			vp.scrollBy({ left: dir * ((col ? col.getBoundingClientRect().width : 200) || 200), behavior: 'smooth' });
		}
		function cue() {
			var o = over();
			var atEnd = vp.scrollLeft + vp.clientWidth >= vp.scrollWidth - 4, atStart = vp.scrollLeft <= 4;
			vp.classList.toggle('tn-overflow', o && !atEnd);
			vp.classList.toggle('tn-overflow-left', o && !atStart);
			var c = zc.querySelector('.tn-scrollcue');
			if (o && !c) {
				c = document.createElement('span'); c.className = 'tn-scrollcue';
				c.innerHTML = '<button type="button" class="tn-bv-zoom-btn tn-cue-btn" data-dir="-1"><i class="fas fa-chevron-left" aria-hidden="true"></i> Earlier rounds</button>'
					+ '<button type="button" class="tn-bv-zoom-btn tn-cue-btn" data-dir="1">Later rounds <i class="fas fa-chevron-right" aria-hidden="true"></i></button>';
				c.querySelectorAll('button').forEach(function (b) { b.onclick = function () { step(+b.getAttribute('data-dir')); }; });
				zc.appendChild(c);
			} else if (!o && c) c.remove();
			if (c && o) { c.children[0].disabled = atStart; c.children[1].disabled = atEnd; }
			var folded = wrap.querySelectorAll('.tn-bv-round-collapsed').length;
			var sa = zc.querySelector('.tn-showall-btn');
			if (folded && !sa) {
				sa = document.createElement('button'); sa.type = 'button'; sa.className = 'tn-bv-zoom-btn tn-fit-btn tn-showall-btn';
				sa.textContent = 'Show all rounds';
				sa.onclick = function () { wrap.querySelectorAll('.tn-bv-round-collapsed').forEach(expandRound); try { sessionStorage.removeItem(foldKey); } catch (e) {} cue(); };
				var fbtn = zc.querySelector('.tn-fit-btn'); zc.insertBefore(sa, fbtn ? fbtn.nextSibling : null);
			} else if (!folded && sa) sa.remove();
		}
		zc._tnCue = cue;
		if (!zc.querySelector('.tn-fit-btn')) {
			var fb = document.createElement('button');
			fb.type = 'button'; fb.className = 'tn-bv-zoom-btn tn-fit-btn'; fb.textContent = 'Fit';
			fb.setAttribute('data-tip', 'Fold away decided rounds, then shrink only as far as names stay readable');
			fb.onclick = fit;
			zc.appendChild(fb);
		}
		vp.addEventListener('scroll', cue, { passive: true });
		requestAnimationFrame(function () {
			var folded = false; try { folded = sessionStorage.getItem(foldKey) === '1'; } catch (e) {}
			if (folded) fold();
			// First paint of a wide draw: bring the round in play into view.
			if (over() && !vp._tnScrolled) {
				var live = wrap.querySelector('.tn-bv-match.tn-bv-next-playable:not(.tn-bv-resolved)');
				if (live) {
					var col = live.closest('.tn-bv-round');
					var x = col ? col.getBoundingClientRect().left - vp.getBoundingClientRect().left + vp.scrollLeft : 0;
					if (x > vp.clientWidth / 2) vp.scrollLeft = Math.max(0, x - 24);
				}
				vp._tnScrolled = true;
			}
			cue();
		});
	}

	function placeGrandFinal(container) {
		var wrap = container.querySelector('.tn-bv-wrap');
		if (!wrap) return;
		var gfHdr = wrap.querySelector(':scope > .tn-bv-section-hdr.grand-final');
		var wHdr = wrap.querySelector(':scope > .tn-bv-section-hdr.winners');
		var lHdr = wrap.querySelector(':scope > .tn-bv-section-hdr.losers');
		if (!gfHdr || !wHdr || !lHdr) return;
		var wTree = wHdr.nextElementSibling, lDiv = lHdr.nextElementSibling, gfTree = gfHdr.nextElementSibling;
		if (!wTree || !lDiv || !gfTree) return;
		var grid = document.createElement('div'); grid.className = 'tn-de-grid';
		var left = document.createElement('div'); left.className = 'tn-de-left';
		var right = document.createElement('div'); right.className = 'tn-de-right';
		wrap.insertBefore(grid, wHdr);
		left.appendChild(wHdr); left.appendChild(wTree); left.appendChild(lHdr); left.appendChild(lDiv);
		right.appendChild(gfHdr); right.appendChild(gfTree);
		grid.appendChild(left); grid.appendChild(right);
		function lastBox(tree) {
			var rounds = tree.querySelectorAll('.tn-bv-round');
			var last = rounds[rounds.length - 1];
			if (!last) return null;
			var boxes = last.querySelectorAll('.tn-bv-match[data-matchid]');
			return boxes[boxes.length - 1] || null;
		}
		function draw() {
			var old = grid.querySelector(':scope > svg'); if (old) old.remove();
			var wb = lastBox(wTree), lb = lastBox(lDiv), gb = gfTree.querySelector('.tn-bv-match[data-matchid]');
			if (!wb || !lb || !gb) return;
			var g = grid.getBoundingClientRect();
			if (!g.width) return;
			var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
			svg.setAttribute('viewBox', '0 0 ' + g.width + ' ' + g.height);
			svg.setAttribute('preserveAspectRatio', 'none');
			var gr = gb.getBoundingClientRect();
			var tx = gr.left - g.left, ty = gr.top - g.top + gr.height / 2;
			[wb, lb].forEach(function (b) {
				var r = b.getBoundingClientRect();
				var fx = r.right - g.left, fy = r.top - g.top + r.height / 2;
				var mx = tx - 24;
				var p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
				p.setAttribute('d', 'M' + fx + ',' + fy + ' L' + mx + ',' + fy + ' L' + mx + ',' + ty + ' L' + tx + ',' + ty);
				var resolved = b.classList.contains('tn-bv-resolved');
				p.setAttribute('stroke', resolved ? '#48bb78' : '#a0aec0');
				p.setAttribute('stroke-width', resolved ? '2.5' : '1.5');
				p.setAttribute('fill', 'none');
				svg.appendChild(p);
			});
			grid.insertBefore(svg, grid.firstChild);
		}
		requestAnimationFrame(draw);
		if (window.ResizeObserver) { var ro = new ResizeObserver(function () { requestAnimationFrame(draw); }); ro.observe(grid); }
	}

	// Each round chip carries its own state: a check when every match is done,
	// otherwise "done/total". The selected round is the filled chip.
	function roundPills(container) {
		var nav = container.querySelector('.tn-bv-round-nav');
		if (!nav || nav._tnEnh) return;
		nav._tnEnh = true;
		nav.querySelectorAll('.tn-bv-round-btn').forEach(function (b) {
			var cnt = b.querySelector('.tn-rr-round-count');
			var m = cnt ? /^(\d+)\/(\d+)$/.exec(cnt.textContent.trim()) : null;
			if (m && +m[2] > 0 && +m[1] === +m[2]) {
				b.classList.add('tn-rr-complete');
				cnt.style.display = 'none';
				if (!b.querySelector('.tn-rcheck')) b.insertAdjacentHTML('afterbegin', '<i class="fas fa-check tn-rcheck" aria-hidden="true"></i>');
				b.setAttribute('aria-label', b.textContent.trim() + ', all matches done');
			}
		});
		var act = nav.querySelector('.tn-bv-round-btn.active');
		if (act && nav.scrollWidth > nav.clientWidth) nav.scrollLeft = Math.max(0, act.offsetLeft - nav.offsetLeft - (nav.clientWidth - act.offsetWidth) / 2);
	}

	function ironmanTweaks(container, bid) {
		var bd = TnConfig.bracketData[bid] || {};
		var nums = (bd.Participants || []).map(function (p) { return parseInt(p.ParticipantNumber, 10) || 0; }).filter(Boolean).sort(function (a, b) { return a - b; });
		var gap = nums.length && (nums[nums.length - 1] - nums[0] + 1) > nums.length;
		var host = container.querySelector('.tn-im-grid');
		if (host && gap && !container.querySelector('.tn-im-note')) {
			var note = document.createElement('p');
			note.className = 'tn-im-note';
			note.textContent = 'Numbers are tournament player numbers, the same in every bracket. Gaps are people who are not in this bracket.';
			host.parentNode.insertBefore(note, host);
		}
	}

	// The first-run checklist is server-rendered; once any bracket has started
	// (generated in place, or by a peer) it would still say "Start a bracket".
	function dropFirstRun() {
		var bd = TnConfig.bracketData || {};
		var live = Object.keys(bd).some(function (k) { var b = bd[k] && bd[k].Bracket; return b && b.Status && b.Status !== 'setup'; });
		if (live) document.querySelectorAll('.tn-firstrun').forEach(function (el) { el.remove(); });
	}

	function postRender(bid) {
		dropFirstRun();
		if (window.tnCenterActivePill) window.tnCenterActivePill(document.querySelector('#tn-tab-bracketviz .tn-bk-pills'));
		var c = $('tn-bv-container');
		if (!c || !bid) return;
		var bd = TnConfig.bracketData[bid];
		if (!bd || !bd.Bracket) return;
		var method = bd.Bracket.Method;
		if ((method === 'single' || method === 'double') && !(window.TnQuickBracket && window.TnQuickBracket.isDraft(bd))) {
			try { if (method === 'double') placeGrandFinal(c); } catch (e) { console.warn('[tn] gf', e); }
			try { stateLegend(c); liftBanners(c); autoFit(c, bid); } catch (e) { console.warn('[tn] fit', e); }
		}
		if (method === 'swiss' || method === 'round-robin') { try { roundPills(c); } catch (e) {} }
		// Quick Bracket draft: say what the bracketed and "not linked" names mean.
		var ph = c.querySelector('.tn-placeholder-name'), al = c.querySelector('.tn-qb-alias-tag');
		if ((ph || al) && !c.querySelector('.tn-name-note')) {
			var nn = document.createElement('p');
			nn.className = 'tn-im-note tn-name-note';
			nn.textContent = (ph ? 'Names in brackets, like ' + ph.textContent + ', are ORK players who have not set a persona yet. ' : '')
				+ (al ? '\u201cnot linked\u201d marks a typed name that is not tied to an ORK player.' : '');
			var tb = c.querySelector('.tn-qb-toolbar');
			if (tb && tb.parentNode) tb.parentNode.insertBefore(nn, tb.nextSibling); else c.insertBefore(nn, c.firstChild);
		}
		if (method === 'ironman') setTimeout(function () { try { ironmanTweaks(c, bid); } catch (e) { console.warn('[tn] ironman', e); } }, 0);
	}

	// Called by tnRenderBracketViz after every paint. Next Up repaints after the
	// base render returns; the ironman numbers note waits a tick for the grid.
	window.tnBvAfterRender = function (bid) { postRender(bid || currentBid()); };

	// Create Team: the search box also filters the registered-player chips.
	function wireCreateTeamFilter() {
		var inp = $('tn-createteam-player-text'), list = $('tn-createteam-reglist');
		if (!inp || !list || inp._tnEnh) return;
		inp._tnEnh = true;
		function apply() {
			var t = inp.value.trim().toLowerCase(), shown = 0;
			list.querySelectorAll('.tn-createteam-regchip').forEach(function (ch) {
				var hit = !t || ch.textContent.toLowerCase().indexOf(t) !== -1;
				ch.hidden = !hit; if (hit) shown++;
			});
			var nm = list.querySelector('.tn-ct-nomatch');
			if (t && !shown) { if (!nm) { nm = document.createElement('div'); nm.className = 'tn-ct-nomatch'; list.appendChild(nm); } nm.textContent = 'No registered fighter matches “' + inp.value.trim() + '”.'; }
			else if (nm) nm.remove();
		}
		inp.addEventListener('input', apply);
		new MutationObserver(function () { if (inp.value) apply(); }).observe(list, { childList: true });
	}

	// Register modal: optional bracket checklist, applied with the existing
	// assign endpoint after the registration succeeds.
	function wireRegisterBrackets() {
		var body = document.querySelector('#tn-register-overlay .tn-modal-body');
		var submit = $('tn-register-submit');
		if (!body || !submit || $('tn-regbrackets')) return;
		var open = [];
		Object.keys(TnConfig.bracketData || {}).forEach(function (k) {
			var b = TnConfig.bracketData[k].Bracket;
			if (b && b.Participants !== 'team' && (!b.Status || b.Status === 'setup')) open.push(b);
		});
		if (!open.length) return;
		var wrap = document.createElement('div');
		wrap.className = 'tn-regbrackets'; wrap.id = 'tn-regbrackets';
		wrap.innerHTML = '<label>Also add to brackets <span style="font-weight:400">(optional)</span></label><div class="tn-regbrackets-list">'
			+ open.map(function (b) { return '<label><input type="checkbox" value="' + b.BracketId + '"> ' + esc(tnBracketLabel(b)) + ' <span class="tn-sidebar-method">' + esc((TnConfig.methodLabels || {})[b.Method] || b.Method) + '</span></label>'; }).join('')
			+ '</div><div class="tn-regbrackets-note">Only brackets still in setup are listed.</div>';
		body.appendChild(wrap);
	}
	function pvRegisterAssign() {
		var picks = Array.prototype.slice.call(document.querySelectorAll('#tn-regbrackets input:checked')).map(function (i) { return i.value; });
		return picks;
	}
	window.tnRegisterBracketPicks = pvRegisterAssign;

	// ---------------------------------------------------------------------
	// Standings: provisional leaderboard from the live brackets' current ranks.
	// ---------------------------------------------------------------------
	function renderProvisional() {
		var sec = document.querySelector('.tn-standings-section[data-stbid="leaderboard"]');
		if (!sec) return;
		var old = sec.querySelector('.tn-prov'); if (old) old.remove();
		var prov = (TnConfig.leaderboard || {}).Provisional || {};
		var live = parseInt(prov.LiveBrackets, 10) || 0;
		var entries = prov.Entries || [];
		// Before the first result everyone would be tied for 1st.
		if (!live || !entries.length || !prov.HasResults) return;
		var box = document.createElement('div');
		box.className = 'tn-prov';
		box.innerHTML = '<h3>If the live brackets ended now <span class="tn-prov-badge">Provisional</span></h3>'
			+ '<p>Uses the current rank in ' + live + ' running Swiss, round robin, ironman or points bracket' + (live === 1 ? '' : 's') + ', so these points will change. Elimination brackets count once their final is decided.</p>'
			+ '<table class="tn-table"><thead><tr><th>Rank</th><th>Participant</th><th style="text-align:center">Brackets</th><th style="text-align:right">Provisional pts</th></tr></thead><tbody>'
			+ entries.slice(0, 10).map(function (e) {
				return '<tr><td>' + esc(e.Rank) + '</td><td>' + esc(e.Alias) + '</td><td style="text-align:center">' + esc(e.BracketCount) + '</td><td class="tn-prov-pts" style="text-align:right">' + esc(e.Points) + '</td></tr>';
			}).join('')
			+ '</tbody></table>';
		sec.appendChild(box);
	}
	window.tnRenderProvisional = function () { try { renderProvisional(); } catch (e) { console.warn('[tn] provisional', e); } };

	// ---------------------------------------------------------------------
	// Phones: open the Run view in Focus by default (once per session).
	// ---------------------------------------------------------------------
	function phoneFocusDefault() {
		if (!isPhone() || !TnConfig.hasActiveBracket) return;
		var k = 'tnPhoneFocus_' + TnConfig.tournamentId;
		try { if (sessionStorage.getItem(k)) return; sessionStorage.setItem(k, '1'); } catch (e) { return; }
		var run = $('tn-tab-bracketviz');
		if (run && run.style.display !== 'none' && typeof tnSetFocus === 'function') tnSetFocus(true);
	}

	function boot() {
		dropFirstRun();
		// Re-center the pill strips whenever their tab is shown (hidden strips have no layout).
		var _act = window.tnActivateTab;
		if (typeof _act === 'function' && !_act._tnCenter) {
			window.tnActivateTab = function (name) {
				var r = _act.apply(this, arguments);
				if (name === 'bracketviz') window.tnCenterActivePill(document.querySelector('#tn-tab-bracketviz .tn-bk-pills'));
				if (name === 'standings') window.tnCenterActivePill(document.getElementById('tn-standings-pills'));
				return r;
			};
			window.tnActivateTab._tnCenter = true;
		}
		window.tnCenterActivePill(document.querySelector('#tn-tab-bracketviz .tn-bk-pills'));
		wireCreateTeamFilter();
		wireRegisterBrackets();
		window.tnRenderProvisional();
		phoneFocusDefault();
	}
	if (document.readyState === 'complete') setTimeout(boot, 0);
	else window.addEventListener('load', function () { setTimeout(boot, 0); });
})();

// The heraldry can finish loading before revised.js defines the colour sampler.
window.addEventListener('load', function () {
	var i = document.querySelector('.tn-hero-heraldry-img');
	if (i && i.complete && i.naturalWidth && typeof knApplyHeroColor === 'function') knApplyHeroColor(i);
});
