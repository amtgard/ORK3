// Tournament page: Standings: leaderboard, points configuration, pools to brackets.
// Loaded by Tournametnew_index.tpl, in the order listed there. TnConfig is set by that page.

// ============================================================
// Standings: leaderboard computation + configure points modal
// ============================================================
function tnGetPlacePts(rank) {
	var sp = TnConfig.standingsPoints || [5,4,3,2,1,0,0,0];
	var idx = parseInt(rank) - 1;
	return (idx >= 0 && idx < sp.length) ? (sp[idx] || 0) : 0;
}

function tnBracketCountsForPoints(bid) {
	var bd = (TnConfig.bracketData || {})[bid];
	var st = (bd && bd.Bracket && bd.Bracket.Status) || '';
	return st === 'complete' || st === 'finalized';
}

function tnBracketIsTeam(bid) {
	var bd = (TnConfig.bracketData || {})[bid];
	return !!(bd && bd.Bracket && bd.Bracket.Participants === 'team');
}
function tnIsElimMethod(method) { return method === 'single' || method === 'double'; }
// The leaderboard (place points, identity merge, tie ranks) is computed by the
// server (Tournament::GetLeaderboard); the page only renders TnConfig.leaderboard.
// Teams have their own list so a team never ranks against a person.
function tnLeaderboardEntries(teams) {
	var lb = TnConfig.leaderboard || {};
	return (teams ? lb.Teams : lb.Individuals) || [];
}
// A bracket changed on this screen without a standings refetch: fetch the new
// leaderboard if Standings is showing. A hidden tab refetches when it is opened.
var _tnLbTimer = null;
// Three places fetch the standings. A reply is used only if no newer request has already
// been applied, so a slow old reply cannot put old ranks back.
var _tnStdFetch = { started: 0, applied: 0 };
function tnFetchStandings() {
	var tok = ++_tnStdFetch.started;
	return fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/standings', { credentials: 'same-origin' })
		.then(function(r) { return r.json(); })
		.then(function(d) {
			if (d && d.status === 0) {
				if (tok < _tnStdFetch.applied) d.superseded = true;
				else _tnStdFetch.applied = tok;
			}
			return d;
		});
}
function tnReloadLeaderboard() {
	var panel = document.getElementById('tn-tab-standings');
	if (!panel || panel.style.display === 'none') return;
	clearTimeout(_tnLbTimer);
	_tnLbTimer = setTimeout(function() {
		tnFetchStandings()
			.then(function(d) {
				if (!d || d.status !== 0 || d.superseded || !d.leaderboard) return;
				TnConfig.leaderboard = d.leaderboard;
				tnRenderLeaderboard();
			})
			.catch(function(err) { console.warn('[tn] leaderboard fetch failed', err); });
	}, 300);
}

