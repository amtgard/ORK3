<?php
$show_avg_columns = isset($form) && in_array($form['Period'], array('Quarterly', 'Annually'));
$avg_by_uniques   = isset($form) && !empty($form['AvgByUniques']);
$grid_view        = isset($form) && !empty($form['GridView']);

/* Build grid pivot (all_parks mode only) */
$grid_periods     = [];
$grid_parks       = [];
$grid_kingdom_row = [];
if ($grid_view && ($mode ?? '') === 'all_parks' && !empty($attendance)) {
    $period_totals = [];
    foreach ($attendance as $row) {
        if (!valid_id($row['ParkId'])) continue;
        $pid    = $row['ParkId'];
        $period = $row['PeriodLabel'];
        if (!isset($grid_parks[$pid])) {
            $grid_parks[$pid] = ['ParkId' => $pid, 'ParkName' => $row['ParkName'], 'periods' => []];
        }
        $val = $avg_by_uniques ? (int)$row['UniquePlayers'] : (int)$row['TotalSignins'];
        $grid_parks[$pid]['periods'][$period] = $val;
        $period_totals[$period] = ($period_totals[$period] ?? 0) + $val;
        if (!in_array($period, $grid_periods)) $grid_periods[] = $period;
    }
    // Merge in the full expected period list (empty periods render as 0), then sort chronologically.
    foreach ((array)($all_periods ?? []) as $ap) { if (!in_array($ap, $grid_periods)) $grid_periods[] = $ap; }
    sort($grid_periods, SORT_STRING);
    uasort($grid_parks, function($a, $b) { return strcmp($a['ParkName'], $b['ParkName']); });
    $grid_kingdom_row = ['ParkId' => 0, 'ParkName' => isset($kingdom_name) ? $kingdom_name : 'Kingdom', 'periods' => $period_totals];
}
$has_results      = isset($mode) && (
	($mode == 'all_parks'   && is_array($attendance ?? null) && count($attendance) > 0) ||
	($mode == 'single_park' && isset($players) && count($players) > 0)
);

/* Stats for all_parks mode */
$stat_total_signins    = 0;
$stat_unique_players   = 0;
$stat_unique_members   = 0;
$stat_parks            = 0;

if ($has_results && ($mode ?? '') == 'all_parks') {
	$stat_total_signins  = $summary['TotalSignins']  ?? 0;
	$stat_unique_players = $summary['UniquePlayers'] ?? 0;
	$stat_unique_members = $summary['UniqueMembers'] ?? 0;
	$stat_parks          = $summary['RowCount']       ?? 0;
} elseif ($has_results && ($mode ?? '') == 'single_park') {
	foreach ($players as $p) {
		$stat_total_signins  += $p['Total'];
		$stat_unique_players++;
	}
}
?>

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedheader/3.4.0/css/fixedHeader.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedcolumns/4.3.0/css/fixedColumns.dataTables.min.css">
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">

<div class="rp-root">

	<!-- ── Header ─────────────────────────────────────────── -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-chart-bar rp-header-icon"></i>
				<h1 class="rp-header-title">Park Attendance Explorer</h1>
			</div>
		</div>
		<div class="rp-header-actions">
<?php if ($has_results) : ?>
			<button class="rp-btn-ghost rp-btn-export"><i class="fas fa-download"></i> Export CSV</button>
			<button class="rp-btn-ghost rp-btn-print"><i class="fas fa-print"></i> Print</button>
<?php endif; ?>
		</div>
	</div>

	<!-- ── Context strip ──────────────────────────────────── -->
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>Explore park attendance data by period. Select <strong>All Parks</strong> for a kingdom summary, or choose a specific park for a player-level pivot view.<?php $_type_note = ork_attendance_type_note($form['AttendanceType'] ?? 'all'); if ($_type_note !== '') : ?> <strong><?=htmlspecialchars($_type_note)?></strong><?php endif; ?></span>
	</div>

<?php if ($has_results) : ?>
	<!-- ── Stats row ────────────────────────────────────────── -->
	<div class="rp-stats-row">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-sign-in-alt"></i></div>
			<div class="rp-stat-number"><?=$stat_total_signins?></div>
			<div class="rp-stat-label">Total Sign-Ins</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-users"></i></div>
			<div class="rp-stat-number"><?=$stat_unique_players?></div>
			<div class="rp-stat-label">Unique Players</div>
		</div>
