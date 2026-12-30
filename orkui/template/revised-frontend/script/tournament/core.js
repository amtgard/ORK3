// Tournament page: Shared page helpers: match results, tabs, modals, confirm dialog, tables, labels.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// Twin of PHP tnRoundName(): one round vocabulary on every surface.
function tnRoundName(bid, side, round, short) {
	var bd = (TnConfig.bracketData || {})[bid] || {};
	var method = (bd.Bracket && bd.Bracket.Method) || '';
	round = parseInt(round, 10) || 0;
	side = side || 'winners';
	if (method !== 'single' && method !== 'double') return 'Round ' + round;
	if (side === 'grand-final') return round > 1 ? 'Grand Final rematch' : 'Grand Final';
	if (side === 'tiebreaker-3rd') return '3rd Place match';
	var max = 0;
	(bd.Matches || []).forEach(function(m) { if ((m.BracketSide || 'winners') === side) max = Math.max(max, parseInt(m.Round, 10) || 0); });
	if (!max) return 'Round ' + round;
	if (side === 'losers') { var ln = round === max ? 'Final' : 'Round ' + round; return short ? ln : 'Second Chance ' + ln; }
	var n = round === max ? 'Final' : round === max - 1 ? 'Semifinal' : round === max - 2 ? 'Quarterfinal' : 'Round ' + round;
	return (method === 'double' && !short) ? 'Winners ' + n : n;
}
// A void match (annulled, or both fighters withdrew) is listed but never fought.
function tnIsVoid(m) { return parseInt(m && m.Voided, 10) > 0; }
// status: a participant's Status.
function tnIsOut(status) { return /^(withdrawn|disqualified)$/i.test(status || ''); }
// The WD / DQ pill, '' for anyone still in. tip: its tooltip, '' for none (default: the full word).
function tnStatusPill(status, tip) {
	if (!tnIsOut(status)) return '';
	var st = status.toLowerCase(), wd = st === 'withdrawn';
	if (tip === undefined) tip = wd ? 'Withdrawn' : 'Disqualified';
	return '<span class="tn-pstatus-pill tn-pstatus-pill-' + st + '"' + (tip ? ' data-tip="' + tnEsc(tip) + '"' : '') + '>' + (wd ? 'WD' : 'DQ') + '</span>';
}
// The best-of of a bracket (a TnConfig.bracketData entry): 1, 3, 5, 7 or 9.
function tnBestOf(bd) {
	var n = parseInt((bd && bd.Bracket && bd.Bracket.BestOf) || 1, 10);
	return [1, 3, 5, 7, 9].indexOf(n) !== -1 ? n : 1;
}
// The bouts stored with a match, as an array ([] when there are none or they are unreadable).
function tnMatchBouts(m) {
	try {
		var b = JSON.parse((m && m.Bouts) || '[]');
		return Array.isArray(b) ? b : [];
	} catch (e) { return []; }
}
// Bouts won by each side: { p1, p2 }.
function tnBoutTally(bouts) {
	return {
		p1: bouts.filter(function(b) { return b === '1'; }).length,
		p2: bouts.filter(function(b) { return b === '2'; }).length
	};
}
// A match someone can record now: no result, not void, a fighter on both sides. The one
// test for every "next" / "NOW" / "ready" picker, so a void row is never offered.
window.tnMatchRecordable = function(m) {
	if (!m || m.Result) return false;
	if (tnIsVoid(m)) return false;
	return parseInt(m.Participant1Id, 10) > 0 && parseInt(m.Participant2Id, 10) > 0;
};
// Nothing left to fight in a drawn bracket: no counted match without a result and no
// recordable match at all (an all-void round robin has no counted match either).
window.tnNothingToFight = function(matches) {
	return !(matches || []).some(function(m) {
		return window.tnMatchRecordable(m) || (parseInt(m.Counts, 10) > 0 && !m.Result);
	});
};
// Twin of PHP tnMatchCounts(): the one match-count definition on the page.
// Uses the server's per-row Counts flag (1 = a real match, incl. elimination
// matches waiting for a fighter and every ironman fight; 0 = byes, voids, RR bye
// rows, the bye seat of a Swiss round). done = Counts and decided.
function tnMatchCounts(matches) {
	var total = 0, done = 0, ready = 0;
	(matches || []).forEach(function(m) {
		if (!m || !(parseInt(m.Counts, 10) > 0)) return;
		var res = m.Result ? String(m.Result) : '';
		var both = parseInt(m.Participant1Id, 10) > 0 && parseInt(m.Participant2Id, 10) > 0;
		total++;
		if (res) done++; else if (both) ready++;
	});
	return { total: total, done: done, ready: ready };
}
// ---- Match result → winning side (1 | 2 | 0 for tie/score/unknown) ----
// Mirrors the server's TournamentReport::ResolveWinnerId / resolveWinnerLoser:
// "N-forfeits"/"N-is-disqualified"/"N-is-bye" name the DISADVANTAGED side, and the
// legacy side-less 'forfeit'/'disqualified' mean participant 1 lost (P2 wins).
function tnWinnerSide(result) {
	switch (String(result || '')) {
		case '1-wins': case '2-forfeits': case '2-is-disqualified': case '2-is-bye':
			return 1;
		case '2-wins': case 'forfeit': case 'disqualified':
		case '1-forfeits': case '1-is-disqualified': case '1-is-bye':
			return 2;
		default:
			return 0;
	}
}
// ---- Lazy Flatpickr loader ----
// Flatpickr is only needed when a manager opens the Edit Tournament modal, so
// we load the CDN assets on first use rather than on every (often read-only)
// page view. Subsequent calls invoke the callback immediately.
var _tnFpState = 'idle'; // idle | loading | ready | failed
var _tnFpQueue = [];
// CDN miss fallback: promote the (text) date field to a native date control so
// it stays a localized picker instead of exposing a bare ISO string. The
// field's value is already Y-m-d, which is exactly what type=date expects and
// what the submit handler reads back, so the swap is transparent.
function tnDateNativeFallback() {
	var dEl = document.getElementById('tn-et-date');
	if (dEl && dEl.type !== 'date') { try { dEl.type = 'date'; } catch (e) {} }
}
function tnEnsureFlatpickr(cb) {
	if (_tnFpState === 'ready' || typeof flatpickr === 'function') { _tnFpState = 'ready'; cb(); return; }
	if (_tnFpState === 'failed') { tnDateNativeFallback(); return; }   // don't re-hit a dead CDN
	_tnFpQueue.push(cb);
	if (_tnFpState === 'loading') return;
	_tnFpState = 'loading';
	var link = document.createElement('link');
	link.rel = 'stylesheet';
	link.href = 'https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css';
	document.head.appendChild(link);
	var scr = document.createElement('script');
	scr.src = 'https://cdn.jsdelivr.net/npm/flatpickr';
	scr.onload = function() {
		_tnFpState = 'ready';
		_tnFpQueue.forEach(function(fn) { fn(); });
		_tnFpQueue = [];
	};
	scr.onerror = function() {
		// CDN unavailable — fall back to the native date control instead of a raw ISO string.
		_tnFpState = 'failed';
		_tnFpQueue = [];
		tnDateNativeFallback();
	};
	document.head.appendChild(scr);
}