function tnRenderLeaderboard() {
	var summary = document.getElementById('tn-ldb-pts-summary');
	var sp = TnConfig.standingsPoints || [5,4,3,2,1,0,0,0];
	if (summary) {
		var labels = ['1st','2nd','3rd','4th','5th','6th','7th','8th'];
		summary.textContent = labels.map(function(l,i){ return l+'='+sp[i]; }).filter(function(s,i){ return sp[i] > 0; }).join(', ');
	}
	tnRenderLeaderboardTable(false);
	tnRenderLeaderboardTable(true);
	// Live brackets: what the leaderboard would be if they ended now.
	if (window.tnRenderProvisional) window.tnRenderProvisional();
}
function tnRenderLeaderboardTable(teams) {
	var tbody = document.getElementById(teams ? 'tn-team-leaderboard-body' : 'tn-leaderboard-body');
	var table = document.getElementById(teams ? 'tn-team-leaderboard-table' : 'tn-leaderboard-table');
	if (!tbody || !table) return;
	var recOn = !!TnConfig.canRecommend && !teams;
	var cols = teams ? 4 : (recOn ? 6 : 5);
	var entries = tnLeaderboardEntries(teams);
	// Tear down any previous DataTable first: destroy() puts every row back in
	// the tbody, so the rebuild below replaces all of them, not just one page.
	tnDestroyDataTable(table);
	if (!entries.length) {
		var emptyMsg = Object.keys(TnConfig.standingsData || {}).length
			? 'Points are awarded when a bracket completes.'
			: 'No standings data yet.';
		tbody.innerHTML = '<tr><td colspan="' + cols + '" class="tn-muted" style="text-align:center;padding:20px">' + emptyMsg + '</td></tr>';
		return;
	}
	var rows = '';
	var prevRank = null;
	entries.forEach(function(e) {
		var rankCell = (e.Rank !== prevRank)
			? '<td class="tn-lb-rank">' + e.Rank + '</td>'
			: '<td class="tn-lb-rank-tied">' + e.Rank + '</td>';
		prevRank = e.Rank;
		var nameCell = e.MundaneId > 0
			? '<a href="' + TnConfig.uir + 'Player/profile/' + e.MundaneId + '" class="tn-lb-link" style="font-weight:600">' + tnEsc(e.Alias) + '</a>'
			: '<span style="font-weight:600">' + tnEsc(e.Alias) + '</span>';
		// Teams show who is on them, so two teams with one name are told apart.
		if (teams && e.Members && e.Members.length) {
			nameCell += '<div class="tn-lb-roster tn-muted">' + tnEsc(e.Members.map(function(mm) { return mm.Persona || ''; }).filter(Boolean).join(', ')) + '</div>';
		}
		var recCell = '';
		if (recOn) {
			if (e.MundaneId > 0) {
				var pa = tnEsc(e.Alias || '');
				recCell = '<td style="text-align:center"><span class="tn-rec-actions">'
					+ '<button type="button" class="tn-rec-btn tn-rec-trigger" data-mundane-id="' + e.MundaneId + '" data-persona="' + pa + '" data-award="27"><i class="fas fa-star"></i> Warrior</button>'
					+ '<button type="button" class="tn-rec-btn tn-rec-trigger" data-mundane-id="' + e.MundaneId + '" data-persona="' + pa + '" data-award="33"><i class="fas fa-star"></i> Griffin</button>'
					+ '</span></td>';
			} else {
				recCell = '<td class="tn-muted" style="text-align:center;font-size:12px">—</td>';
			}
		}
		rows += '<tr>'
			+ rankCell
			+ '<td>' + nameCell + '</td>'
			+ (teams ? '' : '<td class="tn-lb-muted">' + tnEsc(e.ParkName || '—') + '</td>')
			+ '<td class="tn-lb-muted" style="text-align:center;font-size:12px">' + tnEsc(String(e.BracketCount)) + '</td>'
			+ '<td class="tn-lb-points" style="text-align:right;font-size:15px">' + tnEsc(String(e.Points)) + '</td>'
			+ recCell
			+ '</tr>';
	});
	tbody.innerHTML = rows;
	tnInitDataTable(table, {
		csvName: teams ? 'Tournament Team Leaderboard' : 'Tournament Leaderboard',
		columnDefs: recOn ? [{ targets: -1, orderable: false, searchable: false }] : []
	});
}

