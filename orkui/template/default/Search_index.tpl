<style>
/* ── Player Search ── all classes prefixed sr- ─────────────────────────── */

.sr-page { display:flex; flex-direction:column; gap:14px; }

/* ── Header ── */
.sr-header {
	display:flex; align-items:center; gap:12px;
	padding:14px 0 6px;
}
.sr-header-icon {
	width:42px; height:42px; border-radius:50%;
	background:var(--ork-btn-primary-bg); color:var(--ork-text-on-accent);
	display:flex; align-items:center; justify-content:center;
	font-size:var(--ork-font-size-2xl); flex-shrink:0;
}
.sr-header-title {
	font-size:var(--ork-font-size-4xl); font-weight:700; color:var(--ork-text); margin:0;
	background:transparent; border:none; padding:0; border-radius:0; text-shadow:none;
}
html[data-theme="dark"] .sr-header-title {
	background:transparent; border:none; color:var(--ork-text-strong); text-shadow:none;
}
.sr-header-sub { font-size:var(--ork-font-size-base); color:var(--ork-text-on-ground); margin-top:1px; }

/* ── Search bar ── */
.sr-search-card {
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg);
	padding:16px 20px; display:flex; align-items:center; gap:14px;
}
.sr-search-label {
	font-size:var(--ork-font-size-base); font-weight:600; color:var(--ork-text-secondary); white-space:nowrap;
	display:flex; align-items:center; gap:6px;
}
.sr-search-label i { color:var(--ork-blue-link); }
.sr-search-input-wrap {
	flex:1; position:relative;
}
.sr-search-input {
	width:100%; padding:8px 12px 8px 36px;
	border:1px solid var(--ork-input-border); border-radius:var(--ork-radius-md);
	font-size:var(--ork-font-size-md); color:var(--ork-text); background:var(--ork-input-bg);
	outline:none; box-sizing:border-box;
	transition:border-color .15s, box-shadow .15s;
}
.sr-search-input:focus {
	border-color:var(--ork-focus-ring); background:var(--ork-card-bg);
	box-shadow:var(--ork-shadow-focus-wide);
}
.sr-search-icon {
	position:absolute; left:10px; top:50%; transform:translateY(-50%);
	color:var(--ork-text-hint); font-size:var(--ork-font-size-base); pointer-events:none;
}
.sr-search-hint {
	font-size:var(--ork-font-size-sm); color:var(--ork-text-hint); white-space:nowrap;
}

/* ── Results card ── */
.sr-results-card {
	background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg);
	overflow:hidden;
}
.sr-results-header {
	display:flex; align-items:center; justify-content:space-between;
	padding:10px 16px; border-bottom:1px solid var(--ork-divider);
	background:var(--ork-bg-secondary);
}
.sr-results-title {
	font-size:var(--ork-font-size-base); font-weight:700; color:var(--ork-text);
	display:flex; align-items:center; gap:6px;
}
.sr-results-title i { color:var(--ork-blue-link); }
.sr-results-count {
	font-size:var(--ork-font-size-sm); color:var(--ork-text-muted); background:var(--ork-bg-tertiary);
	padding:2px 8px; border-radius:var(--ork-radius-xl);
}
.sr-table {
	width:100%; border-collapse:collapse;
}
.sr-table thead tr {
	background:var(--ork-bg-secondary);
}
.sr-table th {
	font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase;
	letter-spacing:.06em; color:var(--ork-text-muted);
	padding:9px 14px; text-align:left;
	border-bottom:1px solid var(--ork-divider);
}
.sr-table td {
	padding:10px 14px; font-size:var(--ork-font-size-base); color:var(--ork-text-secondary);
	border-bottom:1px solid var(--ork-divider);
	vertical-align:middle;
}
.sr-table tbody tr:last-child td { border-bottom:none; }
.sr-table tbody tr {
	cursor:pointer; transition:background .12s;
}
.sr-table tbody tr:hover { background:var(--ork-alert-info-bg); }
.sr-table tbody tr:hover td { color:var(--ork-text); }

/* Active/inactive states */
.sr-row-inactive td { color:var(--ork-text-hint); font-style:italic; }
.sr-row-inactive:hover td { color:var(--ork-text-muted); }
.sr-badge-inactive {
	display:inline-block; font-size:var(--ork-font-size-2xs); font-weight:600;
	background:var(--ork-badge-gray-bg); color:var(--ork-badge-gray-text); border-radius:var(--ork-radius-sm);
	padding:1px 5px; margin-left:5px; vertical-align:middle;
	font-style:normal;
}