// ---- Slim header on the Run tab ----
// The CSS class holds both layouts. This measures the header before and after the switch and
// plays the difference: the crest and title glide, the rest fades in, and the page below
// follows. A switch mid-animation carries on from where things are on screen.
var _tnHeaderAnims = [];
function tnSetSlimHeader(slim) {
	var root = document.getElementById('tn-root');
	var hero = root && root.querySelector('.tn-hero');
	if (!hero || root.classList.contains('tn-slim') === slim) return;
	var below = root.querySelector('.tn-tabs');
	var parts = hero.querySelectorAll('.tn-hero-icon, .tn-hero-heraldry-img, h1');
	function measure() {
		return {
			hero: hero.getBoundingClientRect(),
			below: below.getBoundingClientRect().top,
			parts: Array.prototype.map.call(parts, function(el) {
				var r = el.getBoundingClientRect();
				// A heading's box can be any width, so its size is its font size.
				var size = el.tagName === 'H1' ? parseFloat(getComputedStyle(el).fontSize) * (r.width / (el.offsetWidth || 1)) : r.height;
				return { x: r.left, y: r.top, size: size };
			})
		};
	}
	var was = measure();
	_tnHeaderAnims.forEach(function(a) { a.cancel(); });
	_tnHeaderAnims = [];
	root.classList.toggle('tn-slim', slim);
	var now = measure();
	if (!was.hero.height || !now.hero.height) return;   // Focus mode hides the header
	if (was.hero.bottom <= 0) return;                   // scrolled past it
	if (document.readyState !== 'complete' || !hero.animate || matchMedia('(prefers-reduced-motion: reduce)').matches) return;

	function play(el, frames) { _tnHeaderAnims.push(el.animate(frames, { duration: 240, easing: 'cubic-bezier(.2,.8,.2,1)' })); }
	// The margin stands in for the playtest note, which leaves (gap > 0) or returns (gap < 0) between
	// the two. A positive margin merges with the next one's, so it has to include that one.
	var next = now.below - now.hero.bottom, gap = (was.below - was.hero.bottom) - next;
	play(hero, [
		{ height: was.hero.height + 'px', minHeight: 0, boxSizing: 'border-box', marginBottom: (gap > 0 ? gap + next : gap) + 'px' },
		{ height: now.hero.height + 'px', minHeight: 0, boxSizing: 'border-box', marginBottom: (gap > 0 ? next : 0) + 'px' }
	]);
	parts.forEach(function(el, i) {
		var a = was.parts[i], b = now.parts[i];
		if (!a.size || !b.size) return;   // a phone's slim header has no crest
		play(el, [
			{ transformOrigin: '0 0', transform: 'translate(' + (a.x - b.x) + 'px,' + (a.y - b.y) + 'px) scale(' + a.size / b.size + ')' },
			{ transformOrigin: '0 0', transform: 'none' }
		]);
	});
	root.querySelectorAll('.tn-breadcrumb, .tn-hero-badges, .tn-hero-actions, .ork-playtest-note').forEach(function(el) {
		play(el, [{ opacity: 0 }, { opacity: 0, offset: .25 }, { opacity: 1 }]);
	});
}