// Per-bracket standings pills + tables, rendered from TnConfig.standingsData so a
// refresh (tnRefreshStandings) can rebuild them without a page reload. Mirrors the
// former PHP-rendered markup (pid shield, warrior pills, team rosters, tie spacers).
function tnRenderStandingsTables() {
	var pillsWrap    = document.getElementById('tn-standings-pills');
	var sectionsWrap = document.getElementById('tn-standings-sections');
	if (!pillsWrap || !sectionsWrap) return;
	var sd    = TnConfig.standingsData || {};
	var bmap  = TnConfig.bracketData   || {};
	// The first standings turn the greyed "Export Results" into the real link.
	var _exOff = document.getElementById('tn-export-disabled');
	if (_exOff && Object.keys(sd).some(function(k) { return (sd[k] || []).length; })) {
		var _exA = document.createElement('a');
		_exA.className = 'tn-btn tn-btn-ghost tn-btn-sm';
		_exA.href = _exOff.getAttribute('data-href');
		_exA.setAttribute('data-tip', 'Download an .xlsx workbook of every bracket');
		_exA.setAttribute('data-tip-right', '');
		_exA.style.cssText = 'flex-shrink:0;display:inline-flex;align-items:center;gap:6px;text-decoration:none';
		_exA.innerHTML = _exOff.innerHTML;
		_exOff.parentNode.replaceChild(_exA, _exOff);
	}
	var canManage    = !!TnConfig.canManage;
	var canRecommend = !!TnConfig.canRecommend;
	var flag = function(v) { return !!v && v !== '0'; };

	// Remember the active pill so a re-render keeps the user's selection.
	var activeBtn = pillsWrap.querySelector('.tn-bk-pill-active');
	var activeBid = activeBtn ? String(activeBtn.dataset.bid) : 'leaderboard';

	pillsWrap.querySelectorAll('.tn-bk-pill').forEach(function(p) {
		if (p.dataset.bid !== 'leaderboard') p.remove();
	});

	var pillsHtml = '', sectionsHtml = '';
	Object.keys(sd).forEach(function(bid) {
		var rows = sd[bid] || [];
		var br = (bmap[bid] && bmap[bid].Bracket) ? bmap[bid].Bracket : null;
		var sl = br ? tnBracketLabel(br) : ('Bracket ' + bid);
		var ml = br ? ((TnConfig.methodLabels || {})[br.Method] || br.Method || '') : '';
		var isIronman = !!(br && br.Method === 'ironman');
		pillsHtml += '<button class="tn-bk-pill" data-bid="' + bid + '" onclick="tnStandingsPillClick(this,' + bid + ')">'
			+ tnEsc(sl) + (ml ? ' &mdash; ' + tnEsc(ml) : '') + '</button>';

		var html = '<div class="tn-standings-section" data-stbid="' + bid + '" style="display:none">';
		// Ranked pools (ironman, round robin, Swiss) can seed a playoff from their standings.
		if (canManage && rows.length && br && (isIronman || br.Method === 'round-robin' || br.Method === 'swiss')) {
			html += '<div style="margin-bottom:12px">'
				+ '<button class="tn-btn tn-btn-primary tn-btn-sm" onclick="tnOpenPoolsToBracketsModal(' + parseInt(bid, 10) + ', ' + rows.length + ')">'
				+ '<i class="fas fa-sitemap"></i> Pools to Brackets</button></div>';
		}
		if (!rows.length) {
			html += '<div class="tn-empty">No standings yet.</div></div>';
			sectionsHtml += html;
			return;
		}
		var tid = 'tn-standings-table-' + bid;
		var isElim = !!(br && tnIsElimMethod(br.Method));
		var isPointsB = !!(br && br.Method === 'points');
		var isSwissB = !!(br && br.Method === 'swiss');
		var anyTbp = rows.some(function(r) { return (parseInt(r.TiebreakPoints, 10) || 0) > 0; });
		var settled = tnBracketCountsForPoints(bid);
		// Elimination places exist only once the final is decided; until then the
		// fighters still in are listed as such (two "1st"s before the final misled).
		var elimLive = isElim && !settled;
		var aliveCount = 0;
		if (elimLive) {
			var _bestRank = rows.length ? (parseInt(rows[0].Rank, 10) || 0) : 0;
			rows.forEach(function(r) { if ((parseInt(r.Rank, 10) || 0) === _bestRank) aliveCount++; });
		}
		if (isElim) {
			html += '<p class="tn-std-key">' + (elimLive
				? 'Places and <strong>Place Pts</strong> are set when the final is decided. Until then, fighters still in the bracket are shown as ' + (aliveCount === 2 ? '<strong>Finalist</strong>' : '<strong>Still in</strong>') + '.'
				: '<strong>Place Pts</strong> are what each finishing place adds to the tournament leaderboard.') + '</p>';
		} else if (isSwissB) {
			html += '<p class="tn-std-key"><strong>Pts</strong> are match points (3 a win, 1 a tie, a bye counts as a win). Tiebreaks: Buchholz (opponents\u2019 points), Sonneborn-Berger, head-to-head, fought wins, then tiebreaker match points. A bye adds nothing to tiebreaks. <strong>Place Pts</strong> count once the bracket is complete.</p>';
		} else if (isPointsB) {
			html += '<p class="tn-std-key"><strong>Total</strong> is the sum of every round\u2019s score. Fighters with no score, and disqualified fighters, are not placed.</p>';
		} else if (isIronman) {
			html += '<p class="tn-std-key">Ranked by <strong>Wins</strong>, then <strong>Max Streak</strong> (most wins in a row holding a ring). Fighters level on both share the place. <strong>Cur Streak</strong> is the run they are on now: it ends when someone beats them in their ring, or when they withdraw.</p>';
		} else if (br && br.Method === 'round-robin') {
			html += '<p class="tn-std-key"><strong>Pts</strong> rank fighters inside this bracket (3 per win, 1 per tie). Fighters level on points are split by fewest losses, then by tiebreaker match points; head-to-head results are not used. Fighters still level share the place. <strong>Place Pts</strong> are what the finishing place adds to the tournament leaderboard once the bracket is complete.</p>';
		} else if (!isIronman) {
			html += '<p class="tn-std-key"><strong>Pts</strong> rank fighters inside this bracket (3 per win, 1 per tie). <strong>Place Pts</strong> are what the finishing place adds to the tournament leaderboard once the bracket is complete.</p>';
		}
		html += '<table class="tn-table tn-standings-table" id="' + tid + '"><thead><tr>'
			+ '<th>Rank</th>'
			+ '<th>Participant</th>'
			+ '<th>Park</th>'
			+ (isPointsB ? '<th style="text-align:right">Total</th>' : '<th style="text-align:center">Wins</th>');
			if (isPointsB) {
				html += '<th style="text-align:right"><span data-tip="Leaderboard points for this finishing place, counted once the bracket is complete" data-tip-right>Place Pts</span></th>';
			} else if (isIronman) {
			html += '<th style="text-align:center">Max Streak</th>'
				+ '<th style="text-align:center">Cur Streak</th>'
				+ '<th style="text-align:right"><span data-tip="Leaderboard points for this finishing place, counted once the bracket is complete" data-tip-right>Place Pts</span></th>';
		} else {
			html += '<th style="text-align:center">L</th>'
				+ '<th style="text-align:center">T</th>'
				+ '<th style="text-align:center">Byes</th>'
				+ (isElim ? '' : '<th style="text-align:center"><span data-tip="Match points in this bracket: 3 per win, 1 per tie">Pts</span></th>')
				+ (isSwissB ? '<th style="text-align:center"><span data-tip="Buchholz: the match points of everyone this fighter met">Buch</span></th><th style="text-align:center"><span data-tip="Sonneborn-Berger: points of opponents beaten, plus half for opponents drawn">SB</span></th>' : '')
				+ (anyTbp ? '<th style="text-align:center"><span data-tip="Tiebreaker match points (only used to split a tie)">TB</span></th>' : '')
				+ '<th style="text-align:right"><span data-tip="Leaderboard points for this finishing place, counted once the bracket is complete" data-tip-right>Place Pts</span></th>';
		}
		if (canRecommend) html += '<th class="no-export" style="text-align:center">Recommend for&hellip;</th>';
		html += '</tr></thead><tbody>';

		var prevRank = null, tieCount = 0;
		rows.forEach(function(r) {
			var rank = parseInt(r.Rank, 10) || 0;
			// First row after a tie group gets a gap (shown only in rank order).
			var tieGap = (prevRank !== null && rank !== prevRank && tieCount > 1);
			if (prevRank === null || rank !== prevRank) tieCount = 0;
			tieCount++;
			prevRank = rank;

			var isTeam  = flag(r.IsTeam);
			var members = r.Members || [];
			var pnum    = parseInt(r.ParticipantNumber, 10) || 0;

			var partCell = '';
			if (pnum > 0 && !isTeam) partCell += '<span class="tn-pid" data-tip="Player #' + pnum + ' — same number across every bracket">' + pnum + '</span>';
			partCell += tnEsc(r.Alias || '—');
			if (isTeam) {
				partCell += '<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle"><span class="tn-pill tn-pill-team-wl" data-tip="Team warrior level: members’ Warrior levels added up">Lv ' + (parseInt(r.TeamWarriorLevel, 10) || 0) + '</span></span>';
				if (members.length) partCell += '<button type="button" class="tn-team-roster-btn" onclick="tnToggleRoster(this)" data-roster-count="' + members.length + '" aria-expanded="false" data-tip="Show or hide who is on this team">' + tnRosterBtnHtml(members.length, false) + '</button>'
					+ tnTeamRosterSrc(members);
			} else {
				// Warrior/award pills (mirror PHP tnParticipantPills)
				var pills = '';
				var wc = parseInt(r.WarriorCount, 10) || 0;
				if (wc > 0) pills += '<span class="tn-pill tn-pill-warrior" data-tip="Order of the Warrior x' + wc + '">' + Math.min(wc, 10) + '</span>';
				if (flag(r.IsWarlord))     pills += '<span class="tn-pill tn-pill-warlord" data-tip="Warlord">W</span>';
				if (flag(r.IsKnightSword)) pills += '<span class="tn-pill tn-pill-knight" data-tip="Knight of the Sword">K</span>';
				if (pills) partCell += '<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle">' + pills + '</span>';
			}

			var _alive = elimLive && rank === (parseInt(rows[0].Rank, 10) || 0);
			var _placed = r.Placed !== false && rank > 0;
			var _rst = String(r.Status || 'active').toLowerCase();
			if (_rst === 'withdrawn' || _rst === 'disqualified') partCell += '<span class="tn-pstatus-pill tn-pstatus-pill-' + _rst + '" data-tip="' + (_rst === 'withdrawn' ? 'Withdrawn' : 'Disqualified') + '">' + (_rst === 'withdrawn' ? 'WD' : 'DQ') + '</span>';
			var rankCell = elimLive
				? (_alive ? '<span class="tn-std-alive">' + (aliveCount === 2 ? 'Finalist' : 'Still in') + '</span>' : '<span class="tn-muted">Out</span>')
				: (_placed ? String(rank) : '<span class="tn-muted" data-tip="Not placed">&ndash;</span>');
			html += '<tr' + (tieGap && !elimLive ? ' class="tn-tie-gap"' : '') + '>'
				+ '<td class="tn-muted" style="font-weight:700" data-order="' + (_placed ? rank : 9999) + '">' + rankCell + '</td>'
				+ '<td style="font-weight:600">' + partCell + '</td>'
				+ '<td class="tn-muted">' + (isTeam ? '—' : (tnEsc(r.ParkName || '') || '—')) + '</td>'
				+ (isPointsB
					? '<td class="tn-std-pts" style="text-align:right;font-weight:800" data-order="' + (Number(r.Total != null ? r.Total : r.Points) || 0) + '">' + (Number(r.Total != null ? r.Total : r.Points) || 0).toFixed(2) + '</td>'
					: '<td class="tn-std-win" style="text-align:center;font-weight:700">' + (parseInt(r.Wins, 10) || 0) + '</td>');
				if (isPointsB) {
					// Total and Place Pts only: points brackets have no wins or losses.
				} else if (isIronman) {
				html += '<td style="text-align:center;font-weight:700;color:#d69e2e">' + (parseInt(r.MaxStreak, 10) || 0) + '</td>'
					+ '<td class="tn-std-win" style="text-align:center">' + (parseInt(r.CurrentStreak, 10) || 0) + '</td>';
			} else {
				var _ls = parseInt(r.Losses, 10) || 0;
				html += '<td class="' + (_ls ? 'tn-std-loss' : 'tn-muted') + '" style="text-align:center">' + _ls + '</td>'
					+ '<td class="tn-muted" style="text-align:center">' + (parseInt(r.Ties, 10) || 0) + '</td>'
					+ '<td class="tn-muted" style="text-align:center">' + (parseInt(r.Byes, 10) || 0) + '</td>'
					+ (isElim ? '' : '<td class="tn-std-pts" style="text-align:center;font-weight:800">' + (parseInt(r.Points, 10) || 0) + '</td>')
					+ (isSwissB ? '<td class="tn-muted" style="text-align:center">' + (r.Buchholz != null ? r.Buchholz : '&ndash;') + '</td><td class="tn-muted" style="text-align:center">' + (r.SonnebornBerger != null ? (Math.round(Number(r.SonnebornBerger) * 10) / 10) : '&ndash;') + '</td>' : '')
					+ (anyTbp ? '<td class="tn-muted" style="text-align:center">' + (parseInt(r.TiebreakPoints, 10) || 0) + '</td>' : '');
					}
			html += (elimLive || !_placed)
				? '<td class="tn-muted" style="text-align:right"' + (!_placed && !elimLive ? ' data-tip="Not placed, so no place points" data-tip-right' : '') + '>&mdash;</td>'
				: '<td style="text-align:right;font-weight:800" class="tn-std-placepts" data-place-rank="' + rank + '">' + tnGetPlacePts(rank) + '</td>';
			if (canRecommend) {
				var mid = parseInt(r.MundaneId, 10) || 0;
				if (mid > 0) {
					var pa = tnEsc(r.Alias || '');
					html += '<td style="text-align:center"><span class="tn-rec-actions">'
						+ '<button type="button" class="tn-rec-btn tn-rec-trigger" data-mundane-id="' + mid + '" data-persona="' + pa + '" data-award="27"><i class="fas fa-star"></i> Warrior</button>'
						+ '<button type="button" class="tn-rec-btn tn-rec-trigger" data-mundane-id="' + mid + '" data-persona="' + pa + '" data-award="33"><i class="fas fa-star"></i> Griffin</button>'
						+ '</span></td>';
				} else {
					html += '<td style="text-align:center"><span class="tn-muted" style="font-size:12px">&mdash;</span></td>';
				}
			}
			html += '</tr>';
		});
		html += '</tbody></table></div>';
		sectionsHtml += html;
	});

	pillsWrap.insertAdjacentHTML('beforeend', pillsHtml);
	sectionsWrap.querySelectorAll('table.tn-standings-table').forEach(tnDestroyDataTable);
	sectionsWrap.innerHTML = sectionsHtml;
	sectionsWrap.querySelectorAll('table.tn-standings-table').forEach(function(t) {
		tnInitDataTable(t, {
			csvName: 'Bracket Standings',
			columnDefs: canRecommend ? [{ targets: -1, orderable: false, searchable: false }] : [],
			dt: {
				// The table sits in its own sideways scroller (.tn-std-scroll) so wide standings
				// can be swiped on a phone; the toolbar and paging stay put.
				dom: "<'ork-dt-top'lf>r<'tn-std-scroll orn-scroll-x't><'ork-dt-bot'ip>",
				// Tie-group gaps only make sense in the default rank order.
				drawCallback: function() {
					var o = this.api().order();
					t.classList.toggle('tn-rank-ordered', !o.length || (o[0][0] === 0 && o[0][1] === 'asc'));
				}
			}
		});
	});

	// Restore the previous selection; fall back to the leaderboard if it vanished.
	if (activeBid !== 'leaderboard' && !(activeBid in sd)) activeBid = 'leaderboard';
	pillsWrap.querySelectorAll('.tn-bk-pill').forEach(function(b) {
		b.classList.toggle('tn-bk-pill-active', String(b.dataset.bid) === activeBid);
	});
	tnShowStandings(activeBid);
}