<?php if (($mode ?? '') == 'all_parks') : ?>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-user-check"></i></div>
			<div class="rp-stat-number"><?=$stat_unique_members?></div>
			<div class="rp-stat-label">Unique Members</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-tree"></i></div>
			<div class="rp-stat-number"><?=$stat_parks?></div>
			<div class="rp-stat-label">Parks</div>
		</div>
<?php endif; ?>
	</div>
<?php endif; ?>

	<!-- ── Charts placeholder ─────────────────────────────── -->
	<div class="rp-charts-row" id="rp-charts-row"></div>

	<!-- ── Body: sidebar + main ───────────────────────────── -->
	<div class="rp-body">

		<!-- Sidebar -->
		<div class="rp-sidebar">

<?php if (!isset($no_kingdom)) : ?>
			<div class="rp-filter-card">
				<div class="rp-filter-card-header">
					<i class="fas fa-sliders-h"></i> Report Parameters
				</div>
				<div class="rp-filter-card-body">
					<form method="POST" action="<?=UIR?>Reports/park_attendance_explorer" class="rp-explorer-form">
						<div class="rp-form-group">
							<label for="StartDate">Start Date</label>
							<input type="text" id="StartDate" name="StartDate" class="datepicker rp-form-input" value="<?=htmlspecialchars($form['StartDate'] ?? '')?>" />
						</div>
						<div class="rp-form-group">
							<label for="EndDate">End Date</label>
							<input type="text" id="EndDate" name="EndDate" class="datepicker rp-form-input" value="<?=htmlspecialchars($form['EndDate'] ?? '')?>" />
						</div>
						<div class="rp-form-group">
							<label for="Period">Period</label>
							<select id="Period" name="Period" class="rp-form-input">
<?php foreach(array('Weekly','Monthly','Quarterly','Annually') as $p): ?>
								<option value="<?=$p?>"<?=($form['Period'] ?? 'Monthly') == $p ? ' selected' : ''?>><?=$p?></option>
<?php endforeach; ?>
							</select>
						</div>
						<div class="rp-form-group">
							<label for="ParkId">Park</label>
							<select id="ParkId" name="ParkId" class="rp-form-input">
								<option value="0">All Parks</option>
<?php if (is_array($parks)): ?>
<?php 	foreach($parks as $park): ?>
<?php 		if ($park['Active'] != 'Active') continue; ?>
								<option value="<?=$park['ParkId']?>"<?=($form['ParkId'] ?? 0) == $park['ParkId'] ? ' selected' : ''?>><?=htmlspecialchars($park['Name'])?></option>
<?php 	endforeach; ?>
<?php endif; ?>
							</select>
						</div>
						<div class="rp-form-group">
							<label for="MinimumSignIns">Minimum Sign-Ins</label>
							<input type="number" id="MinimumSignIns" name="MinimumSignIns" min="0" step="1" class="rp-form-input" value="<?=htmlspecialchars($form['MinimumSignIns'] ?? '0')?>" />
						</div>
						<div class="rp-form-group rp-form-check">
							<label><input type="checkbox" id="AvgByUniques" name="AvgByUniques" value="1"<?=!empty($form['AvgByUniques']) ? ' checked' : ''?>> Average by Uniques?</label>
						</div>
						<div class="rp-form-group rp-form-check">
							<label><input type="checkbox" id="GridView" name="GridView" value="1"<?=!empty($form['GridView']) ? ' checked' : ''?>> Grid View?</label>
						</div>
						<div class="rp-form-group rp-form-check" id="local-players-row" style="<?=(!empty($form['ParkId']) || !empty($form['GridView'])) ? '' : 'display:none;'?>">
							<label><input type="checkbox" id="LocalPlayersOnly" name="LocalPlayersOnly" value="1"<?=!empty($form['LocalPlayersOnly']) ? ' checked' : ''?>> Local Players Only?</label>
						</div>
						<div class="rp-form-group">
							<label>Attendance Type</label>
							<?=ork_attendance_type_control((string)($form['AttendanceType'] ?? 'all'))?>
							<input type="hidden" name="AttendanceType" value="<?=htmlspecialchars((string)($form['AttendanceType'] ?? 'all'))?>">
						</div>
						<div class="rp-form-group">
							<button type="submit" name="RunReport" value="1" class="rp-btn-run">Run Report</button>
						</div>
					</form>
				</div>
			</div>