// ---- Tab switching ----
var _tnTabNav = null, _tnTabPanels = null;
function tnActivateTab(name) {
	if (!_tnTabNav)    _tnTabNav    = document.querySelectorAll('#tn-tab-nav li');
	if (!_tnTabPanels) _tnTabPanels = document.querySelectorAll('.tn-tab-panel');
	_tnTabNav.forEach(function(li) {
		var on = li.dataset.tntab === name;
		li.classList.toggle('tn-tab-active', on);
		// role=tab items carry aria-selected + roving tabindex.
		if (li.getAttribute('role') === 'tab') {
			li.setAttribute('aria-selected', on ? 'true' : 'false');
			li.tabIndex = on ? 0 : -1;
		}
	});
	_tnTabPanels.forEach(function(p) {
		p.style.display = p.id === 'tn-tab-' + name ? '' : 'none';
	});
	tnSetSlimHeader(name === 'bracketviz');
	// Keep the URL hash on the open tab so a reload / shared link returns here.
	if (document.getElementById('tn-tab-' + name) && window.location.hash !== '#' + name) {
		try { history.replaceState(history.state, '', '#' + name); } catch (e) {}
	}
}

// Keyboard operability for the primary tab bar + generic clickable cards/rows.
(function() {
	var nav = document.getElementById('tn-tab-nav');
	if (nav) {
		nav.addEventListener('keydown', function(e) {
			var tab = e.target.closest ? e.target.closest('li[role="tab"]') : null;
			if (!tab) return;
			if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
				e.preventDefault();
				tnActivateTab(tab.dataset.tntab);
				tab.focus();
				return;
			}
			if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft' && e.key !== 'ArrowDown' && e.key !== 'ArrowUp' && e.key !== 'Home' && e.key !== 'End') return;
			var tabs = Array.prototype.slice.call(nav.querySelectorAll('li[role="tab"]'));
			var i = tabs.indexOf(tab);
			var next = tab;
			if (e.key === 'ArrowRight' || e.key === 'ArrowDown') next = tabs[(i + 1) % tabs.length];
			else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') next = tabs[(i - 1 + tabs.length) % tabs.length];
			else if (e.key === 'Home') next = tabs[0];
			else if (e.key === 'End') next = tabs[tabs.length - 1];
			e.preventDefault();
			tnActivateTab(next.dataset.tntab);
			next.focus();
		});
	}
	// Generic: Enter/Space activates any role=button element opted in via data-tn-keyclick.
	document.addEventListener('keydown', function(e) {
		if (e.key !== 'Enter' && e.key !== ' ' && e.key !== 'Spacebar') return;
		var t = e.target;
		if (e.repeat && t && t.classList && t.classList.contains('tn-bv-hit')) { e.preventDefault(); return; }
		if (t && t.getAttribute && t.getAttribute('role') === 'button' && t.hasAttribute('data-tn-keyclick')) {
			e.preventDefault();
			t.click();
		}
	});
})();

// ---- Modal helpers ----
function tnEsc(s) {
	return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
		return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
	});
}

