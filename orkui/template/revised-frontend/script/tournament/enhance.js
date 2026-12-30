// Tournament page: After load: provisional standings, run view legend and hints, hero colour.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

(function () {
	'use strict';
	if (!window.TnConfig) return;
	function $(id) { return document.getElementById(id); }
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
	// Run view post-processing (after every render).
	// ---------------------------------------------------------------------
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
		b.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i><span>' + tnEsc(lbl ? lbl.textContent : 'Round') + '</span>';
		b.onclick = function () { expandRound(col); };
		col.insertBefore(b, col.firstChild);
	}
	function expandRound(col) {
		col.classList.remove('tn-bv-round-collapsed');
		var b = col.querySelector(':scope > .tn-bv-round-stub'); if (b) b.remove();
		var c = col.closest('#tn-bv-container');
		if (c && !c.querySelector('.tn-bv-round-collapsed')) { try { sessionStorage.removeItem('tnFitFold_' + tnRunBid()); } catch (e) {} }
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
		window.tnCenterActivePill(document.querySelector('#tn-tab-bracketviz .tn-bk-pills'));
		var c = $('tn-bv-container');
		if (!c || !bid) return;
		var bd = TnConfig.bracketData[bid];
		if (!bd || !bd.Bracket) return;
		var method = bd.Bracket.Method;
		if ((method === 'single' || method === 'double') && !(window.TnQuickBracket && window.TnQuickBracket.isDraft(bd))) {
			try { if (method === 'double') placeGrandFinal(c); } catch (e) { console.warn('[tn] gf', e); }
			try { stateLegend(c); liftBanners(c); autoFit(c, bid); } catch (e) { console.warn('[tn] fit', e); }
		}
		if (method === 'swiss' || method === 'round-robin') { try { roundPills(c); } catch (e) { console.warn('[tn] round pills', e); } }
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

	// Called by tnRenderBracketViz after every paint, before it paints Next Up. The
	// ironman numbers note waits a tick for the grid.
	window.tnBvAfterRender = function (bid) { postRender(bid || tnRunBid()); };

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
				return '<tr><td>' + tnEsc(e.Rank) + '</td><td>' + tnEsc(e.Alias) + '</td><td style="text-align:center">' + tnEsc(e.BracketCount) + '</td><td class="tn-prov-pts" style="text-align:right">' + tnEsc(e.Points) + '</td></tr>';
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
		if (run && run.style.display !== 'none') tnSetFocus(true);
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
