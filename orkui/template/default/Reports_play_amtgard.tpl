<?php
/* Park searches on play.amtgard.com. Data: PlayStats::Summary(). ORK admins only. */
$_days  = (int)$Report['Days'];
$_total = $Report['Total'];
$_pct   = static fn ($n, $of) => $of > 0 ? round(100 * $n / $of) . '%' : '—';
$_searches = static fn ($n) => number_format($n) . ($n === 1 ? ' search' : ' searches');
$_methodLabels = ['geolocation' => 'Used their location', 'link' => 'Link with a place in it', 'typed' => 'Typed a place'];
$_failLabels   = [
	'no_results'           => 'No parks within 100 miles in the next week',
	'location_denied'      => 'Said no to sharing location',
	'location_unavailable' => 'Device could not find its location',
	'place_not_found'      => 'Place not recognized',
	'error'                => 'Something broke',
];
$_cards = [
	['fa-search', number_format($_total['started']), 'Searches started', ''],
	['fa-map-marker-alt', $_pct($_total['success'], $_total['started']), 'Found parks', $_searches($_total['success'])],
	['fa-mouse-pointer', $_pct($_total['clicked'], $_total['success']), 'Opened a park', number_format($_total['clicked']) . ' of those that found parks'],
	['fa-eye', $_pct($_total['no_click'], $_total['success']), 'Saw parks, no click', number_format($_total['no_click']) . ' of those that found parks'],
	['fa-times-circle', $_pct($_total['failed'], $_total['started']), 'Unsuccessful', $_searches($_total['failed'])],
	['fa-sign-out-alt', $_pct($_total['left_early'], $_total['started']), 'Left before a result', $_searches($_total['left_early'])],
];
?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">
<style>
.ps-table { width:100%; border-collapse:collapse; font-size:13px; }
.ps-table th, .ps-table td { padding:8px 10px; text-align:right; border-bottom:1px solid var(--rp-divider); color:var(--rp-text-body); }
.ps-table th { font-weight:700; color:var(--rp-text-muted); }
.ps-table th:first-child, .ps-table td:first-child { text-align:left; }
.ps-scroll { overflow-x:auto; }
.ps-block { margin-top:22px; }
.ps-block h2 { font-size:16px; font-weight:700; margin:0 0 4px; padding:0; background:none; border:none; text-shadow:none; color:var(--rp-text); }
html[data-theme="dark"] .ps-block h2 { background:none; }
.ps-note { font-size:12.5px; color:var(--rp-text-muted); margin:0 0 8px; }
</style>

<div class="rp-root">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-map-marker-alt rp-header-icon"></i>
				<h1 class="rp-header-title">Park Search Activity</h1>
			</div>
		</div>
		<div class="rp-header-actions">
<?php foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year'] as $_d => $_label): ?>
			<a class="rp-btn-ghost" href="<?=UIR?>Reports/play_amtgard/<?=$_d?>"<?=$_d === $_days ? ' aria-current="page" style="font-weight:700;text-decoration:underline"' : ''?>><?=$_label?></a>
<?php endforeach; ?>
		</div>
	</div>

	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>Searches on play.amtgard.com. These are anonymous daily counts of searches, not people. A visitor who reads the day and address from the list and leaves counts as &ldquo;Saw parks, no click&rdquo;, so that group is not all lost visitors.</span>
	</div>

<?php if ($_total['started'] === 0): ?>
	<div style="padding:32px 16px;text-align:center;color:var(--rp-text-muted);font-size:14px;">No searches recorded in this period.</div>
<?php else: ?>
	<div class="rp-stats-row">
<?php foreach ($_cards as [$_icon, $_num, $_label, $_sub]): ?>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas <?=$_icon?>"></i></div>
			<div class="rp-stat-number"><?=$_num?></div>
			<div class="rp-stat-label"><?=$_label?></div>
			<div class="ps-note" style="margin:4px 0 0"><?=$_sub?></div>
		</div>
<?php endforeach; ?>
	</div>

	<div class="rp-table-area ps-block">
		<h2>Searches by day</h2>
		<div id="ps-daily" style="height:280px"></div>
	</div>

	<div class="rp-table-area ps-block">
		<h2>How they searched</h2>
		<div class="ps-scroll"><table class="ps-table">
			<thead><tr><th>Search</th><th>Started</th><th>Found parks</th><th>Opened a park</th><th>Saw parks, no click</th><th>Unsuccessful</th><th>Left before a result</th></tr></thead>
			<tbody>
<?php foreach ($Report['Methods'] as $_m => $_c): ?>
				<tr><td><?=$_methodLabels[$_m]?></td><?php foreach (['started', 'success', 'clicked', 'no_click', 'failed', 'left_early'] as $_k): ?><td><?=number_format($_c[$_k])?></td><?php endforeach; ?></tr>
<?php endforeach; ?>
			</tbody>
		</table></div>
	</div>

	<div class="rp-table-area ps-block">
		<h2>Why searches were unsuccessful</h2>
		<div class="ps-scroll"><table class="ps-table">
			<thead><tr><th>Reason</th><th>Searches</th><th>Share of all searches</th></tr></thead>
			<tbody>