/* Banned state */
.sr-row-banned td { background:var(--ork-bg-danger-soft); }
.sr-row-banned:hover td { background:var(--ork-badge-red-bg); }
.sr-badge-banned {
	display:inline-block; font-size:var(--ork-font-size-2xs); font-weight:600;
	background:var(--ork-btn-danger-bg); color:var(--ork-text-on-accent); border-radius:var(--ork-radius-sm);
	padding:1px 5px; margin-left:5px; vertical-align:middle;
	font-style:normal;
}

/* Player name column */
.sr-player-name { font-weight:600; color:var(--ork-text); }
.sr-row-inactive .sr-player-name { font-weight:400; color:var(--ork-text-hint); }

/* Empty / loading states */
.sr-empty {
	text-align:center; padding:40px 16px;
	color:var(--ork-text-hint); font-size:var(--ork-font-size-base); font-style:italic;
}
.sr-empty i { display:block; font-size:var(--ork-font-size-4xl); margin-bottom:8px; color:var(--ork-text-hint); }

.sr-overflow-warning {
	text-align:center; padding:10px 16px; font-style:normal;
	color:var(--ork-alert-warning-text); background:var(--ork-alert-warning-bg);
	font-size:var(--ork-font-size-base);
}
.sr-overflow-warning i { color:var(--ork-text-warn); }

@media (max-width:768px) {
	.sr-search-card { flex-direction:column; align-items:stretch; gap:10px; }
	.sr-search-hint { display:none; }
	.sr-table th:first-child,
	.sr-table td:first-child { display:none; } /* hide Kingdom on mobile */
}