<?php endif; ?>

			<div class="rp-filter-card">
				<div class="rp-filter-card-header">
					<i class="fas fa-book-open"></i> About This Report
				</div>
				<div class="rp-filter-card-body rp-about-body">
					<p>Explore attendance data for your kingdom's parks. Choose <strong>All Parks</strong> for a kingdom-wide summary, or select a specific park for a player-detail pivot view.</p>
					<p><strong>Period</strong> groups data by Week, Month, Quarter, or Year. Dates are automatically rounded to encompass full periods.</p>
					<p><strong>Minimum Sign-Ins</strong> filters players in the single-park view to only those with at least that many total sign-ins.</p>
					<p><strong>Local Players Only</strong> (single park) restricts results to players whose home park matches the selected park.</p>
					<p><strong>Average by Uniques</strong> uses Unique Players as the numerator for Avg Weekly/Monthly instead of Total Sign-Ins.</p>
					<p><strong>Attendance Type</strong> limits every figure to In-Person or Online sign-ins; <strong>All</strong> counts both.</p>
					<p><strong>Grid View</strong> pivots the All Parks table so each park is a row and each period is a column, with an average column shown first.</p>
				</div>
			</div>

		</div><!-- /rp-sidebar -->

		<!-- Main content area -->
		<div class="rp-table-area">

<?php if (isset($no_kingdom)) : ?>
			<p class="rp-empty-state">Please navigate to a kingdom first to use this report.</p>

<?php elseif (!isset($mode)) : ?>
			<p class="rp-empty-state">Configure the report parameters and click <strong>Run Report</strong> to view results.</p>

<?php elseif ($mode == 'all_parks' && is_array($attendance ?? null) && count($attendance) > 0) : ?>

<?php if ($grid_view && !empty($grid_parks)) : ?>
			<?php $grid_metric_label = $avg_by_uniques ? 'Unique Players' : 'Total Sign-Ins'; ?>
			<h3 class="rp-section-heading">Kingdom Attendance by Park — <?=$grid_metric_label?> Grid</h3>
			<table id="explorer-grid-table" class="display rp-grid-table" style="width:100%">
				<thead>
					<tr>
						<th>Park</th>
						<th>Average</th>
<?php foreach ($grid_periods as $gp) : ?>
						<th><?=htmlspecialchars($gp)?></th>
<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
<?php foreach ($grid_parks as $gpark) : ?>
				<tr>
					<td><a href="<?=UIR.'Park/profile/'.$gpark['ParkId']?>"><?=htmlspecialchars($gpark['ParkName'])?></a></td>
					<?php $_gvals = array_values($gpark['periods']); $_gcnt = count($grid_periods); /* every rendered period counts (empty = 0) */ ?>
					<td><?=$_gcnt > 0 ? number_format(array_sum($_gvals) / $_gcnt, 1) : '0'?></td>
<?php foreach ($grid_periods as $gp) : ?>
					<td><?=(int)($gpark['periods'][$gp] ?? 0)?></td>
<?php endforeach; ?>
				</tr>
<?php endforeach; ?>
<?php if (!empty($grid_kingdom_row)) : ?>
				<tr class="rp-row-summary">
					<td><strong><?=htmlspecialchars($grid_kingdom_row['ParkName'])?></strong></td>
					<?php $_gkvals = array_values($grid_kingdom_row['periods']); $_gkcnt = count($grid_periods); ?>
					<td><strong><?=$_gkcnt > 0 ? number_format(array_sum($_gkvals) / $_gkcnt, 1) : '0'?></strong></td>
<?php foreach ($grid_periods as $gp) : ?>
					<td><strong><?=(int)($grid_kingdom_row['periods'][$gp] ?? 0)?></strong></td>