// ---- DataTables for the read-only tn tables (house rule) ----
// Wraps the shared orkInitDataTable (standard toolbar + CSV) without scrollX, so
// tables built inside hidden tabs/sections need no column re-measure on reveal.
// Re-rendered tables call tnDestroyDataTable() before replacing their markup.
function tnInitDataTable(table, opts) {
	if (!table || !window.jQuery || !jQuery.fn.dataTable || !window.orkInitDataTable) return null;
	opts = opts || {};
	return window.orkInitDataTable(jQuery(table), {
		order: opts.order || [],
		columnDefs: opts.columnDefs || [],
		csvName: opts.csvName,
		dt: jQuery.extend({ scrollX: false }, opts.dt || {})
	});
}
function tnDestroyDataTable(table) {
	if (table && window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable(table)) {
		jQuery(table).DataTable().destroy();
		// destroy() leaves DataTables' sort aria-label on each <th>, and the next
		// init reads it back as the column's ariaTitle, so the "activate to sort"
		// suffix would stack on every re-render. Strip that stale state.
		jQuery(table).find('thead th').each(function() {
			this.removeAttribute('aria-sort');
			if (/: activate to sort column/.test(this.getAttribute('aria-label') || '')) this.removeAttribute('aria-label');
		});
	}
}
// Award pills after a fighter's name, '' when there are none. Twin of PHP tnParticipantPills().
function tnAwardPills(p) {
	function has(v) { return !!v && v !== '0'; }
	var pills = '', orders = parseInt(p.WarriorCount, 10) || 0;
	if (orders > 0) pills += '<span class="tn-pill tn-pill-warrior" data-tip="Order of the Warrior x' + orders + '">' + Math.min(orders, 10) + '</span>';
	if (has(p.IsWarlord)) pills += '<span class="tn-pill tn-pill-warlord" data-tip="Warlord">W</span>';
	if (has(p.IsKnightSword)) pills += '<span class="tn-pill tn-pill-knight" data-tip="Knight of the Sword">K</span>';
	return pills ? '<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle">' + pills + '</span>' : '';
}
function tnTeamLevelPill(level) {
	return '<span class="tn-pill tn-pill-team-wl" data-tip="Team warrior level: members’ Warrior levels added up">Lv ' + (parseInt(level, 10) || 0) + '</span>';
}
// Team member list for a DataTables child row (tnToggleRoster). A <template>
// keeps it out of the cell's visible text and CSV export.
function tnTeamRosterSrc(members) {
	return '<template class="tn-team-roster-src">' + (members || []).map(function(m) {
		return '<span class="tn-roster-member">' + tnEsc(m.Persona || '')
			+ '<span class="tn-pill tn-pill-team-wl" data-tip="Warrior level" style="margin-left:3px">Lv ' + (parseInt(m.WarriorLevel, 10) || 0) + '</span></span>';
	}).join('') + '</template>';
}

function tnToggleSeq(id) {
	var el   = document.getElementById(id);
	var icon = document.getElementById(id + '-icon');
	if (!el) return;
	var open = el.style.display === 'none';
	el.style.display = open ? '' : 'none';
	if (icon) icon.style.transform = open ? '' : 'rotate(-90deg)';
}

// Button HTML: tnRosterBtnHtml() — chevron + people icon + "N members".
function tnRosterBtnHtml(n, open) {
	n = parseInt(n, 10) || 0;
	return '<i class="fas fa-chevron-' + (open ? 'down' : 'right') + '" aria-hidden="true"></i> <i class="fas fa-users" aria-hidden="true"></i> ' + n + ' member' + (n === 1 ? '' : 's');
}
// Toggle roster sub-row for a team participant. Works in ul-li lists and table rows.
function tnToggleRoster(btn) {
	var parent = btn.closest('li') || btn.closest('tr');
	if (!parent) return;
	// DataTables rows keep the roster in a <template> and show it as a child row.
	var src = parent.tagName === 'TR' ? parent.querySelector('template.tn-team-roster-src') : null;
	var tbl = src ? parent.closest('table') : null;
	if (tbl && window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable(tbl)) {
		var dtRow = jQuery(tbl).DataTable().row(parent);
		var n = btn.getAttribute('data-roster-count') || (btn.textContent.match(/\d+/) || ['0'])[0];
		btn.setAttribute('data-roster-count', n);
		var opening = !dtRow.child.isShown();
		if (opening) dtRow.child(src.innerHTML, 'tn-team-roster-row').show();
		else dtRow.child.hide();
		btn.innerHTML = tnRosterBtnHtml(n, opening);
		btn.setAttribute('aria-expanded', opening ? 'true' : 'false');
		return;
	}
	// No DataTable (e.g. CDN failed): materialize the roster as a hidden sibling row once.
	if (src && !(parent.nextElementSibling && parent.nextElementSibling.classList.contains('tn-team-roster-row'))) {
		var fb = document.createElement('tr');
		fb.className = 'tn-team-roster-row';
		fb.style.display = 'none';
		var fbTd = document.createElement('td');
		fbTd.colSpan = parent.cells.length;
		fbTd.innerHTML = src.innerHTML;
		fb.appendChild(fbTd);
		parent.parentNode.insertBefore(fb, parent.nextSibling);
	}
	var sub = parent.nextElementSibling;
	if (!sub || (!sub.classList.contains('tn-team-roster-sub') && !sub.classList.contains('tn-team-roster-row'))) return;
	var isHidden = sub.style.display === 'none';
	var count = btn.getAttribute('data-roster-count') || (btn.textContent.match(/\d+/) || ['0'])[0];
	if (!btn.getAttribute('data-roster-count')) btn.setAttribute('data-roster-count', count);
	if (sub.tagName === 'LI') {
		sub.style.display = isHidden ? 'flex' : 'none';
	} else {
		sub.style.display = isHidden ? '' : 'none';
	}
	btn.innerHTML = tnRosterBtnHtml(count, isHidden);
	btn.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
}