html[data-theme="dark"] .sr-search-card,
html[data-theme="dark"] .sr-results-card { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .sr-results-header { background: var(--ork-bg-tertiary); border-color: var(--ork-border); }
html[data-theme="dark"] .sr-results-title { color: var(--ork-text); }
html[data-theme="dark"] .sr-results-count { background: var(--ork-bg-tertiary); color: var(--ork-text-muted); }
html[data-theme="dark"] .sr-search-label { color: var(--ork-text-secondary); }
html[data-theme="dark"] .sr-search-input { background: var(--ork-bg); border-color: var(--ork-border); color: var(--ork-text); }
html[data-theme="dark"] .sr-search-hint { color: var(--ork-text-muted); }
html[data-theme="dark"] .sr-table thead tr { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .sr-table th { color: var(--ork-text-muted); border-color: var(--ork-border); }
html[data-theme="dark"] .sr-table td { color: var(--ork-text-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .sr-table tbody tr:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .sr-table tbody tr:hover td { color: var(--ork-text); }
html[data-theme="dark"] .sr-player-name { color: var(--ork-text); }
html[data-theme="dark"] .sr-row-inactive td { color: var(--ork-text-muted); }
html[data-theme="dark"] .sr-row-inactive:hover td { color: var(--ork-text-secondary); }

</style>

<div class="sr-page">

	<!-- Header -->
	<div class="sr-header">
		<div class="sr-header-icon"><i class="fas fa-search"></i></div>
		<div>
			<h1 class="sr-header-title">Player Search</h1>
			<div class="sr-header-sub">
				<?php if (!empty($KingdomId) || !empty($ParkId)): ?>
					Searching within <?= !empty($ParkId) ? 'this park' : 'this kingdom' ?> &mdash; includes inactive players
				<?php else: ?>
					Search across all of Amtgard &mdash; includes inactive players
				<?php endif; ?>
			</div>
		</div>
	</div>

	<!-- Search input -->
	<div class="sr-search-card">
		<div class="sr-search-label"><i class="fas fa-user"></i> Player</div>
		<div class="sr-search-input-wrap">
			<i class="fas fa-search sr-search-icon"></i>
			<input type="text" id="sr-player-input" class="sr-search-input"
				placeholder="Type a player or persona name…"
				autocomplete="off" />
		</div>
		<div class="sr-search-hint">Results update as you type</div>
		<input type="hidden" id="sr-kingdom-id" value="<?= (int)($KingdomId ?? 0) ?>" />
		<input type="hidden" id="sr-park-id"    value="<?= (int)($ParkId ?? 0) ?>" />
	</div>

	<!-- Results -->
	<div class="sr-results-card">
		<div class="sr-results-header">
			<div class="sr-results-title"><i class="fas fa-users"></i> Players</div>
			<div class="sr-results-count" id="sr-count" style="display:none"></div>
		</div>
		<table class="sr-table" id="sr-table">
			<thead>
				<tr>
					<th>Kingdom</th>
					<th>Park</th>
					<th>Player</th>
				</tr>
			</thead>
			<tbody id="sr-tbody">
				<tr><td colspan="3" class="sr-empty"><i class="fas fa-search"></i>Enter a name above to search for players.</td></tr>
			</tbody>
		</table>
	</div>

</div><!-- /.sr-page -->

<script>
(function() {
	var _timer   = null;
	var _current = '';
	var _kid     = parseInt(document.getElementById('sr-kingdom-id').value) || 0;
	var _pid     = parseInt(document.getElementById('sr-park-id').value)    || 0;

	function renderResults(data) {
		var tbody  = document.getElementById('sr-tbody');
		var countEl = document.getElementById('sr-count');

		if (!data || data.length === 0) {
			tbody.innerHTML = '<tr><td colspan="3" class="sr-empty">'
				+ '<i class="fas fa-user-slash"></i>No players found.</td></tr>';
			countEl.style.display = 'none';
			return;
		}

		// Sort: active first, then inactive, banned last
		data.sort(function(a, b) {
			var aBanned = (a.Suspended == 1 && !a.Legend) ? 1 : 0;
			var bBanned = (b.Suspended == 1 && !b.Legend) ? 1 : 0;
			if (aBanned !== bBanned) return aBanned - bBanned;
			if (b.Active !== a.Active) return b.Active - a.Active;
			var pa = (a.Persona || '').toLowerCase();
			var pb = (b.Persona || '').toLowerCase();
			return pa < pb ? -1 : pa > pb ? 1 : 0;
		});

		var html = '';
		for (var i = 0; i < data.length; i++) {
			var v       = data[i];
			var active  = v.Active !== 0;
			var banned  = v.Suspended == 1 && !v.Legend;
			var rowCls  = banned ? ' sr-row-banned' : (active ? '' : ' sr-row-inactive');
			var kingdom = v.KingdomName || '';
			var park    = v.ParkName    || '';
			var persona = v.Persona     || v.UserName || '';
			var badge   = banned ? '<span class="sr-badge-banned">Banned</span>'
			            : (v.Legend ? '<span class="legend-pill">Legend</span>'
			            : (active ? '' : '<span class="sr-badge-inactive">Inactive</span>'));
			var url     = '<?= UIR ?>Player/profile/' + v.MundaneId;

			html += '<tr class="sr-row' + rowCls + '" onclick="window.location.href=\'' + url + '\'">'
				+ '<td>' + kingdom + '</td>'
				+ '<td>' + park + '</td>'
				+ '<td><span class="sr-player-name">' + persona + '</span>' + badge + '</td>'
				+ '</tr>';
		}

		if (data.length >= 100) {
			html += '<tr><td colspan="3" class="sr-overflow-warning">'
				+ '<i class="fas fa-exclamation-triangle"></i>'
				+ '&ensp;Showing the first 100 results &mdash; please refine your search if you don\'t see who you\'re looking for.'
				+ '</td></tr>';
		}
		tbody.innerHTML = html;
		countEl.textContent = data.length >= 100 ? '100+ results' : data.length + ' result' + (data.length === 1 ? '' : 's');
		countEl.style.display = '';
	}

	function doSearch(term) {
		var params = {
			Action:  'Search/Player',
			search:  term.trim(),
			type:    'all',
			IncludeLegend: 1,
			limit:   100,
			token:   '<?= htmlspecialchars($Token ?? '', ENT_QUOTES) ?>'
		};
		if (_kid > 0) params.kingdom_id = _kid;
		if (_pid > 0) params.park_id    = _pid;

		$.getJSON('<?= HTTP_SERVICE ?>Search/SearchService.php', params, function(data) {
			if (term === _current) renderResults(data);
		});
	}

	document.getElementById('sr-player-input').addEventListener('input', function() {
		var term = this.value;
		_current = term;
		clearTimeout(_timer);
		if (term.length < 2) {
			document.getElementById('sr-tbody').innerHTML =
				'<tr><td colspan="3" class="sr-empty"><i class="fas fa-search"></i>Enter a name above to search for players.</td></tr>';
			document.getElementById('sr-count').style.display = 'none';
			return;
		}
		_timer = setTimeout(function() { doSearch(term); }, 300);
	});
})();
</script>