// Refresh button: refetch standings + points from the server and re-render the
// leaderboard and per-bracket tables in place (no page reload).
function tnRefreshStandings(btn, quiet) {
	var icon = btn ? btn.querySelector('i') : null;
	if (btn) btn.disabled = true;
	if (icon) icon.classList.add('fa-spin');
	var done = function() {
		if (btn) btn.disabled = false;
		if (icon) icon.classList.remove('fa-spin');
	};
	// Resolves true on success, false on failure (the Standings-tab wrapper re-marks stale).
	return tnFetchStandings()
		.then(function(d) {
			done();
			if (!d || d.status !== 0) {
				window.tnToast('Error: ' + ((d && d.error) || 'Could not refresh standings'));
				return false;
			}
			if (d.superseded) return true;   // a newer reply is already on screen
			TnConfig.standingsData = d.standings || {};
			if (Array.isArray(d.points) && d.points.length) TnConfig.standingsPoints = d.points;
			if (d.leaderboard) TnConfig.leaderboard = d.leaderboard;
			// Patch bracket meta so pills label correctly even for brackets created after page load.
			if (!TnConfig.bracketData) TnConfig.bracketData = {};
			(d.brackets || []).forEach(function(b) {
				var bid = parseInt(b.BracketId, 10) || 0;
				if (bid <= 0) return;
				if (!TnConfig.bracketData[bid]) TnConfig.bracketData[bid] = {};
				if (!TnConfig.bracketData[bid].Bracket) TnConfig.bracketData[bid].Bracket = { BracketId: bid };
				TnConfig.bracketData[bid].Bracket.Style  = b.Style;
				TnConfig.bracketData[bid].Bracket.Method = b.Method;
				TnConfig.bracketData[bid].Bracket.StyleNote = b.StyleNote || '';
				if (b.Status) TnConfig.bracketData[bid].Bracket.Status = b.Status;
			});
			tnRenderLeaderboard();
			tnRenderStandingsTables();
			if (!quiet) window.tnToast('Standings refreshed');
			return true;
		})
		.catch(function(err) { console.warn('[tn] standings refresh failed', err); done(); window.tnToast('Could not reach the server, so the standings were not refreshed.'); return false; });
}

