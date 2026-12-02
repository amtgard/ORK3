<?php
/**
 * Admin/recruitment — is the front door bringing people in, and do they stay.
 *
 * Receives:
 *   $Finder  FinderStats::Summary()            park finder searches (front door)
 *   $Return  Report::GetNewPlayerReturnRate()  newcomers who signed in again
 */
$_f       = is_array($Finder ?? null) ? $Finder : array();
$_r       = is_array($Return ?? null) ? $Return : array();
$_fTotal  = (int)($_f['Total'] ?? 0);
$_fBand   = (array)($_f['ByBand'] ?? array());
$_fDays   = (int)($_f['Days'] ?? 30);
$_fClose  = (int)($_fBand['25'] ?? 0);
$_fNone   = (int)($_fBand['none'] ?? 0);
$_pct     = function ($part, $whole) {
	return $whole > 0 ? round(100 * $part / $whole) . '%' : '—';
};
$_parks    = (array)($_r['Parks'] ?? array());
$_new      = array_sum(array_column($_parks, 'Newcomers'));
$_back     = array_sum(array_column($_parks, 'Returned'));
$_window   = (int)($_r['WindowDays'] ?? 30);
$_self     = UIR . 'Admin/recruitment';
?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">

<style>
.rp-param-form { display: flex; flex-direction: column; gap: 10px; }
.rp-form-group { display: flex; flex-direction: column; gap: 3px; }
.rp-form-group label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--rp-text-muted); }
.rp-form-input { width: 100%; border: 1px solid var(--rp-border); border-radius: 5px; padding: 6px 8px; font-size: 13px; color: var(--rp-text); box-sizing: border-box; }
.rp-form-input:focus { outline: none; border-color: #6366f1; }
.rp-btn-run { width: 100%; padding: 8px 0; background: #4338ca; color: #fff; border: none; border-radius: 6px; font-size: 13px; font-weight: 700; cursor: pointer; transition: background 0.15s; }
.rp-btn-run:hover { background: #3730a3; }
.rp-table-section-title { font-size: 14px; font-weight: 700; color: var(--rp-text); margin: 0 0 10px; padding-bottom: 6px; border-bottom: 2px solid var(--rp-border); }
.rc-note { margin: 4px 0 12px; color: var(--rp-text-muted); font-size: 13px; }
.rc-empty { padding: 24px 16px; color: var(--rp-text-muted); font-size: 14px; }
</style>

<div class="rp-root">

	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-seedling rp-header-icon"></i>
				<h1 class="rp-header-title">Recruitment</h1>
			</div>
		</div>
		<div class="rp-header-actions">
			<button class="rp-btn-ghost" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
		</div>
	</div>

	<!-- ============ Park finder ============ -->
	<div class="rp-context">
		<i class="fas fa-search-location rp-context-icon"></i>
		<span><strong>Park finder</strong> &mdash; searches on the public site's &ldquo;find Amtgard near you&rdquo;, last <?=$_fDays?> days.
			Show:
<?php foreach (array(7, 30, 90, 365) as $_d): ?>
			<?php if ($_d === $_fDays): ?><strong><?=$_d?> days</strong><?php else: ?><a href="<?=htmlspecialchars($_self . '&Days=' . $_d, ENT_QUOTES)?>"><?=$_d?> days</a><?php endif; ?><?=$_d === 365 ? '' : ' &middot; '?>
<?php endforeach; ?>
		</span>
	</div>

<?php if (empty($_f['Installed'])): ?>
	<div class="rc-empty">
		Finder searches are not being counted on this server yet (the <code>ork_finder_search</code> table has not been created).
	</div>
<?php else: ?>
	<div class="rp-stats-row">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-search"></i></div>
			<div class="rp-stat-number"><?=number_format($_fTotal)?></div>
			<div class="rp-stat-label">Searches</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-map-marker-alt"></i></div>
			<div class="rp-stat-number"><?=$_pct($_fClose, $_fTotal)?></div>
			<div class="rp-stat-label">Found a park within 25 miles</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-map-marked-alt"></i></div>
			<div class="rp-stat-number"><?=$_pct($_fNone, $_fTotal)?></div>
			<div class="rp-stat-label">No park within <?=(int)FinderStats::FAR_MILES?> miles</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-location-arrow"></i></div>
			<div class="rp-stat-number"><?=$_pct((int)($_f['ByMethod']['locate'] ?? 0), $_fTotal)?></div>
			<div class="rp-stat-label">Used their own location (the rest typed a place)</div>
		</div>
	</div>

	<div class="rp-body">
		<div class="rp-table-area" style="width:100%">
			<div class="rp-table-section-title">Where people searched and found nobody nearby</div>
<?php if (empty($_f['Unserved'])): ?>
			<div class="rc-empty">
				No searches came up empty in this period.
			</div>
<?php else: ?>
			<p class="rc-note">
				Each row is an area roughly 35 miles across. Only the area is kept, never the visitor's exact location. These are the places a new chapter would find players.
			</p>
			<table class="rp-table display" id="rc-unserved" style="width:100%">
				<thead>
					<tr>
						<th>Area</th>
						<th class="dt-right">Searches</th>
						<th>Closest park</th>
						<th class="dt-right">Miles away</th>
					</tr>
				</thead>
				<tbody>
<?php foreach ($_f['Unserved'] as $_u):
	$_lat = (float)$_u['Lat'];
	$_lng = (float)$_u['Lng'];
	$_map = 'https://www.openstreetmap.org/?mlat=' . $_lat . '&mlon=' . $_lng . '#map=8/' . $_lat . '/' . $_lng;
?>
					<tr>
						<td><a href="<?=htmlspecialchars($_map, ENT_QUOTES)?>" target="_blank" rel="noopener"><?=htmlspecialchars(sprintf('%.2f, %.2f', $_lat, $_lng))?> <i class="fas fa-external-link-alt" style="font-size:11px;"></i></a></td>
						<td class="dt-right"><?=number_format((int)$_u['Searches'])?></td>
						<td><?=$_u['NearestPark'] !== '' ? htmlspecialchars(stripslashes($_u['NearestPark']) . ($_u['NearestKingdom'] !== '' ? ' (' . stripslashes($_u['NearestKingdom']) . ')' : '')) : '—'?></td>
						<td class="dt-right"><?=$_u['NearestMiles'] === null ? '—' : number_format((int)$_u['NearestMiles'])?></td>
					</tr>
<?php endforeach; ?>
				</tbody>
			</table>
<?php endif; ?>
		</div>
	</div>
<?php endif; ?>

	<!-- ============ New players who came back ============ -->
	<div class="rp-context" style="margin-top:24px;">
		<i class="fas fa-redo rp-context-icon"></i>
		<span><strong>New players who came back</strong> &mdash; people whose first-ever sign-in was between
			<strong><?=htmlspecialchars((string)($_r['StartDate'] ?? ''))?></strong> and <strong><?=htmlspecialchars((string)($_r['EndDate'] ?? ''))?></strong>,
			and whether they signed in again, anywhere, within <?=$_window?> days. The range stops <?=$_window?> days ago so everyone counted has had the full <?=$_window?> days.</span>
	</div>

	<div class="rp-stats-row">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-user-plus"></i></div>
			<div class="rp-stat-number"><?=number_format($_new)?></div>
			<div class="rp-stat-label">New players</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-user-check"></i></div>
			<div class="rp-stat-number"><?=number_format($_back)?></div>
			<div class="rp-stat-label">Came back within <?=$_window?> days</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-percentage"></i></div>
			<div class="rp-stat-number"><?=$_pct($_back, $_new)?></div>
			<div class="rp-stat-label">Return rate</div>
		</div>
	</div>

	<div class="rp-body">
		<div class="rp-sidebar">
			<div class="rp-filter-card">
				<div class="rp-filter-card-header"><i class="fas fa-sliders-h"></i> First sign-in between</div>
				<div class="rp-filter-card-body">
					<form method="GET" action="<?=htmlspecialchars(HTTP_UI_REMOTE . 'index.php', ENT_QUOTES)?>" class="rp-param-form">
						<input type="hidden" name="Route" value="Admin/recruitment">
						<input type="hidden" name="Days" value="<?=$_fDays?>">
						<div class="rp-form-group">
							<label for="StartDate">Start Date</label>
							<input type="date" id="StartDate" name="StartDate" class="rp-form-input" value="<?=htmlspecialchars((string)($_r['StartDate'] ?? ''), ENT_QUOTES)?>">
						</div>
						<div class="rp-form-group">
							<label for="EndDate">End Date</label>
							<input type="date" id="EndDate" name="EndDate" class="rp-form-input" max="<?=htmlspecialchars(date('Y-m-d', strtotime('-' . $_window . ' days')), ENT_QUOTES)?>" value="<?=htmlspecialchars((string)($_r['EndDate'] ?? ''), ENT_QUOTES)?>">
						</div>
						<button type="submit" class="rp-btn-run">Run Report</button>
					</form>
				</div>
			</div>
			<div class="rp-filter-card">
				<div class="rp-filter-card-header"><i class="fas fa-info-circle"></i> Reading this</div>
				<div class="rp-filter-card-body" style="font-size:13px;line-height:1.5;">
					A player is counted at the park of their first sign-in. A visit only counts if it was entered in the ORK, so a park that records attendance late or not at all will look worse than it is. Small parks swing widely: read the two counts, not only the percentage.
				</div>
			</div>
		</div>

		<div class="rp-table-area">
<?php if (empty($_parks)): ?>
			<div class="rc-empty">
				No first-time sign-ins in this period.
			</div>
<?php else: ?>
			<table class="rp-table display" id="rc-return" style="width:100%">
				<thead>
					<tr>
						<th>Park</th>
						<th>Kingdom</th>
						<th class="dt-right">New Players</th>
						<th class="dt-right">Came Back</th>
						<th class="dt-right">Return %</th>
					</tr>
				</thead>
				<tbody>
<?php foreach ($_parks as $_p): ?>
					<tr>
						<td><a href="<?=UIR?>Park/profile/<?=(int)$_p['ParkId']?>"><?=htmlspecialchars(stripslashes($_p['ParkName']))?></a></td>
						<td><?=htmlspecialchars(stripslashes($_p['KingdomName']))?></td>
						<td class="dt-right"><?=(int)$_p['Newcomers']?></td>
						<td class="dt-right"><?=(int)$_p['Returned']?></td>
						<td class="dt-right"><?=$_p['Newcomers'] > 0 ? (int)round(100 * $_p['Returned'] / $_p['Newcomers']) : 0?>%</td>
					</tr>
<?php endforeach; ?>
				</tbody>
			</table>
<?php endif; ?>
		</div>
	</div>

</div><!-- /.rp-root -->

<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script>
$(function () {
	if ($('#rc-unserved').length) {
		$('#rc-unserved').DataTable({ dom: 't', paging: false, order: [[1, 'desc']] });
	}
	if ($('#rc-return').length) {
		$('#rc-return').DataTable({
			dom: 'lfrtip',
			scrollX: true,
			pageLength: 25,
			order: [[2, 'desc']],
			columnDefs: [{ targets: 4, render: function (d, type) { return type === 'sort' ? parseInt(d, 10) : d; } }]
		});
	}
});
</script>
