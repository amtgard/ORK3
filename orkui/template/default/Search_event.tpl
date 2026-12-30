<style>
/* ── Event Search ── all classes prefixed se- ───────────────────────────── */

.se-page { display:flex; flex-direction:column; gap:14px; }

/* ── Header ── */
.se-header {
	display:flex; align-items:center; gap:12px;
	padding:14px 0 6px;
}
.se-header-icon {
	width:42px; height:42px; border-radius:50%;
	background:var(--ork-accent); color:var(--ork-text-on-accent);
	display:flex; align-items:center; justify-content:center;
	font-size:var(--ork-font-size-2xl); flex-shrink:0;
}
.se-header-title {
	font-size:var(--ork-font-size-4xl); font-weight:700; color:var(--ork-text); margin:0;
	background:transparent; border:none; padding:0; border-radius:0; text-shadow:none;
}
html[data-theme="dark"] .se-header-title,
html:not([data-theme="light"]):not([data-theme="dark"]) .se-header-title {
	background:transparent; border:none; color:#e2e8f0; text-shadow:none;
}
.se-header-sub { font-size:var(--ork-font-size-base); color:var(--ork-text-on-ground); margin-top:1px; }

/* ── Search bar ── */
.se-search-card {
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg);
	padding:16px 20px; display:flex; align-items:center; gap:14px;
}
.se-search-label {
	font-size:var(--ork-font-size-base); font-weight:600; color:var(--ork-text-secondary); white-space:nowrap;
	display:flex; align-items:center; gap:6px;
}
.se-search-label i { color:var(--ork-blue-link); }
.se-search-input-wrap { flex:1; position:relative; }
.se-search-input {
	width:100%; padding:8px 12px 8px 36px;
	border:1px solid var(--ork-input-border); border-radius:var(--ork-radius-md);
	font-size:var(--ork-font-size-md); color:var(--ork-text); background:var(--ork-input-bg);
	outline:none; box-sizing:border-box;
	transition:border-color .15s, box-shadow .15s;
}
.se-search-input:focus {
	border-color:var(--ork-blue-link); background:var(--ork-card-bg);
	box-shadow:var(--ork-shadow-focus-wide);
}
.se-search-icon {
	position:absolute; left:10px; top:50%; transform:translateY(-50%);
	color:var(--ork-text-hint); font-size:var(--ork-font-size-base); pointer-events:none;
}
.se-search-hint { font-size:var(--ork-font-size-sm); color:var(--ork-text-hint); white-space:nowrap; }