<?php endforeach; ?>
				</tr>
<?php endif; ?>
				</tbody>
			</table>
<?php else : ?>

			<h3 class="rp-section-heading">Kingdom Attendance by Park</h3>
			<table id="explorer-allparks-table" class="display" style="width:100%">
				<thead>
					<tr>
						<th>Park</th>
						<th>Period</th>
						<th>Total Sign-Ins</th>
						<th>Unique Players</th>
						<th>Unique Members</th>
<?php if ($show_avg_columns) : ?>
						<th>Avg Weekly <?=$avg_by_uniques ? 'Uniques' : 'Sign-Ins'?></th>
						<th>Avg Monthly <?=$avg_by_uniques ? 'Uniques' : 'Sign-Ins'?></th>
<?php endif; ?>
						<th>Members 2+</th>
						<th>Members 3+</th>
						<th>Members 4+</th>
					</tr>
				</thead>
				<tbody>
<?php foreach ($attendance as $row) : ?>
<?php if (!valid_id($row['ParkId'])) continue; ?>
				<tr>
					<td><a href='<?=UIR.'Park/profile/'.$row['ParkId']?>'><?=htmlspecialchars($row['ParkName'])?></a></td>
					<td><?=htmlspecialchars($row['PeriodLabel'])?></td>
					<td><?=(int)$row['TotalSignins']?></td>
					<td><?=(int)$row['UniquePlayers']?></td>
					<td><?=(int)$row['UniqueMembers']?></td>
<?php if ($show_avg_columns) : ?>
<?php $avg_num = $avg_by_uniques ? $row['UniquePlayers'] : $row['TotalSignins']; ?>
					<td><?=$row['WeeksInPeriod'] > 0 ? number_format($avg_num / $row['WeeksInPeriod'], 1) : '0'?></td>
					<td><?=$row['MonthsInPeriod'] > 0 ? number_format($avg_num / $row['MonthsInPeriod'], 1) : '0'?></td>
<?php endif; ?>
					<td><?=(int)$row['Members2Plus']?></td>
					<td><?=(int)$row['Members3Plus']?></td>
					<td><?=(int)$row['Members4Plus']?></td>
				</tr>
<?php endforeach; ?>
<?php if (isset($summary)) : ?>
				<tr class="rp-row-summary">
					<td><strong>Kingdom Totals</strong></td>
					<td></td>
					<td><strong><?=(int)$summary['TotalSignins']?></strong></td>
					<td><strong><?=(int)$summary['UniquePlayers']?></strong></td>
					<td><strong><?=(int)$summary['UniqueMembers']?></strong></td>
<?php if ($show_avg_columns) : ?>
<?php $avg_sum_num = $avg_by_uniques ? $summary['UniquePlayers'] : $summary['TotalSignins']; ?>
					<td><strong><?=$summary['WeeksInPeriod'] > 0 ? number_format($avg_sum_num / $summary['WeeksInPeriod'], 1) : '0'?></strong></td>
					<td><strong><?=$summary['MonthsInPeriod'] > 0 ? number_format($avg_sum_num / $summary['MonthsInPeriod'], 1) : '0'?></strong></td>
<?php endif; ?>
					<td><strong><?=(int)$summary['Members2Plus']?></strong></td>
					<td><strong><?=(int)$summary['Members3Plus']?></strong></td>
					<td><strong><?=(int)$summary['Members4Plus']?></strong></td>
				</tr>
<?php endif; ?>
				</tbody>
			</table>

<?php endif; /* end grid_view else */ ?>

<?php elseif ($mode == 'single_park' && isset($players) && count($players) > 0) : ?>

			<h3 class="rp-section-heading">Player Attendance Detail</h3>
			<table id="explorer-singlepark-table" class="display" style="width:100%">
				<thead>
					<tr>
						<th>Player</th>
						<th>Waivered</th>
						<th>Dues Paid</th>
<?php foreach ($all_periods as $period) : ?>
						<th><?=htmlspecialchars($period)?></th>
<?php endforeach; ?>
						<th>Total</th>
					</tr>
				</thead>
				<tbody>