document.addEventListener('DOMContentLoaded', function() {
	tnRenderLeaderboard();
	tnRenderStandingsTables();
});


// ---- Configure Standings Modal ----
(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-configstandings-overlay';

	window.tnOpenConfigStandingsModal = function() {
		tnHideFeedback('tn-cs-feedback');
		// Pre-fill inputs from current TnConfig values
		document.querySelectorAll('.tn-cs-pts-input').forEach(function(inp) {
			var idx = parseInt(inp.dataset.idx);
			inp.value = (TnConfig.standingsPoints && TnConfig.standingsPoints[idx] !== undefined)
				? TnConfig.standingsPoints[idx] : 0;
		});
		tnOpenAsSheet(OVERLAY, {});
	};

	['tn-cs-close','tn-cs-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});
	var ov = document.getElementById(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });

	var submitBtn = document.getElementById('tn-cs-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn = this;
			var pts = [];
			document.querySelectorAll('.tn-cs-pts-input').forEach(function(inp) {
				pts.push(Math.max(0, Math.round((parseFloat(inp.value) || 0) * 2) / 2));
			});
			if (pts.length !== 8) { tnShowFeedback('tn-cs-feedback','Invalid input.',false); return; }
			btn.disabled = true;
			var fd = new FormData();
			fd.append('Points', JSON.stringify(pts));
			fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/savestandingspoints', {method:'POST',body:fd})
				.then(function(r) { return r.json(); })
				.then(function(d) {
					btn.disabled = false;
					if (d && d.status === 0) {
						TnConfig.standingsPoints = d.points || pts;
						tnRefreshStandings(null, true);
						// Re-render Place Pts columns on visible bracket standings
						tnUpdatePlacePtsCols();
						tnShowFeedback('tn-cs-feedback','Saved!',true);
						setTimeout(function() { tnCloseModal(OVERLAY); }, 600);
					} else {
						tnShowFeedback('tn-cs-feedback',(d&&d.error)?d.error:'Failed to save.',false);
					}
				})
				.catch(function() { btn.disabled=false; tnShowFeedback('tn-cs-feedback', window.tnLostText('the points may or may not have saved', { reload: true }), false); window.tnResync({ reload: true }); });
		});
	}
})();