/* ── Results cards ── */
.se-results-card {
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg);
	overflow:hidden;
}
.se-results-header {
	display:flex; align-items:center; justify-content:space-between;
	padding:10px 16px; border-bottom:1px solid var(--ork-divider);
	background:var(--ork-bg-secondary);
}
.se-results-title {
	font-size:var(--ork-font-size-base); font-weight:700; color:var(--ork-text);
	display:flex; align-items:center; gap:6px;
}
.se-results-title i { color:var(--ork-blue-link); }
.se-results-title.past i { color:var(--ork-text-muted); }
.se-results-count {
	font-size:var(--ork-font-size-sm); color:var(--ork-text-on-ground); background:var(--ork-bg-tertiary);
	padding:2px 8px; border-radius:var(--ork-radius-xl);
}
.se-past-header-right { display:flex; align-items:center; gap:10px; }
.se-all-toggle { display:flex; align-items:center; gap:5px; font-size:var(--ork-font-size-sm); color:var(--ork-text-muted); cursor:pointer; user-select:none; }
.se-all-toggle input { cursor:pointer; }
.se-table {
	width:100%; border-collapse:collapse;
}
.se-table th {
	font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase;
	letter-spacing:.06em; color:var(--ork-text-muted);
	padding:9px 14px; text-align:left;
	border-bottom:1px solid var(--ork-divider); background:var(--ork-bg-secondary);
}
.se-table td {
	padding:10px 14px; font-size:var(--ork-font-size-base); color:var(--ork-text-secondary);
	border-bottom:1px solid var(--ork-divider); vertical-align:middle;
}
.se-table tbody tr:last-child td { border-bottom:none; }
.se-table tbody tr { cursor:pointer; transition:background .12s; }
.se-table tbody tr:hover { background:var(--ork-alert-info-bg); }
.se-table tbody tr:hover td { color:var(--ork-text); }
.se-event-name { font-weight:600; color:var(--ork-text); }
.se-date-badge {
	display:inline-flex; align-items:center; gap:4px;
	background:var(--ork-alert-info-bg); color:var(--ork-link);
	font-size:var(--ork-font-size-xs); font-weight:600;
	padding:2px 7px; border-radius:var(--ork-radius-sm); white-space:nowrap;
}
.se-date-badge i { font-size:var(--ork-font-size-2xs); }
.se-date-past {
	display:inline-flex; align-items:center; gap:4px;
	background:var(--ork-bg-tertiary); color:var(--ork-text-muted);
	font-size:var(--ork-font-size-xs); font-weight:600;
	padding:2px 7px; border-radius:var(--ork-radius-sm); white-space:nowrap;
}
.se-date-past i { font-size:var(--ork-font-size-2xs); }
.se-no-date { font-size:var(--ork-font-size-sm); color:var(--ork-text-hint); font-style:italic; }
.se-rsvp-badge {
	display:inline-flex; align-items:center; gap:4px;
	background:#f0fff4; color:#276749;
	font-size:var(--ork-font-size-xs); font-weight:600;
	padding:2px 7px; border-radius:var(--ork-radius-sm); white-space:nowrap;
}
.se-rsvp-badge i { font-size:var(--ork-font-size-2xs); }
.se-rsvp-badge.se-rsvp-interested { background:#fffbeb; color:#92400e; }
.se-rsvp-none { font-size:var(--ork-font-size-sm); color:var(--ork-text-hint); }

/* ── Empty / loading ── */
.se-empty {
	text-align:center; padding:32px 16px;
	color:var(--ork-text-hint); font-size:var(--ork-font-size-base); font-style:italic;
}
.se-empty i { display:block; font-size:var(--ork-font-size-4xl); margin-bottom:8px; color:var(--ork-text-hint); }
.se-hidden { display:none; }
.se-type-badge {
	display:inline-flex; align-items:center;
	background:var(--ork-badge-purple-bg); color:var(--ork-badge-purple-text);
	font-size:var(--ork-font-size-2xs); font-weight:700;
	padding:1px 6px; border-radius:var(--ork-radius-xs);
	text-transform:uppercase; letter-spacing:.04em;
	margin-left:4px; white-space:nowrap;
}

@media (max-width:768px) {
	.se-search-card { flex-direction:column; align-items:stretch; gap:10px; }
	.se-search-hint { display:none; }
}

/* ── Dark mode overrides ── */
html[data-theme="dark"] .se-search-card,
html[data-theme="dark"] .se-results-card { background: var(--ork-card-bg); border-color: var(--ork-border); }
html[data-theme="dark"] .se-results-header { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .se-results-title { color: var(--ork-text); }
html[data-theme="dark"] .se-results-count { background: var(--ork-bg-tertiary); color: var(--ork-text-on-ground); }
html[data-theme="dark"] .se-search-label { color: var(--ork-text-secondary); }
html[data-theme="dark"] .se-search-input { background: var(--ork-input-bg); border-color: var(--ork-input-border); color: var(--ork-text); }
html[data-theme="dark"] .se-search-input::placeholder { color: var(--ork-text-muted); }
html[data-theme="dark"] .se-search-hint,
html[data-theme="dark"] .se-all-toggle { color: var(--ork-text-muted); }
html[data-theme="dark"] .se-table th { background: var(--ork-bg-secondary); color: var(--ork-text-muted); border-color: var(--ork-border); }
html[data-theme="dark"] .se-table td { color: var(--ork-text-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .se-table tbody tr:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .se-table tbody tr:hover td { color: var(--ork-text); }
html[data-theme="dark"] .se-event-name { color: var(--ork-text); }
html[data-theme="dark"] .se-date-badge { background: rgba(99, 179, 237, 0.18); color: var(--ork-link-bright); }
html[data-theme="dark"] .se-date-past { background: var(--ork-bg-tertiary); color: var(--ork-text-muted); }
html[data-theme="dark"] .se-rsvp-badge { background: rgba(72, 187, 120, 0.18); color: #9ae6b4; }
html[data-theme="dark"] .se-rsvp-badge.se-rsvp-interested { background: rgba(237, 137, 54, 0.20); color: #fbd38d; }
html[data-theme="dark"] .se-rsvp-none,
html[data-theme="dark"] .se-no-date { color: var(--ork-text-muted); }
html[data-theme="dark"] .se-type-badge { background: rgba(159, 122, 234, 0.22); color: var(--ork-badge-purple-text); }
html[data-theme="dark"] .se-empty,
html[data-theme="dark"] .se-empty i { color: var(--ork-text-muted); }
</style>

<div class="se-page">

	<!-- Header -->
	<div class="se-header">
		<div class="se-header-icon"><i class="fas fa-calendar-alt"></i></div>
		<div>
			<h1 class="se-header-title">Event Search</h1>
			<div class="se-header-sub">
				<?php if (!empty($KingdomId) || !empty($ParkId)): ?>
					Events within <?= !empty($ParkId) ? 'this park' : 'this kingdom' ?>
				<?php else: ?>
					Event occurrences across Amtgard
				<?php endif; ?>
			</div>
		</div>
	</div>

	<!-- Search input -->
	<div class="se-search-card">
		<div class="se-search-label"><i class="fas fa-calendar-day"></i> Event</div>
		<div class="se-search-input-wrap">
			<i class="fas fa-search se-search-icon"></i>
			<input type="text" id="se-event-input" class="se-search-input"
				placeholder="Search events by name…"
				autocomplete="off" />
		</div>
		<div class="se-search-hint">Results update as you type</div>
		<input type="hidden" id="se-kingdom-id" value="<?= (int)($KingdomId ?? 0) ?>" />
		<input type="hidden" id="se-park-id"    value="<?= (int)($ParkId ?? 0) ?>" />
		<input type="hidden" id="se-unit-id"    value="<?= (int)($UnitId ?? 0) ?>" />
	</div>

	<!-- Upcoming Events -->
	<div class="se-results-card" id="se-upcoming-card">
		<div class="se-results-header">
			<div class="se-results-title"><i class="fas fa-calendar-check"></i> <span id="se-upcoming-label">Next Upcoming Events</span></div>
			<div class="se-results-count" id="se-upcoming-count" style="display:none"></div>
		</div>
		<table class="se-table">
			<thead>
				<tr><th>Event</th><th>Date</th><th>Kingdom</th><th>Park</th><th>RSVP</th></tr>
			</thead>
			<tbody id="se-upcoming-tbody">
				<tr><td colspan="5" class="se-empty"><i class="fas fa-calendar-alt"></i>Enter a name above to search for events.</td></tr>
			</tbody>
		</table>
	</div>

	<!-- Past Events -->
	<div class="se-results-card se-hidden" id="se-past-card">
		<div class="se-results-header">
			<div class="se-results-title past"><i class="fas fa-history"></i> Past Events</div>
			<div class="se-past-header-right">
				<label class="se-all-toggle"><input type="checkbox" id="se-all-past-toggle"> Show all occurrences</label>
				<div class="se-results-count" id="se-past-count" style="display:none"></div>
			</div>
		</div>
		<table class="se-table">
			<thead>
				<tr><th>Event</th><th>Date</th><th>Kingdom</th><th>Park</th><th>RSVP</th></tr>
			</thead>
			<tbody id="se-past-tbody">
			</tbody>
		</table>
	</div>

</div><!-- /.se-page -->

<script>
(function() {
	var _timer   = null;
	var _current = '';
	var _allPast = false;
	var _kid     = parseInt(document.getElementById('se-kingdom-id').value) || 0;
	var _pid     = parseInt(document.getElementById('se-park-id').value)    || 0;
	var _uid_val = parseInt(document.getElementById('se-unit-id').value)    || 0;

	// XSS escape helper — used everywhere a search-service string is inserted via innerHTML.
	function escHtml(s) {
		if (s == null) return '';
		var d = document.createElement('div');
		d.textContent = String(s);
		return d.innerHTML;
	}

	function formatDate(dateStr) {
		if (!dateStr) return null;
		var d = new Date(dateStr + 'T00:00:00');
		if (isNaN(d.getTime())) return dateStr;
		return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
	}

	function navLink(href, label) {
		return '<a href="' + href + '" onclick="event.stopPropagation()" style="color:inherit;text-decoration:none">'
			+ escHtml(label) + '</a>';
	}

	function buildRow(v, isPast) {
		var name    = v.Name        || '';
		var url     = v.NextDetailId
			? '<?= UIR ?>Event/detail/' + v.EventId + '/' + v.NextDetailId
			: '<?= UIR ?>Event/index/' + v.EventId;
		var dateFmt = v.NextDate ? formatDate(v.NextDate) : null;
		var dateCel;
		if (dateFmt) {
			var cls = isPast ? 'se-date-past' : 'se-date-badge';
			dateCel = '<span class="' + cls + '"><i class="fas fa-calendar"></i>' + dateFmt + '</span>';
		} else {
			dateCel = '<span class="se-no-date">—</span>';
		}
		var kingdomCel = v.KingdomName && v.KingdomId
			? navLink('<?= UIR ?>Kingdom/profile/' + v.KingdomId, v.KingdomName)
			: (v.KingdomName || '');
		var parkCel = v.ParkName && v.ParkId
			? navLink('<?= UIR ?>Park/profile/' + v.ParkId, v.ParkName)
			: (v.ParkName || '');
		var rsvpGoing      = parseInt(v.RsvpGoing)      || 0;
		var rsvpInterested = parseInt(v.RsvpInterested) || 0;
		var rsvpCel;
		if (rsvpGoing === 0 && rsvpInterested === 0) {
			rsvpCel = '<span class="se-rsvp-none">—</span>';
		} else {
			rsvpCel = '';
			if (rsvpGoing      > 0) rsvpCel += '<span class="se-rsvp-badge"><i class="fas fa-check-circle"></i>' + rsvpGoing      + ' going</span> ';
			if (rsvpInterested > 0) rsvpCel += '<span class="se-rsvp-badge se-rsvp-interested"><i class="fas fa-star"></i>' + rsvpInterested + ' interested</span>';
		}
		var nameCel = '<span class="se-event-name">' + escHtml(name) + '</span>';
		if (v.EventType) nameCel += ' <span class="se-type-badge">' + escHtml(v.EventType) + '</span>';
		return '<tr onclick="window.location.href=\'' + url + '\'">'
			+ '<td>' + nameCel + '</td>'
			+ '<td>' + dateCel + '</td>'
			+ '<td>' + kingdomCel + '</td>'
			+ '<td>' + parkCel + '</td>'
			+ '<td>' + rsvpCel + '</td>'
			+ '</tr>';
	}

	function renderResults(upcoming, past) {
		var uTbody  = document.getElementById('se-upcoming-tbody');
		var pTbody  = document.getElementById('se-past-tbody');
		var uCount  = document.getElementById('se-upcoming-count');
		var pCount  = document.getElementById('se-past-count');
		var pCard   = document.getElementById('se-past-card');

		// Upcoming table
		if (upcoming.length === 0) {
			uTbody.innerHTML = '<tr><td colspan="5" class="se-empty">'
				+ '<i class="fas fa-calendar-check"></i>No upcoming events found.</td></tr>';
			uCount.style.display = 'none';
		} else {
			uTbody.innerHTML = upcoming.map(function(v) { return buildRow(v, false); }).join('');
			uCount.textContent = upcoming.length + ' result' + (upcoming.length === 1 ? '' : 's');
			uCount.style.display = '';
		}

		// Past table — only show the card if there are results
		if (past.length === 0) {
			pCard.classList.add('se-hidden');
		} else {
			pCard.classList.remove('se-hidden');
			pTbody.innerHTML = past.map(function(v) { return buildRow(v, true); }).join('');
			pCount.textContent = past.length + ' result' + (past.length === 1 ? '' : 's');
			pCount.style.display = '';
		}
	}

	function doSearch(term) {
		var base = {
			Action: 'Search/Event',
			name:   term.trim(),
			limit:  50
		};
		if (_kid > 0)     base.kingdom_id = _kid;
		if (_pid > 0)     base.park_id    = _pid;
		if (_uid_val > 0) base.unit_id    = _uid_val;

		var upcomingData = null;
		var allData      = null;

		function tryRender() {
			if (upcomingData === null || allData === null) return;
			if (term !== _current) return;

			// Only show events that resolve to a real kingdom or park name
			// (filters orphans whose kingdom_id points to a deleted kingdom)
			function hasLocation(v) {
				return (v.KingdomName && v.KingdomName.trim().length > 0) ||
				       (v.ParkName    && v.ParkName.trim().length    > 0);
			}

			// Upcoming: from today onwards (server already filtered by date_start)
			// Past: all occurrences before today, sorted desc
			var todayStr = new Date().toISOString().slice(0, 10);
			var upcoming = upcomingData.filter(hasLocation);
			var past = allData.filter(function(v) {
					return hasLocation(v) && v.NextDate && v.NextDate.slice(0, 10) < todayStr;
				}).sort(function(a, b) {
				if (!a.NextDate && !b.NextDate) return 0;
				if (!a.NextDate) return 1;
				if (!b.NextDate) return -1;
				return b.NextDate > a.NextDate ? 1 : b.NextDate < a.NextDate ? -1 : 0;
			});

			renderResults(upcoming, past);
		}

		// Request 1: events with a scheduled upcoming date (sorted by date asc)
		$.getJSON('<?= HTTP_SERVICE ?>Search/SearchService.php',
			$.extend({}, base, { date_order: 1, date_start: new Date().toISOString().slice(0,10) }),
			function(data) { upcomingData = data || []; tryRender(); }
		);

		// Request 2: all past occurrences (multi=1 returns one row per calendar detail)
		$.getJSON('<?= HTTP_SERVICE ?>Search/SearchService.php',
			_allPast ? $.extend({}, base, { multi: 1 }) : base,
			function(data) { allData = data || []; tryRender(); }
		);
	}

	function loadDefaults() {
		var base = { Action: 'Search/Event', name: '', limit: 25, date_order: 1, date_start: new Date().toISOString().slice(0, 10) };
		if (_kid > 0)     base.kingdom_id = _kid;
		if (_pid > 0)     base.park_id    = _pid;
		if (_uid_val > 0) base.unit_id    = _uid_val;
		document.getElementById('se-upcoming-count').style.display = 'none';
		document.getElementById('se-past-card').classList.add('se-hidden');
		$.getJSON('<?= HTTP_SERVICE ?>Search/SearchService.php', base, function(data) {
			if (_current.length >= 2) return; // search started while loading
			var upcoming = (data || []).filter(function(v) {
				return (v.KingdomName && v.KingdomName.trim()) || (v.ParkName && v.ParkName.trim());
			});
			var uTbody = document.getElementById('se-upcoming-tbody');
			var uCount = document.getElementById('se-upcoming-count');
			if (upcoming.length === 0) {
				uTbody.innerHTML = '<tr><td colspan="5" class="se-empty"><i class="fas fa-calendar-check"></i>No upcoming events found.</td></tr>';
			} else {
				uTbody.innerHTML = upcoming.map(function(v) { return buildRow(v, false); }).join('');
				uCount.textContent = upcoming.length + ' upcoming';
				uCount.style.display = '';
			}
		});
	}

	function resetTables() {
		loadDefaults();
	}

	loadDefaults();

	document.getElementById('se-all-past-toggle').addEventListener('change', function() {
		_allPast = this.checked;
		doSearch(_current.length >= 2 || _current.length === 0 ? _current : '');
	});

	document.getElementById('se-event-input').addEventListener('input', function() {
		var term = this.value;
		_current = term;
		clearTimeout(_timer);
		if (term.length === 0) { doSearch(''); document.getElementById('se-upcoming-label').textContent = 'Next Upcoming Events'; return; }
		if (term.length < 2) { return; }
		document.getElementById('se-upcoming-label').textContent = 'Upcoming Events';
		_timer = setTimeout(function() { doSearch(term); }, 300);
	});
	// (loadDefaults() above already populated upcoming on page load; no extra search.)
})();
</script>