function tnToggleBracket(bid) {
	var card = document.getElementById('tn-bracket-' + bid);
	if (!card) return;
	card.classList.toggle('tn-collapsed');
	var key = 'tnCollapsed_' + TnConfig.tournamentId;
	var state = JSON.parse(sessionStorage.getItem(key) || '{}');
	state[bid] = card.classList.contains('tn-collapsed');
	sessionStorage.setItem(key, JSON.stringify(state));
	tnSyncToggleAllLabel();
}

// ---- Focus mode (full-screen running view) ----
function tnSetFocus(on) {
	var root = document.getElementById('tn-root');
	if (!root) return;
	root.classList.toggle('tn-focus', on);
	var li = document.querySelector('.tn-focus-toggle i');
	if (li) li.className = on ? 'fas fa-compress' : 'fas fa-expand';
	// Focus mode is the full-screen running view — it must land on the bracket
	// panel, otherwise entering Focus from another tab hides everything but shows
	// the wrong (non-bracket) panel and no bracket at all.
	if (on) tnActivateTab('bracketviz');
	if (on) sessionStorage.setItem('tnFocusMode', '1');
	else    sessionStorage.removeItem('tnFocusMode');
}
function tnToggleFocus() {
	var root = document.getElementById('tn-root');
	tnSetFocus(!(root && root.classList.contains('tn-focus')));
}

function tnDeleteBracket(bid) {
	tnConfirm({
		title: 'Delete bracket?',
		body: 'If the bracket has match data associated to it, including a completed bracket, it will be completely wiped. <strong>This cannot be undone.</strong>',
		confirmLabel: 'Delete',
		danger: true,
		onConfirm: function() {
			tnPost('tournament/deletebracket', { BracketId: bid }, { tag: true })
				.then(function(d) {
					if (d && d.status === 0) {
						sessionStorage.setItem('tnOpenTab', 'brackets');
						window.location.reload();
					} else {
						window.tnToast((d && d.error) ? d.error : 'Failed to delete bracket.');
					}
				})
				.catch(function() { window.tnLost('the bracket may or may not have been deleted', { reload: true }); });
		}
	});
}

// ---- Copy Bracket ----
function tnCopyBracket(bid) {
	tnConfirm({
		title: 'Copy bracket?',
		body: 'This will duplicate the bracket settings and all participants into a new bracket.',
		confirmLabel: 'Copy',
		danger: false,
		onConfirm: function() {
			tnPost('tournament/copybracket', { BracketId: bid }, { tag: true })
				.then(function(d) {
					if (d && d.status === 0) {
						sessionStorage.setItem('tnOpenTab', 'brackets');
						window.location.reload();
					} else {
						window.tnToast((d && d.error) ? d.error : 'Failed to copy bracket.');
					}
				})
				.catch(function() { window.tnLost('the bracket may or may not have been copied', { reload: true }); });
		}
	});
}

// ---- Collapse/Expand All Brackets ----
function tnToggleAllBrackets() {
	var cards = document.querySelectorAll('.tn-bracket-card');
	if (!cards.length) return;
	// If any are expanded, collapse all; otherwise expand all
	var anyExpanded = false;
	cards.forEach(function(c) { if (!c.classList.contains('tn-collapsed')) anyExpanded = true; });
	var key = 'tnCollapsed_' + TnConfig.tournamentId;
	var state = {};
	cards.forEach(function(c) {
		var bid = c.id.replace('tn-bracket-', '');
		if (anyExpanded) {
			c.classList.add('tn-collapsed');
			state[bid] = true;
		} else {
			c.classList.remove('tn-collapsed');
			state[bid] = false;
		}
	});
	sessionStorage.setItem(key, JSON.stringify(state));
	tnSyncToggleAllLabel();
}

function tnSyncToggleAllLabel() {
	var btn = document.getElementById('tn-toggle-all-btn');
	if (!btn) return;
	var anyExpanded = Array.prototype.some.call(document.querySelectorAll('.tn-bracket-card'), function(c) { return !c.classList.contains('tn-collapsed'); });
	var span = btn.querySelector('span'), icon = btn.querySelector('i');
	if (span) span.textContent = anyExpanded ? 'Collapse All' : 'Expand All';
	if (icon) icon.className = anyExpanded ? 'fas fa-compress-arrows-alt' : 'fas fa-expand-arrows-alt';
}