<?php foreach ($players as $player) : ?>
				<tr>
					<td><a href='<?=UIR.'Player/profile/'.$player['MundaneId']?>'><?=htmlspecialchars($player['Persona'])?></a></td>
					<td><?=$player['Waivered'] ? 'Yes' : 'No'?></td>
					<td><?=$player['DuesPaid'] ? htmlspecialchars($player['DuesPaid']) : ''?></td>
<?php 	foreach ($all_periods as $period) : ?>
					<td><?=(int)($player['Periods'][$period] ?? 0)?></td>
<?php 	endforeach; ?>
					<td><strong><?=(int)$player['Total']?></strong></td>
				</tr>
<?php endforeach; ?>
				</tbody>
			</table>

<?php else : ?>
			<p class="rp-empty-state">No attendance data found for the selected criteria.</p>
<?php endif; ?>

		</div><!-- /rp-table-area -->

	</div><!-- /rp-body -->

</div><!-- /rp-root -->


<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/fixedheader/3.4.0/js/dataTables.fixedHeader.min.js"></script>
<script src="https://cdn.datatables.net/fixedcolumns/4.3.0/js/dataTables.fixedColumns.min.js"></script>
<script src="<?=HTTP_TEMPLATE?>default/script/ork-print.js"></script>

<script>
$(function() {
	$('#StartDate, #EndDate').datepicker({ dateFormat: 'yy-mm-dd' });

	function updateLocalPlayersVisibility() {
		var parkId   = parseInt($('#ParkId').val(), 10);
		var gridView = $('#GridView').is(':checked');
		if (parkId > 0 || gridView) {
			$('#local-players-row').show();
		} else {
			$('#local-players-row').hide();
			$('#LocalPlayersOnly').prop('checked', false);
		}
	}
	$('#ParkId').on('change', updateLocalPlayersVisibility);
	$('#GridView').on('change', updateLocalPlayersVisibility);

<?php if (($mode ?? '') == 'all_parks' && !empty($attendance)) : ?>
<?php if ($grid_view && !empty($grid_parks)) : ?>
	var gridPeriodCount = <?= count($grid_periods) ?>;
	var gridNumericCols = [];
	for (var i = 1; i < 2 + gridPeriodCount; i++) gridNumericCols.push(i);

	var apTable = $('#explorer-grid-table').DataTable({
		dom: 'lfrtip',
		buttons: [
			{ extend: 'csv',   filename: 'Park Attendance Grid', exportOptions: { columns: ':visible' } },
			{ extend: 'print', exportOptions: { columns: ':visible' } }
		],
		columnDefs: [
			{ targets: gridNumericCols, type: 'num', className: 'dt-right' }
		],
		pageLength: 50,
		order: [[0, 'asc']],
		fixedHeader : { headerOffset: 48 },
		scrollX     : true,
		fixedColumns: { left: 1 },
		drawCallback: function() {
			var body = $(this.api().table().body());
			body.find('tr.rp-row-summary').appendTo(body);
		}
	});
<?php else : ?>
	var numericCols = [];
	for (var i = 2; i < 2 + <?= 3 + ($show_avg_columns ? 2 : 0) + 3 ?>; i++) numericCols.push(i);

	var apTable = $('#explorer-allparks-table').DataTable({
		dom: 'lfrtip',
		buttons: [
			{ extend: 'csv',   filename: 'Park Attendance Explorer', exportOptions: { columns: ':visible' } },
			{ extend: 'print', exportOptions: { columns: ':visible' } }
		],
		columnDefs: [
			{ targets: numericCols, type: 'num', className: 'dt-right' }
		],
		pageLength: 25,
		order: [[0, 'asc'], [1, 'asc']],
		fixedHeader : { headerOffset: 48 },
		scrollX     : true,
		fixedColumns: { left: 1 },
		drawCallback: function() {
			var body = $(this.api().table().body());
			body.find('tr.rp-row-summary').appendTo(body);
		}
	});
<?php endif; ?>
	$('.rp-btn-export').on('click', function() { apTable.button(0).trigger(); });
	$('.rp-btn-print' ).on('click', function() { orkPrintTable(apTable); });

<?php elseif (($mode ?? '') == 'single_park' && !empty($players)) : ?>
	var periodCount = <?= count($all_periods ?? []) ?>;
	var spNumericCols = [];
	for (var j = 3; j < 3 + periodCount + 1; j++) spNumericCols.push(j);

	var spTable = $('#explorer-singlepark-table').DataTable({
		dom: 'lfrtip',
		buttons: [
			{ extend: 'csv',   filename: 'Park Attendance Explorer', exportOptions: { columns: ':visible' } },
			{ extend: 'print', exportOptions: { columns: ':visible' } }
		],
		columnDefs: [
			// html-num: the Total cell is wrapped in <strong>, which plain 'num' reads as NaN.
			{ targets: spNumericCols, type: 'html-num', className: 'dt-center' }
		],
		pageLength: 25,
		// Sort by the Total column (last). DataTables does not accept -1 as a
		// column index here; it threw during init, which also skipped the
		// Export/Print bindings below.
		order: [[3 + periodCount, 'desc'], [0, 'asc']],
		fixedHeader : { headerOffset: 48 },
		scrollX     : true,
		fixedColumns: { left: 1 }
	});
	$('.rp-btn-export').on('click', function() { spTable.button(0).trigger(); });
	$('.rp-btn-print' ).on('click', function() { orkPrintTable(spTable); });
<?php endif; ?>
});
</script>