(function() {
	if (!TnConfig.canManage) return;
	var OVERLAY = 'tn-poolstobrackets-overlay';

	// A tie at the cut: offer the way out under the message (a tiebreaker for that place in a
	// round robin / Swiss pool, or a Top X that does not split the tie).
	function cutTieActions(srcBid, ct) {
		var fb = document.getElementById('tn-p2b-feedback');
		var row = document.getElementById('tn-p2b-cuttie');
		if (!row && fb && fb.parentNode) { row = document.createElement('div'); row.id = 'tn-p2b-cuttie'; row.className = 'tn-p2b-cuttie'; fb.parentNode.insertBefore(row, fb.nextSibling); }
		if (!row) return;
		row.innerHTML = '';
		row.hidden = !ct;
		if (!ct) return;
		var rank = parseInt(ct.rank, 10) || 0;
		if (ct.canBreak && rank > 0) {
			var tb = document.createElement('button');
			tb.type = 'button';
			tb.className = 'tn-btn tn-btn-primary tn-btn-sm';
			tb.innerHTML = '<i class="fas fa-medal" aria-hidden="true"></i> Run a tiebreaker for place ' + rank;
			var runTb = function() {
				tb.disabled = true;
				var fd = new FormData();
				fd.append('BracketId', srcBid);
				fd.append('ForRank', rank);
				if (window.tnTagAction) window.tnTagAction(fd);
				fetch(TnConfig.uir + 'TournamentAjax/tournament/' + TnConfig.tournamentId + '/roundrobintiebreaker', { method: 'POST', body: fd, credentials: 'same-origin' })
					.then(function(r) { return r.json(); })
					.then(function(d) {
						if (!d || d.status !== 0) { tb.disabled = false; tnShowFeedback('tn-p2b-feedback', (d && d.error) || 'Could not start the tiebreaker.', false); return; }
						if (typeof d.seq === 'number' && window.tnCollabBumpSeq) window.tnCollabBumpSeq(d.seq);
						tnCloseModal(OVERLAY);
						window.tnToast((d.note ? d.note + ' ' : '') + 'Tiebreaker for place ' + rank + ' drawn: fight it in Run Tournament, then use Pools to Brackets again.', 8000);
						if (window.tnBracketChanged) window.tnBracketChanged(srcBid);
					})
					.catch(function() { tb.disabled = false; tnShowFeedback('tn-p2b-feedback', window.tnLostText('the tiebreaker may or may not have been drawn', { bids: srcBid }), false); window.tnResync({ bids: srcBid }); });
			};
			// Say what it does to the pool first: a finished pool runs again until the
			// tiebreaker is fought, and accepted joint winners can stop being joint.
			tb.onclick = function() {
				var sb = ((TnConfig.bracketData || {})[srcBid] || {}).Bracket || {};
				var fin = sb.Status === 'finalized' || sb.Status === 'complete';
				var joint = rank === 1 && parseInt(sb.TiebreakerDeclined || 0, 10) === 1;
				var names = (ct.names || []).map(function(n) { return tnEsc(n); }).join(', ');
				tnConfirm({
					title: 'Run a tiebreaker for place ' + rank + '?',
					body: '<p style="margin:0 0 8px">' + names + ' each fight each other once; the result splits place ' + rank + '.</p>'
						+ (fin ? '<p style="margin:0 0 8px">This pool is finished: it reopens until the tiebreaker is fought, and its standings are not final until then. Finish it again afterwards.</p>' : '')
						+ (joint ? '<p class="tn-confirm-warn" style="margin:0"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> ' + names + ' were accepted as joint winners. The tiebreaker decides first place between them, so they will no longer share it.</p>' : ''),
					confirmLabel: 'Run tiebreaker',
					danger: joint,
					onConfirm: runTb
				});
			};
			row.appendChild(tb);
		}
		(ct.topX || []).forEach(function(x) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'tn-btn tn-btn-outline tn-btn-sm';
			b.textContent = 'Take Top ' + x;
			b.onclick = function() { document.getElementById('tn-p2b-topx').value = x; cutTieActions(srcBid, null); tnHideFeedback('tn-p2b-feedback'); };
			row.appendChild(b);
		});
	}

	window.tnOpenPoolsToBracketsModal = function(srcBid, poolSize) {
		tnHideFeedback('tn-p2b-feedback');
		cutTieActions(srcBid, null);
		document.getElementById('tn-p2b-source-bid').value = srcBid;
		// Only active, placed fighters move on: count those, and name who is left out.
		var rows = (TnConfig.standingsData || {})[srcBid] || [];
		var eligible = 0, excluded = [];
		// Withdrawn on the roster after the pool finished: keeps the pool place, not promoted
		// (the same rule the server applies).
		var rosterSt = {};
		(TnConfig.registrants || []).forEach(function(g) {
			var n = parseInt(g.ParticipantNumber, 10) || 0;
			if (n > 0) rosterSt[n] = String(g.Status || 'active').toLowerCase();
		});
		rows.forEach(function(r) {
			var st = String(r.Status || 'active').toLowerCase();
			var rs = rosterSt[parseInt(r.ParticipantNumber, 10) || 0] || '';
			if ((st === 'active' || st === '') && (rs === 'withdrawn' || rs === 'disqualified')) st = rs;
			if (st === 'disqualified' || st === 'withdrawn') excluded.push((r.Alias || '?') + ' (' + st + ')');
			else if (r.Placed === false) excluded.push((r.Alias || '?') + ' (not placed)');
			else eligible++;
		});
		if (!rows.length) eligible = parseInt(poolSize) || 0;
		var ps = Math.max(2, eligible);
		var topx = document.getElementById('tn-p2b-topx');
		topx.max = ps;
		topx.value = Math.min(8, ps);
		var note = document.getElementById('tn-p2b-pool-note');
		if (note) note.textContent = '(of ' + eligible + ' eligible in the pool)';
		var exNote = document.getElementById('tn-p2b-excluded');
		if (!exNote && topx.parentNode) { exNote = document.createElement('p'); exNote.id = 'tn-p2b-excluded'; exNote.className = 'tn-muted tn-p2b-excluded'; topx.parentNode.appendChild(exNote); }
		if (exNote) { exNote.textContent = excluded.length ? 'Left out: ' + excluded.join(', ') + '.' : ''; exNote.hidden = !excluded.length; }
		// The pool's places are final only once it is finished.
		var _sbd = (TnConfig.bracketData || {})[srcBid];
		var _sst = _sbd && _sbd.Bracket ? _sbd.Bracket.Status : '';
		var _sub = document.getElementById('tn-p2b-submit');
		var _done = (_sst === 'complete' || _sst === 'finalized');
		if (_sub) _sub.disabled = !_done || eligible < 2;
		if (!_done) tnShowFeedback('tn-p2b-feedback', 'Finish the pool first: its places are not final while it is still running (Run Tournament > Finish).', false);
		else if (eligible < 2) tnShowFeedback('tn-p2b-feedback', 'Fewer than 2 eligible fighters in this pool.', false);
		document.getElementById('tn-p2b-method').value = 'single';
		document.getElementById('tn-p2b-seed').value = 'standing';
		tnOpenAsSheet(OVERLAY, {});
	};

	['tn-p2b-close','tn-p2b-cancel'].forEach(function(id) {
		var el = document.getElementById(id);
		if (el) el.addEventListener('click', function() { tnCloseModal(OVERLAY); });
	});
	var ov = document.getElementById(OVERLAY);
	if (ov) ov.addEventListener('click', function(e) { if (e.target === ov) tnCloseModal(OVERLAY); });

	var submitBtn = document.getElementById('tn-p2b-submit');
	if (submitBtn) {
		submitBtn.addEventListener('click', function() {
			var btn = this;
			var srcBid = parseInt(document.getElementById('tn-p2b-source-bid').value) || 0;
			var method = document.getElementById('tn-p2b-method').value;
			var topx   = parseInt(document.getElementById('tn-p2b-topx').value) || 0;
			var seed   = document.getElementById('tn-p2b-seed').value;
			if (!srcBid)  { tnShowFeedback('tn-p2b-feedback','Missing source bracket.',false); return; }
			if (topx < 2) { tnShowFeedback('tn-p2b-feedback','Take at least 2 players.',false); return; }
			if (method === 'double' && topx < 3) { tnShowFeedback('tn-p2b-feedback','Double elimination needs at least 3 players.',false); return; }
			btn.disabled = true;
			cutTieActions(srcBid, null);
			tnShowFeedback('tn-p2b-feedback','Creating bracket\u2026',true);
			var fd = new FormData();
			fd.append('TournamentId', TnConfig.tournamentId);
			fd.append('Method', method);
			fd.append('TopX', topx);
			fd.append('SeedMethod', seed);
			fetch(TnConfig.uir + 'TournamentAjax/bracket/' + srcBid + '/poolstobrackets', {method:'POST',body:fd})
				.then(function(r) { return r.json(); })
				.then(function(d) {
					if (d && d.status === 0) {
						var lo = (d.leftOut || []).map(function(x) { return (x.Name || '?') + ': ' + (x.Reason || 'left out'); });
						tnShowFeedback('tn-p2b-feedback', 'Bracket created!' + (lo.length ? ' Left out: ' + lo.join(', ') + '.' : ''), true);
						sessionStorage.setItem('tnOpenTab','brackets');
						setTimeout(function() { window.location.reload(); }, lo.length ? 2500 : 500);
					} else {
						btn.disabled = false;
						tnShowFeedback('tn-p2b-feedback',(d&&d.error)?d.error:'Failed to create bracket.',false);
						if (d && d.cutTie) cutTieActions(srcBid, d.cutTie);
					}
				})
				.catch(function() { btn.disabled=false; tnShowFeedback('tn-p2b-feedback', window.tnLostText('the bracket may or may not have been created', { reload: true }), false); window.tnResync({ reload: true }); });
		});
	}
})();

function tnUpdatePlacePtsCols() {
	// Rebuild the bracket standings tables: they are DataTables, so off-page rows
	// aren't in the DOM and cached sort data would go stale if patched in place.
	tnRenderStandingsTables();
}