function tnRemoveParticipant(btn) {
	tnConfirm({
		title: 'Remove participant?',
		body: 'Remove this participant from the bracket?',
		confirmLabel: 'Remove',
		danger: true,
		onConfirm: function() { _tnRemoveParticipantConfirmed(btn); }
	});
}
function _tnRemoveParticipantConfirmed(btn) {
	var pid = btn.dataset.pid;
	var bid = btn.dataset.bid;
	var tid = btn.dataset.tid;
	tnPost('bracket/' + bid + '/removeparticipant', { ParticipantId: pid, TournamentId: tid })
		.then(function(r){
			if (r.status === 0) {
				btn.closest('li').remove();
				var bd = TnConfig.bracketData[bid];
				if (bd && bd.Participants) bd.Participants = bd.Participants.filter(function(p) { return String(p.ParticipantId) !== String(pid); });
				window.tnRefreshRoster();
				window.tnRefreshBracketCard(bid);   // seeds, counts and which buttons it offers
			} else {
				window.tnToast('Error: ' + (r.error || 'Could not remove participant.'));
			}
		})
		.catch(function(){ window.tnLost('the participant may or may not have been removed', { bids: bid }); });
}
// Apply dialog semantics + control labelling to a server-rendered overlay's
// modal box (idempotent — safe to call on every open). Centralised here so all
// ~15 static modals get role=dialog / aria-modal / aria-labelledby and a
// labelled, typed close button without touching each markup block.
function _tnApplyDialogA11y(ov) {
	if (!ov) return;
	var box = ov.querySelector('.tn-modal-box');
	if (box) {
		if (!box.getAttribute('role')) box.setAttribute('role', 'dialog');
		if (!box.getAttribute('aria-modal')) box.setAttribute('aria-modal', 'true');
		if (!box.hasAttribute('tabindex')) box.setAttribute('tabindex', '-1');
		var title = box.querySelector('.tn-modal-title');
		if (title && !box.getAttribute('aria-labelledby')) {
			if (!title.id) title.id = (ov.id || 'tn-modal') + '-title';
			box.setAttribute('aria-labelledby', title.id);
		}
	}
	var closeBtn = ov.querySelector('.tn-modal-close');
	if (closeBtn) {
		closeBtn.setAttribute('type', 'button');
		if (!closeBtn.getAttribute('aria-label')) closeBtn.setAttribute('aria-label', 'Close');
	}
}
function tnOpenModal(id) {
	var ov = document.getElementById(id);
	if (!ov) return;
	_tnApplyDialogA11y(ov);
	ov._tnPrevFocus = document.activeElement;   // restore on close
	window.tnHideTooltip();   // don't leave a bracket hover card beside the modal
	ov.classList.add('tn-open');
	var box = ov.querySelector('.tn-modal-box');
	if (box) setTimeout(function() { try { box.focus({ preventScroll: true }); } catch (e) { box.focus(); } }, 0);
}
function tnCloseModal(id) {
	var ov = document.getElementById(id);
	if (!ov) return;
	var _prevFocus = ov._tnPrevFocus;
	ov._tnPrevFocus = null;
	var _restore = function() { if (_prevFocus && typeof _prevFocus.focus === 'function') { try { _prevFocus.focus({ preventScroll: true }); } catch (e) { try { _prevFocus.focus(); } catch (e2) {} } } };
	// Sheet-managed overlays (opened via TnMobile.sheet.open) must close through
	// TnMobile.sheet.close so its teardown runs — otherwise the backdrop/keydown/
	// swipe listeners and visualViewport refcount leak. sheet.close handles the
	// desktop-opened case (_tnSheet.mobile === false) like the path below, and also
	// fires onDismiss.
	if (ov._tnSheet && window.TnMobile && TnMobile.sheet) { TnMobile.sheet.close(ov); _restore(); return; }
	ov.classList.remove('tn-open');
	if (ov._tnOnClose) setTimeout(ov._tnOnClose, 0);
	// Autocomplete dropdowns are appended to <body> (see tnFixedAcPosition), so
	// they aren't hidden by the modal closing — close any open ones explicitly.
	document.querySelectorAll('.kn-ac-results.kn-ac-open')
		.forEach(function(d) { d.classList.remove('kn-ac-open'); });
	_restore();
}
function tnShowFeedback(elId, msg, ok) {
	var el = document.getElementById(elId);
	if (!el) return;
	el.textContent = msg;
	el.className = 'tn-feedback ' + (ok ? 'tn-feedback-ok' : 'tn-feedback-err');
	el.style.display = 'block';
}
// A bout pip is a bare dot on screen: name it for screen readers.
function tnLabelBoutPip(pip, i, name, won) {
	pip.setAttribute('aria-label', 'Bout ' + (i + 1) + ': ' + name + ' won');
	pip.setAttribute('aria-pressed', won ? 'true' : 'false');
}
// 1 -> '1st', 2 -> '2nd', 11..13 -> '11th'..'13th', 22 -> '22nd' (mirrors PHP tnOrdinal).
function tnOrdinal(n) {
	n = parseInt(n, 10) || 0;
	var v = Math.abs(n) % 100;
	if (v >= 11 && v <= 13) return n + 'th';
	return n + (['th','st','nd','rd'][v % 10] || 'th');
}
// Bracket display label — style name plus ' (StyleNote)' when set; mirrors the PHP
// bracket card / Run pill format so same-style brackets stay distinguishable.
function tnBracketLabel(br) {
	if (!br) return '';
	var base = (TnConfig.styleLabels || {})[br.Style] || br.Style || '';
	var note = String(br.StyleNote || '').trim();
	// Prefix the bracket's display number and add Teams/Quick markers.
	var n = (TnConfig.bracketNum || {})[br.BracketId];
	var marks = tnBracketMarkers(br);
	return (n ? '#' + n + ' ' : '') + (note ? base + ' (' + note + ')' : base) + (marks.length ? ' \u00b7 ' + marks.join(' \u00b7 ') : '');
}
function tnBracketMarkers(br) {
	var m = [];
	if (!br) return m;
	if (br.Participants === 'team') m.push('Teams');
	if ((parseInt(br.DrawSize, 10) || 0) > 0) { m.push('Quick'); if (!br.Status || br.Status === 'setup') m.push('Draft'); }
	return m;
}
// A dialog's X, Cancel and backdrop: ids <prefix>-close and <prefix>-cancel.
function tnWireDialog(overlayId, prefix, close) {
	var ov = document.getElementById(overlayId);
	close = close || function() { tnCloseModal(overlayId); };
	['-close', '-cancel'].forEach(function(suffix) {
		var b = document.getElementById(prefix + suffix);
		if (b) b.addEventListener('click', function() { close(); });
	});
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) close(); });
}
function tnHideFeedback(elId) {
	var el = document.getElementById(elId);
	if (el) el.style.display = 'none';
}

