<?php
/* ── Auth check ──────────────────────────────────────────── */
$can_delete = !empty($CanDeleteRecommendation);

/* ── Pre-compute stats & scope ────────────────────────────── */
$total               = 0;
$unique_nominees     = [];
$unique_recommenders = [];

if (is_array($AwardRecommendations)) {
	foreach ($AwardRecommendations as $rec) {
		$total++;
		if (!empty($rec['MundaneId']))       $unique_nominees[$rec['MundaneId']] = true;
		if (!empty($rec['RecommendedById'])) $unique_recommenders[$rec['RecommendedById']] = true;
	}
}

/* Scope chip */
$scope_label = '';
$scope_link  = '';
$scope_icon  = 'fa-globe';
$scope_noun  = 'scope';

$_recScopeType = $ScopeType ?? (isset($this->__session->park_id) ? 'park' : (isset($this->__session->kingdom_id) ? 'kingdom' : ''));
$_first = !empty($AwardRecommendations) ? reset($AwardRecommendations) : [];

if ($_recScopeType === 'park') {
	$scope_label = $_first['ParkName']    ?? '';
	$scope_link  = UIR . 'Park/profile/'    . (int)($this->__session->park_id ?? 0);
	$scope_icon  = 'fa-tree';
	$scope_noun  = 'park';
} elseif ($_recScopeType === 'kingdom') {
	$scope_label = $_first['KingdomName'] ?? '';
	$scope_link  = UIR . 'Kingdom/profile/' . (int)($this->__session->kingdom_id ?? 0);
	$scope_icon  = 'fa-chess-rook';
	$scope_noun  = 'kingdom';
}

$_showKingdom = ($_recScopeType === '');
$_showPark    = ($_recScopeType === '' || $_recScopeType === 'kingdom');
/* date column index shifts with extra columns */
$_dateColIdx  = $_showKingdom ? 5 : ($_showPark ? 4 : 3);
$_actionsLast = $this->__session->user_id ? true : false;