<style>
/* ── Explorer-specific styles ────────────────────────────── */
.rp-explorer-form { display: flex; flex-direction: column; gap: 10px; }
.rp-form-group    { display: flex; flex-direction: column; gap: 4px; }
.rp-form-group label { font-size: var(--ork-font-size-base); font-weight: 600; color: var(--rp-text-muted); text-transform: uppercase; letter-spacing: 0.04em; }
.rp-form-input    { padding: 6px 8px; border: 1px solid var(--rp-border); border-radius: var(--ork-radius-sm); font-size: var(--ork-font-size-md); width: 100%; box-sizing: border-box; }
.rp-form-check    { flex-direction: row; align-items: center; }
.rp-form-check label { font-size: var(--ork-font-size-md); text-transform: none; letter-spacing: 0; font-weight: 400; color: var(--rp-text-body); display: flex; align-items: center; gap: 6px; cursor: pointer; }
.rp-btn-run       { background: var(--rp-accent); color: var(--ork-text-on-accent); border: none; padding: 8px 16px; border-radius: var(--ork-radius-md); font-weight: 600; cursor: pointer; width: 100%; font-size: var(--ork-font-size-md); }
.rp-btn-run:hover { background: var(--rp-accent-mid); }
.rp-about-body    { font-size: var(--ork-font-size-base); color: var(--rp-text-body); line-height: 1.5; }
.rp-about-body p  { margin: 0 0 8px; }
.rp-section-heading { font-size: var(--ork-font-size-xl); font-weight: 700; color: var(--rp-text); margin: 0 0 12px; padding: 0 !important; background: none !important; border: none !important; text-shadow: none !important; }
.rp-empty-state   { color: var(--rp-text-muted); font-style: italic; padding: 24px 0; text-align: center; }
.rp-row-summary td { background-color: var(--ork-bg-secondary) !important; font-weight: 600; border-top: 2px solid var(--rp-border) !important; }
html[data-theme="dark"] .rp-row-summary td { background-color: var(--ork-bg-tertiary) !important; color: var(--ork-text-secondary) !important; }
#explorer-singlepark-table th:nth-child(n+4),
#explorer-singlepark-table td:nth-child(n+4) { text-align: center !important; }
#explorer-grid-table th:nth-child(n+2),
#explorer-grid-table td:nth-child(n+2) { text-align: right !important; }
#explorer-grid-table th:nth-child(2),
#explorer-grid-table td:nth-child(2) { font-weight: 600; border-right: 2px solid var(--rp-border); }
</style>
<script>
/* In-Person / Online / All: keep the hidden field in step; re-run the report when it has already run. */
if (window.ornBindAttendanceTypeForm) window.ornBindAttendanceTypeForm(document.querySelector('.rp-explorer-form'), <?=isset($form) ? 'true' : 'false'?>);
</script>