// ============================================================
// tnConfirm — reusable in-product confirmation modal (replaces
// native confirm()). Reuses the existing .tn-overlay/.tn-modal-*
// chrome so dark mode + styling come for free.
//   tnConfirm({ title, body, confirmLabel, cancelLabel, danger, onConfirm })
//   body is an HTML string. onConfirm fires only on confirm.
//   alertOnly: true hides the Cancel button (informational, single OK).
//   safe: true starts on Cancel (danger does too): for dialogs that open by themselves.
// ============================================================
var _tnConfirmState = { onConfirm: null, keyHandler: null, queue: [] };
function _tnEnsureConfirmModal() {
	var ov = document.getElementById('tn-confirm-overlay');
	if (ov) return ov;
	ov = document.createElement('div');
	ov.className = 'tn-overlay';
	ov.id = 'tn-confirm-overlay';
	ov.innerHTML =
		'<div class="tn-modal-box" style="width:440px;max-width:92vw" role="dialog" aria-modal="true">' +
			'<div class="tn-modal-header">' +
				'<h3 class="tn-modal-title" id="tn-confirm-title">Confirm</h3>' +
				'<button type="button" class="tn-modal-close" id="tn-confirm-x" aria-label="Close">&times;</button>' +
			'</div>' +
			'<div class="tn-modal-body" id="tn-confirm-body"></div>' +
			'<div class="tn-modal-footer">' +
				'<button type="button" class="tn-btn tn-btn-outline" id="tn-confirm-cancel">Cancel</button>' +
				'<button type="button" class="tn-btn tn-btn-primary" id="tn-confirm-ok">Confirm</button>' +
			'</div>' +
		'</div>';
	document.body.appendChild(ov);
	// Static teardown wiring (these never call onConfirm).
	var cancel = function() { _tnCloseConfirm(); };
	ov.querySelector('#tn-confirm-x').addEventListener('click', cancel);
	ov.querySelector('#tn-confirm-cancel').addEventListener('click', cancel);
	ov.addEventListener('click', function(e) { if (e.target === ov) cancel(); });
	return ov;
}
function _tnCloseConfirm() {
	var ov = document.getElementById('tn-confirm-overlay');
	var prevFocus = ov ? ov._tnPrevFocus : null;
	if (ov) { ov.classList.remove('tn-open'); ov._tnPrevFocus = null; }
	if (_tnConfirmState.keyHandler) {
		document.removeEventListener('keydown', _tnConfirmState.keyHandler, true);
		_tnConfirmState.keyHandler = null;
	}
	_tnConfirmState.onConfirm = null;
	// Return focus to the control that opened the confirm (stored by tnOpenModal).
	if (prevFocus && typeof prevFocus.focus === 'function') { try { prevFocus.focus({ preventScroll: true }); } catch (e) {} }
	// onClose (either button, Esc): lets a caller queue the next dialog.
	var oc = _tnConfirmState.onClose;
	_tnConfirmState.onClose = null;
	if (oc) setTimeout(oc, 0);
	// A dialog asked for while this one was open.
	if (_tnConfirmState.queue.length) setTimeout(function() { var n = _tnConfirmState.queue.shift(); if (n) tnConfirm(n); }, 0);
}
function tnConfirm(opts) {
	opts = opts || {};
	var ov = _tnEnsureConfirmModal();
	// One question at a time: replacing an open one would drop its answer (and its key handler).
	if (ov.classList.contains('tn-open')) { _tnConfirmState.queue.push(opts); return; }
	ov.querySelector('#tn-confirm-title').textContent = opts.title || 'Confirm';
	ov.querySelector('#tn-confirm-body').innerHTML = opts.body || '';
	var cancelBtn = ov.querySelector('#tn-confirm-cancel');
	cancelBtn.textContent = opts.cancelLabel || 'Cancel';
	cancelBtn.style.display = opts.alertOnly ? 'none' : '';   // reset on every open
	var okBtn = ov.querySelector('#tn-confirm-ok');
	okBtn.textContent = opts.confirmLabel || 'Confirm';
	okBtn.className = 'tn-btn ' + (opts.danger ? 'tn-btn-danger' : 'tn-btn-primary');
	// Fresh confirm binding (replace node to drop any prior handler so listeners
	// never stack across opens).
	var freshOk = okBtn.cloneNode(true);
	okBtn.parentNode.replaceChild(freshOk, okBtn);
	_tnConfirmState.onConfirm = (typeof opts.onConfirm === 'function') ? opts.onConfirm : null;
	_tnConfirmState.onClose = (typeof opts.onClose === 'function') ? opts.onClose : null;
	freshOk.addEventListener('click', function() {
		var cb = _tnConfirmState.onConfirm;
		_tnCloseConfirm();
		if (cb) cb();
	});
	// Esc cancels. Enter presses whichever button has focus (the browser does that), so Enter
	// on Cancel cancels. An Enter still held down from the control that opened the dialog, or
	// typed before focus has moved into it, answers nothing.
	_tnConfirmState.keyHandler = function(e) {
		if (e.key === 'Escape') { e.preventDefault(); _tnCloseConfirm(); }
		else if (e.key === 'Enter' && (e.repeat || !ov.contains(document.activeElement))) { e.preventDefault(); }
	};
	document.addEventListener('keydown', _tnConfirmState.keyHandler, true);
	tnOpenModal('tn-confirm-overlay');
	// Destructive questions, and ones that appear by themselves (safe), start on Cancel.
	var _start = ((opts.danger || opts.safe) && !opts.alertOnly) ? cancelBtn : freshOk;
	setTimeout(function() { _start.focus(); }, 0);
}