/* Pre-sort so initial render matches the header sort indicators */
if (is_array($AwardRecommendations) && count($AwardRecommendations) > 1) {
	usort($AwardRecommendations, function($a, $b) use ($_showKingdom, $_showPark) {
		if ($_showKingdom) {
			$c = strcmp($a['KingdomName'] ?? '', $b['KingdomName'] ?? '');
			if ($c !== 0) return $c;
		}
		if ($_showPark) {
			$c = strcmp($a['ParkName'] ?? '', $b['ParkName'] ?? '');
			if ($c !== 0) return $c;
		}
		return strcmp($a['Persona'] ?? '', $b['Persona'] ?? '');
	});
}
?>

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedheader/3.4.0/css/fixedHeader.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedcolumns/4.3.0/css/fixedColumns.dataTables.min.css">
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">
<style>
/* ── Recommendation status filter (mirrors Kingdom/Park recs tab) ── */
.rp-rec-filter-list { display:flex; flex-direction:column; gap:6px; }
.rp-rec-filter-btn {
	display:block; width:100%; text-align:left; padding:8px 12px;
	border:1px solid #d6dbe4; border-radius:7px; background:#f7f9fc;
	color:#2d3748; font-size:13px; font-weight:600; cursor:pointer;
	transition:background .12s, border-color .12s, color .12s;
}
.rp-rec-filter-btn:hover { background:#eef2f8; border-color:#b9c2d0; }
.rp-rec-filter-btn.rp-rec-filter-active { background:#1a365d; border-color:#1a365d; color:#fff; }
.rp-rec-filter-help { margin:14px 0 0; padding:12px 0 0; border-top:1px solid var(--ork-divider); }
.rp-rec-filter-help dt { font-size:12px; font-weight:700; color:#2d3748; margin-top:8px; }
.rp-rec-filter-help dt:first-child { margin-top:0; }
.rp-rec-filter-help dd { margin:2px 0 0; font-size:11.5px; line-height:1.45; color:#718096; }
.rp-rec-filter-help-default { font-weight:400; color:#a0aec0; }
html[data-theme="dark"] .rp-rec-filter-btn { background:#2a2f3a; border-color:#3a4150; color:#e2e8f0; }
html[data-theme="dark"] .rp-rec-filter-btn:hover { background:#323844; border-color:#4a5262; }
html[data-theme="dark"] .rp-rec-filter-btn.rp-rec-filter-active { background:#3b6db3; border-color:#3b6db3; color:#fff; }
html[data-theme="dark"] .rp-rec-filter-help { border-top-color:#3a4150; }
html[data-theme="dark"] .rp-rec-filter-help dt { color:#e2e8f0; }
html[data-theme="dark"] .rp-rec-filter-help dd { color:#a0aec0; }
html[data-theme="dark"] .rp-rec-filter-help-default { color:#718096; }
</style>

<div class="rp-root">

	<!-- ── Header ─────────────────────────────────────────── -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-star rp-header-icon"></i>
				<h1 class="rp-header-title">Award Recommendations</h1>
			</div>
<?php if ($scope_label) : ?>
			<div class="rp-header-scope">
				<a class="rp-scope-chip" href="<?=$scope_link?>">
					<i class="fas <?=$scope_icon?>"></i>
					<?=htmlspecialchars($scope_label)?>
				</a>
			</div>
<?php endif; ?>
		</div>
		<div class="rp-header-actions">
			<button class="rp-btn-ghost rp-btn-export"><i class="fas fa-download"></i> Export CSV</button>
			<button class="rp-btn-ghost rp-btn-print"><i class="fas fa-print"></i> Print</button>
		</div>
	</div>

	<!-- ── Context strip ──────────────────────────────────── -->
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>Pending award recommendations submitted for players within <?=$scope_label ? htmlspecialchars($scope_label) : 'this ' . $scope_noun ?>. Authorized officers and the original recommender may dismiss recommendations.</span>
	</div>

	<!-- ── Stats row ──────────────────────────────────────── -->
	<div class="rp-stats-row">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-star"></i></div>
			<div class="rp-stat-number"><?=$total?></div>
			<div class="rp-stat-label">Pending Recommendations</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-user"></i></div>
			<div class="rp-stat-number"><?=count($unique_nominees)?></div>
			<div class="rp-stat-label">Unique Nominees</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-users"></i></div>
			<div class="rp-stat-number"><?=count($unique_recommenders)?></div>
			<div class="rp-stat-label">Unique Recommenders</div>
		</div>
	</div>

	<!-- ── Charts placeholder ─────────────────────────────── -->
	<div class="rp-charts-row" id="rp-charts-row"></div>

	<!-- ── Body: sidebar + table ──────────────────────────── -->
	<div class="rp-body">

		<!-- Sidebar -->
		<div class="rp-sidebar">

			<div class="rp-filter-card">
				<div class="rp-filter-card-header">
					<i class="fas fa-filter"></i> Filters
				</div>
				<div class="rp-filter-card-body">
					<div class="rp-rec-filter-list" role="group" aria-label="Recommendation status filter">
						<button type="button" class="rp-rec-filter-btn rp-rec-filter-active" data-filter="open">Open Recs</button>
						<button type="button" class="rp-rec-filter-btn" data-filter="below">Below Rec'd</button>
						<button type="button" class="rp-rec-filter-btn" data-filter="nonladder">Non-Ladder</button>
						<button type="button" class="rp-rec-filter-btn" data-filter="already">At or Above Rec'd</button>
						<button type="button" class="rp-rec-filter-btn" data-filter="all">All</button>
					</div>
					<dl class="rp-rec-filter-help">
						<dt>Open Recs <span class="rp-rec-filter-help-default">(default)</span></dt>
						<dd>All pending recommendations &mdash; both rank-based and flat awards. Hides recs that have already been fulfilled.</dd>
						<dt>Below Rec'd</dt>
						<dd>Players who haven&rsquo;t yet reached the recommended rank. The core action list &mdash; Grant these.</dd>
						<dt>Non-Ladder</dt>
						<dd>Titles such as Master, Noble, or Knight, custom awards, and other non-ranked options.</dd>
						<dt>At or Above Rec'd</dt>
						<dd>Players who already hold this award at or above the recommended rank &mdash; the rec has been fulfilled.</dd>
						<dt>All</dt>
						<dd>Every recommendation regardless of status. Use for a full audit.</dd>
					</dl>
				</div>
			</div>

			<div class="rp-filter-card">
				<div class="rp-filter-card-header">
					<i class="fas fa-table"></i> Column Guide
				</div>
				<div class="rp-filter-card-body">
<?php if ($_showKingdom) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Kingdom</span>
						<span class="rp-col-guide-desc">The kingdom the nominee belongs to.</span>
					</div>
<?php endif; ?>
<?php if ($_showPark) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Park</span>
						<span class="rp-col-guide-desc">The park the nominee belongs to.</span>
					</div>
<?php endif; ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Persona</span>
						<span class="rp-col-guide-desc">The player being recommended for the award.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Award</span>
						<span class="rp-col-guide-desc">The award being recommended.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Rank</span>
						<span class="rp-col-guide-desc">Ladder rank being recommended, if applicable.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Date</span>
						<span class="rp-col-guide-desc">Date the recommendation was submitted.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Last Seconded On</span>
						<span class="rp-col-guide-desc">Date of the most recent second, or N/A if nobody has seconded it. N/A always sorts last.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Sent By</span>
						<span class="rp-col-guide-desc">The player who submitted the recommendation.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Reason</span>
						<span class="rp-col-guide-desc">The recommender's justification for the award.</span>
					</div>
<?php if ($this->__session->user_id) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Actions</span>
						<span class="rp-col-guide-desc">Dismiss a recommendation (officers and the original recommender only).</span>
					</div>
<?php endif; ?>
				</div>
			</div>

		</div><!-- /rp-sidebar -->

		<!-- Table area -->
		<div class="rp-table-area">
			<div id="rec-loading" style="text-align:center;padding:48px 32px;color:#a0aec0">
				<i class="fas fa-spinner fa-spin" style="font-size:28px;display:block;margin-bottom:10px"></i>
				Loading report&hellip;
			</div>
			<div id="rec-table-wrap" style="opacity:0">
			<table id="rec-report-table" class="display" style="width:100%">
				<thead>
					<tr>
<?php if ($_showKingdom) : ?>
						<th>Kingdom</th>
<?php endif; ?>
<?php if ($_showPark) : ?>
						<th>Park</th>
<?php endif; ?>
						<th>Persona</th>
						<th>Award</th>
						<th>Rank</th>
						<th>Date</th>
						<th>Last Seconded On</th>
						<th>Sent By</th>
						<th>Reason</th>
<?php if ($this->__session->user_id) : ?>
						<th>Actions</th>
<?php endif; ?>
					</tr>
				</thead>
				<tbody>
<?php if (is_array($AwardRecommendations)) : ?>
<?php 	foreach ($AwardRecommendations as $rec) : ?>
<?php 		// Seconds carry the database's UTC timestamp while Date is the app's Central
		// wall-clock date, so convert before taking the day or an evening second
		// lands on tomorrow.
		$_secondDates = array_filter(array_column($rec['Seconds'] ?? [], 'CreatedAt'));
		$_lastSeconded = $_secondDates ? date('Y-m-d', strtotime(max($_secondDates) . ' UTC')) : 'N/A'; ?>
				<tr data-filter="<?= !empty($rec['AlreadyHas']) ? 'already' : ((array_key_exists('IsLadder', $rec) ? !empty($rec['IsLadder']) : (int)$rec['Rank'] > 0) ? 'below' : 'nonladder') ?>">
<?php if ($_showKingdom) : ?>
					<td><a href="<?=UIR.'Kingdom/profile/'.(int)$rec['KingdomId']?>"><?=htmlspecialchars($rec['KingdomName'])?></a></td>
<?php endif; ?>
<?php if ($_showPark) : ?>
					<td><a href="<?=UIR.'Park/profile/'.(int)$rec['ParkId']?>"><?=htmlspecialchars($rec['ParkName'])?></a></td>
<?php endif; ?>
					<td><a href='<?=UIR.'Player/profile/'.$rec['MundaneId']?>'><?=htmlspecialchars($rec['Persona'])?></a></td>
					<td><?=htmlspecialchars($rec['AwardName'])?></td>
					<td><?=valid_id($rec['Rank'])?htmlspecialchars($rec['Rank']):''?></td>
					<td><?=htmlspecialchars($rec['DateRecommended'])?></td>
					<td><?=htmlspecialchars($_lastSeconded)?></td>
					<td><a href="<?=UIR.'Player/profile/'.$rec['RecommendedById']?>"><?=htmlspecialchars($rec['RecommendedByName'])?></a></td>
					<td><?=htmlspecialchars($rec['Reason'])?></td>
<?php 		if ($this->__session->user_id) : ?>
					<td>
<?php 			if ($can_delete || $this->__session->user_id == $rec['RecommendedById'] || $this->__session->user_id == $rec['MundaneId']) : ?>
						<a class="rp-action-link confirm-delete-rec" href="<?=UIR.'Player/profile/'.$rec['MundaneId'].'/deleterecommendation/'.$rec['RecommendationsId']?>"><i class="fas fa-times"></i> Dismiss</a>
<?php 			endif; ?>
					</td>
<?php 		endif; ?>
				</tr>
<?php 	endforeach; ?>
<?php endif; ?>
				</tbody>
			</table>
			</div><!-- /rec-table-wrap -->
		</div><!-- /rp-table-area -->

	</div><!-- /rp-body -->

</div><!-- /rp-root -->

<?php if ($this->__session->user_id) : ?>
<style>
#del-rec-overlay {
	display: none; position: fixed; inset: 0; z-index: 9999;
	background: rgba(0,0,0,0.5); align-items: center; justify-content: center;
}
#del-rec-box {
	background: var(--ork-card-bg); border-radius: 12px; max-width: 400px; width: 90%;
	box-shadow: 0 8px 32px rgba(0,0,0,0.22); overflow: hidden;
}
#del-rec-header {
	display: flex; align-items: center; justify-content: space-between;
	padding: 16px 20px; border-bottom: 1px solid var(--ork-divider);
}
#del-rec-header h4 {
	margin: 0; font-size: 16px; font-weight: 600; color: var(--ork-text);
	background: none; border: none; padding: 0; text-shadow: none;
}
#del-rec-body { padding: 18px 20px 8px; }
#del-rec-body p { margin: 0; font-size: 14px; color: var(--ork-text-secondary); text-align: left; line-height: 1.5; }
.del-rec-actions { display: flex; gap: 10px; justify-content: flex-end; padding: 12px 20px 18px; }
.del-rec-actions button {
	padding: 8px 18px; border-radius: 6px; border: 1px solid var(--ork-input-border);
	font-size: 14px; cursor: pointer; background: var(--ork-bg-tertiary); color: var(--ork-text-secondary); font-weight: 500;
}
.del-rec-actions button:hover { background: var(--ork-badge-gray-bg); }
.del-rec-actions button.del-rec-ok {
	background: #c53030; color: #fff; border-color: #c53030;
}
.del-rec-actions button.del-rec-ok:hover { background: #9b2c2c; border-color: #9b2c2c; }
</style>
<div id="del-rec-overlay">
	<div id="del-rec-box">
		<div id="del-rec-header">
			<h4>Dismiss Recommendation?</h4>
		</div>
		<div id="del-rec-body">
			<p>This removes the recommendation from the pending list. Dismissed recommendations are kept, not deleted &mdash; restore one from the Recommendations tab on the Kingdom or Park page.</p>
		</div>
		<div class="del-rec-actions">
			<button id="del-rec-cancel">Cancel</button>
			<button class="del-rec-ok" id="del-rec-ok">Dismiss</button>
		</div>
	</div>
</div>
<?php endif; ?>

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
	window.recActiveFilter = 'open';
	$.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
		if (settings.nTable.id !== 'rec-report-table') return true;
		var f = window.recActiveFilter || 'all';
		if (f === 'all') return true;
		var tr = settings.aoData[dataIndex].nTr;
		var rf = tr ? tr.getAttribute('data-filter') : '';
		if (f === 'open') return rf !== 'already';
		return rf === f;
	});

	// Y-m-d dates that may be "N/A": N/A sorts last in both directions, so this needs
	// its own asc/desc comparators (a "-pre" value would flip with the direction).
	function dateNaLast(dir) {
		return function(a, b) {
			var aNa = a === 'N/A', bNa = b === 'N/A';
			if (aNa || bNa) return aNa - bNa;
			return a === b ? 0 : (a < b ? -dir : dir);
		};
	}
	$.fn.dataTable.ext.type.order['date-na-last-asc']  = dateNaLast(1);
	$.fn.dataTable.ext.type.order['date-na-last-desc'] = dateNaLast(-1);

	var table = $('#rec-report-table').DataTable({
		dom: 'lfrtip',
		buttons: [
<?php if ($this->__session->user_id) : ?>
			{ extend: 'csv',   filename: 'Award Recommendations', exportOptions: { columns: ':not(:last-child)' } },
			{ extend: 'print', exportOptions: { columns: ':not(:last-child)' } }
<?php else : ?>
			{ extend: 'csv',   filename: 'Award Recommendations', exportOptions: { columns: ':visible' } },
			{ extend: 'print', exportOptions: { columns: ':visible' } }
<?php endif; ?>
		],
		columnDefs: [
<?php if ($this->__session->user_id) : ?>
			{ targets: [-1], orderable: false, searchable: false, className: 'dt-center' },
<?php endif; ?>
			{ targets: [<?=$_dateColIdx?>], type: 'date', className: 'dt-right' },
			{ targets: [<?=$_dateColIdx + 1?>], type: 'date-na-last', className: 'dt-right' }
		],
		pageLength: 25,
		order: <?php
			if ($_showKingdom)     echo '[[0,"asc"],[1,"asc"],[2,"asc"]]'; // Kingdom, Park, Persona
			elseif ($_showPark)   echo '[[0,"asc"],[1,"asc"]]';           // Park, Persona
			else                  echo '[[0,"asc"]]';                     // Persona
		?>,
		fixedHeader : { headerOffset: 48 },
		scrollX     : true,
		fixedColumns: { left: 1 }
	});

	$('#rec-loading').hide();
	$('#rec-table-wrap').css('opacity', '1');

	$('.rp-btn-export').on('click', function() { table.button(0).trigger(); });
	$('.rp-btn-print' ).on('click', function() { orkPrintTable(table); });

	$('.rp-rec-filter-btn').on('click', function() {
		$('.rp-rec-filter-btn').removeClass('rp-rec-filter-active');
		$(this).addClass('rp-rec-filter-active');
		window.recActiveFilter = $(this).attr('data-filter');
		table.draw();
	});

<?php if ($this->__session->user_id) : ?>
	var _delRecUrl = null;
	document.getElementById('del-rec-cancel').addEventListener('click', function() {
		document.getElementById('del-rec-overlay').style.display = 'none';
		_delRecUrl = null;
	});
	document.getElementById('del-rec-ok').addEventListener('click', function() {
		if (!_delRecUrl) return;
		var btn = this;
		btn.disabled = true;
		btn.textContent = 'Dismissing…';
		fetch(_delRecUrl, { redirect: 'follow' })
			.catch(function() {})
			.finally(function() { window.location.reload(); });
	});
	$('.confirm-delete-rec').on('click', function(e) {
		e.preventDefault();
		_delRecUrl = $(this).attr('href');
		document.getElementById('del-rec-overlay').style.display = 'flex';
	});
<?php endif; ?>
});
</script>