<?php foreach ($_failLabels as $_k => $_label): ?>
				<tr><td><?=$_label?></td><td><?=number_format($_total[$_k])?></td><td><?=$_pct($_total[$_k], $_total['started'])?></td></tr>
<?php endforeach; ?>
			</tbody>
		</table></div>
	</div>

	<div class="rp-table-area ps-block">
		<h2>Where people found no parks</h2>
		<p class="ps-note">Search locations are rounded to about 10 km, so the city and postal code are approximate. Select a place to see it on a map.</p>
		<div class="ps-scroll"><table class="ps-table">
			<thead><tr><th>City</th><th>Postal code</th><th>Searches</th><th>Nearest active park</th><th>Distance</th></tr></thead>
			<tbody>
<?php foreach ($Report['Gaps'] as $_g): ?>
<?php
	$_at    = sprintf('%.1F,%.1F', $_g['Latitude'], $_g['Longitude']);
	$_place = implode(', ', array_filter([(string)$_g['City'], $_g['Province']], 'strlen'));
?>
				<tr>
					<td><a href="https://www.google.com/maps?q=<?=$_at?>&amp;z=9" target="_blank" rel="noopener"><?=htmlspecialchars($_place !== '' ? $_place : 'Name not available')?></a></td>
					<td><?=$_g['PostalCode'] !== '' ? htmlspecialchars($_g['PostalCode']) : '—'?></td>
					<td><?=number_format($_g['Searches'])?></td>
					<td><?php if ($_g['ParkId']): ?><a href="<?=UIR?>Park/profile/<?=$_g['ParkId']?>"><?=htmlspecialchars($_g['ParkName'])?></a><?php else: ?>—<?php endif; ?></td>
					<td><?=$_g['Miles'] === null ? '—' : number_format($_g['Miles']) . ' mi'?></td>
				</tr>
<?php endforeach; ?>
<?php if (!$Report['Gaps']): ?>
				<tr><td colspan="5">None in this period.</td></tr>
<?php endif; ?>
			</tbody>
		</table></div>
	</div>

	<div class="rp-table-area ps-block">
		<h2>Parks clicked on play.amtgard.com</h2>
		<p class="ps-note">Every click in the search results is counted, so one search can add several. Visits to a park&rsquo;s page from anywhere else are not included.</p>
		<div class="ps-scroll"><table class="ps-table">
			<thead><tr><th>Park</th><th>Kingdom</th><th>Total</th><th>Map pin</th><th>Directions</th><th>Park page</th><th>Kingdom page</th></tr></thead>
			<tbody>
<?php foreach ($Report['Parks'] as $_p): ?>
				<tr>
					<td><a href="<?=UIR?>Park/profile/<?=$_p['ParkId']?>"><?=htmlspecialchars($_p['ParkName'])?></a></td>
					<td><?=htmlspecialchars((string)$_p['KingdomName'])?></td>
<?php foreach (['Total', 'map_pin', 'directions', 'park_page', 'kingdom_page'] as $_k): ?>
					<td><?=number_format($_p[$_k])?></td>
<?php endforeach; ?>
				</tr>
<?php endforeach; ?>
<?php if (!$Report['Parks']): ?>
				<tr><td colspan="7">None in this period.</td></tr>
<?php endif; ?>
			</tbody>
		</table></div>
	</div>

<script src="https://code.highcharts.com/highcharts.js"></script>
<script>
(function () {
	var daily = <?=json_encode($Report['Daily'], JSON_HEX_TAG)?>;
	var days = Object.keys(daily);
	var chart;
	function series(name, key, color) {
		return { name: name, color: color, data: days.map(function (d) { return daily[d][key]; }) };
	}
	function draw() {
		var a = document.documentElement.getAttribute('data-theme');
		var dark = a === 'dark' || (!a && window.matchMedia('(prefers-color-scheme: dark)').matches);
		var text = dark ? '#cbd5e0' : '#333', grid = dark ? '#2d3748' : '#e6e6e6';
		if (chart) chart.destroy();
		chart = new Highcharts.Chart({
			chart: { renderTo: 'ps-daily', type: 'column', backgroundColor: 'transparent', style: { fontFamily: 'inherit' } },
			title: { text: null }, credits: { enabled: false },
			legend: { itemStyle: { color: text }, itemHoverStyle: { color: text } },
			tooltip: { shared: true, backgroundColor: dark ? '#1a2035' : '#fff', style: { color: dark ? '#f1f5f9' : '#333' } },
			xAxis: { categories: days, labels: { style: { color: text } }, lineColor: grid, tickColor: grid },
			yAxis: { title: { text: null }, allowDecimals: false, min: 0, labels: { style: { color: text } }, gridLineColor: grid },
			plotOptions: { column: { stacking: 'normal', borderWidth: 0 } },
			series: [
				series('Left before a result', 'left_early', '#94a3b8'),
				series('Unsuccessful', 'failed', '#ef4444'),
				series('Saw parks, no click', 'no_click', '#f59e0b'),
				series('Opened a park', 'clicked', '#10b981')
			]
		});
	}
	draw();
	new MutationObserver(draw).observe(document.documentElement, { attributeFilter: ['data-theme'] });
}());
</script>
<?php endif; ?>
</div>