// ============================================================
// Delegated modal keyboard handling for every .tn-overlay:
//   Escape closes the topmost open overlay; Tab is trapped inside it.
// Bound on window (bubble) so it runs after any document-level handler; a
// handler that already dealt with the key (tnConfirm, inline editors) calls
// preventDefault and is left alone here.
// ============================================================
function _tnTopOverlay() {
	var open = document.querySelectorAll('.tn-overlay.tn-open');
	var top = null, topZ = -Infinity;
	for (var i = 0; i < open.length; i++) {
		var z = parseInt(window.getComputedStyle(open[i]).zIndex, 10) || 0;
		if (z >= topZ) { topZ = z; top = open[i]; }   // ties -> later in DOM wins
	}
	return top;
}
window.addEventListener('keydown', function(e) {
	if (e.defaultPrevented || (e.key !== 'Escape' && e.key !== 'Tab')) return;
	var ov = _tnTopOverlay();
	if (!ov) return;
	if (e.key === 'Escape') {
		e.preventDefault();
		if (ov.id === 'tn-confirm-overlay') _tnCloseConfirm();
		else if (ov.id) tnCloseModal(ov.id);
		else if (ov._tnSheet && window.TnMobile && TnMobile.sheet) TnMobile.sheet.close(ov);
		else ov.classList.remove('tn-open');
		return;
	}
	var box = ov.querySelector('.tn-modal-box') || ov;
	var nodes = Array.prototype.filter.call(
		box.querySelectorAll('a[href],area[href],input:not([disabled]),select:not([disabled]),textarea:not([disabled]),button:not([disabled]),[tabindex]:not([tabindex="-1"])'),
		function(n) { return n.getClientRects().length > 0 && window.getComputedStyle(n).visibility !== 'hidden'; }
	);
	if (!nodes.length) { e.preventDefault(); return; }
	var first = nodes[0], last = nodes[nodes.length - 1], act = document.activeElement;
	if (!box.contains(act) || act === box) { e.preventDefault(); (e.shiftKey ? last : first).focus(); }
	else if (e.shiftKey && act === first) { e.preventDefault(); last.focus(); }
	else if (!e.shiftKey && act === last) { e.preventDefault(); first.focus(); }
});
