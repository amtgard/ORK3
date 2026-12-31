<?php
/* ── Determine variant & pre-compute stats ────────────────── */
$is_suspended = isset($show_suspension);
$is_duespaid  = isset($show_duespaid);

$report_title = $page_title ?? 'Player Roster';

$variant = 'full';
if ($is_suspended)                                                    $variant = 'suspended';
elseif (stripos($report_title, 'inactive')   !== false)               $variant = 'inactive';
elseif (stripos($report_title, 'unwaivered') !== false)               $variant = 'unwaivered';
elseif (stripos($report_title, 'waivered')   !== false)               $variant = 'waivered';

$icon_map = [
	'full'       => 'fa-users',
	'waivered'   => 'fa-file-signature',
	'unwaivered' => 'fa-user-times',
	'inactive'   => 'fa-user-clock',
	'suspended'  => 'fa-ban',
];
$report_icon = $icon_map[$variant] ?? 'fa-users';

$context_map = [
	'full'       => 'All players registered to this %s, regardless of activity status.',
	'waivered'   => 'Players registered to this %s who have a signed waiver on file.',
	'unwaivered' => 'Players registered to this %s who do not have a signed waiver on file.',
	'inactive'   => 'Players registered to this %s who have not attended in the last 6 months.',
	'suspended'  => 'Players currently under a suspension within this %s.',
];

$total           = 0;
$waivered_count  = 0;
$suspended_count = 0;

if (is_array($roster)) {
	foreach ($roster as $player) {
		$total++;
		if (!empty($player['Waivered']))  $waivered_count++;
		if (!empty($player['Suspended'])) $suspended_count++;
	}
}

/* Scope chip */
$scope_label = '';
$scope_link  = '';
$scope_icon  = 'fa-globe';
$scope_noun  = 'kingdom';

$_scopeType = $ScopeType ?? (isset($this->__session->park_id) ? 'park' : (isset($this->__session->kingdom_id) ? 'kingdom' : ''));
$_scopeId   = $ScopeId   ?? ($this->__session->park_id ?? ($this->__session->kingdom_id ?? null));

if ($_scopeType === 'park') {
	$first       = !empty($roster) ? reset($roster) : [];
	$scope_label = $ScopeName ?? ($first['ParkName'] ?? '');
	$scope_link  = UIR . 'Park/profile/'    . (int)$_scopeId;
	$scope_icon  = 'fa-tree';
	$scope_noun  = 'park';
} elseif ($_scopeType === 'kingdom') {
	$first       = !empty($roster) ? reset($roster) : [];
	$scope_label = $ScopeName ?? ($first['KingdomName'] ?? '');
	$scope_link  = UIR . 'Kingdom/profile/' . (int)$_scopeId;
	$scope_icon  = 'fa-chess-rook';
}

if ($variant === 'suspended' && !$scope_label) {
	$context_text = 'Players currently under a suspension throughout all Kingdoms. To remove or add a suspension, see the specific Kingdom level Suspended Player Roster report.';
} else {
	$context_text = sprintf($context_map[$variant] ?? $context_map['full'], $scope_label ?: $scope_noun);
}

/* ── Pre-sort suspended roster server-side ────────────────── */
if ($variant === 'suspended' && is_array($roster) && count($roster) > 1) {
	$_showKingdom = !isset($this->__session->kingdom_id);
	$_showPark    = !isset($this->__session->park_id);
	usort($roster, function($a, $b) use ($_showKingdom, $_showPark) {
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

/* ── Remove-suspension auth ────────────────────────────────── */
$_canRemoveAny = !empty($RosterCanRemoveAny);
$_canRemoveMap = is_array($RosterCanRemoveMap ?? null) ? $RosterCanRemoveMap : [];
?>

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedheader/3.4.0/css/fixedHeader.dataTables.min.css">
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">

<div class="rp-root">

	<!-- ── Header ─────────────────────────────────────────── -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas <?=$report_icon?> rp-header-icon"></i>
				<h1 class="rp-header-title"><?=htmlspecialchars($report_title)?></h1>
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
<?php if ($_canRemoveAny && $_scopeType === 'kingdom') : ?>
			<button class="rp-btn-ghost" id="rp-suspend-player-btn" style="color:#feb2b2;border-color:#feb2b2"><i class="fas fa-ban"></i> Suspend Player</button><?php /* color-ok: red on the dark report header */ ?>
<?php endif; ?>
			<button class="rp-btn-ghost rp-btn-export"><i class="fas fa-download"></i> Export CSV</button>
			<button class="rp-btn-ghost rp-btn-print"><i class="fas fa-print"></i> Print</button>
		</div>
	</div>

	<!-- ── Context strip ──────────────────────────────────── -->
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span><?=htmlspecialchars($context_text)?></span>
	</div>

	<!-- ── Stats row ──────────────────────────────────────── -->
<?php if ($variant !== 'suspended') : ?>
	<div class="rp-stats-row">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas <?=$report_icon?>"></i></div>
			<div class="rp-stat-number"><?=$total?></div>
			<div class="rp-stat-label"><?=htmlspecialchars($report_title)?></div>
		</div>
<?php if ($variant !== 'waivered') : ?>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-file-signature"></i></div>
			<div class="rp-stat-number"><?=$waivered_count?></div>
			<div class="rp-stat-label">Waivered</div>
		</div>
<?php endif; ?>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-ban"></i></div>
			<div class="rp-stat-number"><?=$suspended_count?></div>
			<div class="rp-stat-label">Suspended</div>
		</div>
	</div>
<?php endif; ?>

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
<?php if ($is_suspended) : ?>
					<label style="display:flex;align-items:center;gap:8px;font-size:.9em;color:var(--ork-text-secondary,#4a5568);cursor:pointer;user-select:none;">
						<input type="checkbox" id="rp-propagates-filter" style="width:14px;height:14px;accent-color:var(--ork-btn-danger-bg);cursor:pointer;">
						Propagating suspensions only
					</label>
<?php else : ?>
					<p class="rp-no-filters">This report has no filter options.</p>
<?php endif; ?>
				</div>
			</div>

			<div class="rp-filter-card">
				<div class="rp-filter-card-header">
					<i class="fas fa-table"></i> Column Guide
				</div>
				<div class="rp-filter-card-body">
<?php /* Keep these in the same order, under the same conditions, as the table header below. */ ?>
<?php if (!isset($this->__session->kingdom_id)) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Kingdom</span>
						<span class="rp-col-guide-desc">The player's kingdom; links to its page.</span>
					</div>
<?php endif; ?>
<?php if (!isset($this->__session->park_id)) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Park</span>
						<span class="rp-col-guide-desc">The player's home park; links to its page.</span>
					</div>
<?php endif; ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Persona</span>
						<span class="rp-col-guide-desc">Player's in-game name; links to their profile.</span>
					</div>
<?php if ($_canRemoveAny) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Actions</span>
						<span class="rp-col-guide-desc">Lift the suspension, where you have authority to do so.</span>
					</div>
<?php endif; ?>
<?php if (!empty($CanViewMundane)) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Mundane</span>
						<span class="rp-col-guide-desc">Player's real name, visible only to authorized users. Shows "Restricted" when hidden.</span>
					</div>
<?php endif; ?>
<?php if (!$is_suspended) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Waivered</span>
						<span class="rp-col-guide-desc">Whether a signed waiver is on file for this player.</span>
					</div>
<?php endif; ?>
<?php if ($is_duespaid) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Dues Paid</span>
						<span class="rp-col-guide-desc">Whether the player has a current dues record on file.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Dues Through</span>
						<span class="rp-col-guide-desc">Date through which the dues record is valid.</span>
					</div>
<?php endif; ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Last Sign-in</span>
						<span class="rp-col-guide-desc">Date of the player's most recent attendance record.</span>
					</div>
<?php if ($is_suspended) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Suspended At</span>
						<span class="rp-col-guide-desc">Date the suspension was recorded in the system.</span>
					</div>
<?php endif; ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Suspended Until</span>
						<span class="rp-col-guide-desc">Date through which the player is suspended. Blank if not currently suspended.</span>
					</div>
<?php if ($is_suspended) : ?>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Propagates</span>
						<span class="rp-col-guide-desc">Whether the suspension applies across all Kingdoms.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Suspended By</span>
						<span class="rp-col-guide-desc">The player responsible for the suspension — may differ from the admin who entered the record.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name">Comments</span>
						<span class="rp-col-guide-desc">Reason or notes attached to the suspension.</span>
					</div>
<?php endif; ?>
				</div>
			</div>

		</div><!-- /rp-sidebar -->

		<!-- Table area -->
		<div class="rp-table-area">
			<div id="rp-roster-loading" style="text-align:center;padding:48px 32px;color:var(--ork-text-hint)">
				<i class="fas fa-spinner fa-spin" style="font-size:var(--ork-font-size-5xl);display:block;margin-bottom:10px"></i>
				Loading report&hellip;
			</div>
			<div id="rp-roster-table-wrap" style="opacity:0;overflow-x:auto">
			<table id="roster-report-table" class="display" style="width:100%">
				<thead>
					<tr>
<?php if (!isset($this->__session->kingdom_id)) : ?>
						<th>Kingdom</th>
<?php endif; ?>
<?php if (!isset($this->__session->park_id)) : ?>
						<th>Park</th>
<?php endif; ?>
						<th>Persona</th>
<?php if ($_canRemoveAny) : ?>
						<th class="rp-col-actions">Actions</th>
<?php endif; ?>
<?php if (!empty($CanViewMundane)) : ?>
						<th>Mundane</th>
<?php endif; ?>
<?php if (!$is_suspended) : ?>
						<th>Waivered</th>
<?php endif; ?>
<?php if ($is_duespaid) : ?>
						<th>Dues Paid</th>
						<th>Dues Through</th>
<?php endif; ?>
						<th>Last Sign-in</th>
<?php if ($is_suspended) : ?>
						<th>Suspended At</th>
<?php endif; ?>
						<th>Suspended Until</th>
<?php if ($is_suspended) : ?>
						<th class="rp-col-propagates">Propagates</th>
						<th>Suspended By</th>
						<th>Comments</th>
<?php endif; ?>
				</tr>
			</thead>
				<tbody>
<?php if (is_array($roster)) : ?>
<?php 	foreach ($roster as $player) : ?>
				<tr<?=$player['Suspended'] ? ' class="rp-row-suspended"' : ''?>>
<?php 		if (!isset($this->__session->kingdom_id)) : ?>
					<td><a href='<?=UIR.'Kingdom/profile/'.$player['KingdomId']?>'><?=htmlspecialchars($player['KingdomName'])?></a></td>
<?php 		endif; ?>
<?php 		if (!isset($this->__session->park_id)) : ?>
					<td><a href='<?=UIR.'Park/profile/'.$player['ParkId']?>'><?=htmlspecialchars($player['ParkName'])?></a></td>
<?php 		endif; ?>
					<td><a href='<?=UIR.'Player/profile/'.$player['MundaneId']?>'><?= trimlen($player['Persona']) > 0 ? htmlspecialchars($player['Persona']) : '<i>No Persona</i>' ?></a></td>
<?php 		if ($_canRemoveAny) : ?>
				<td><?php if ($_isOrkAdmin || !empty($_canRemoveMap[(int)$player['MundaneId']])) : ?>
					<a class="rp-action-link rp-edit-suspension"
						href="#"
						data-mundane-id="<?=(int)$player['MundaneId']?>"
						data-persona="<?=htmlspecialchars($player['Persona'] ?? '')?>"
						data-suspended-at="<?=htmlspecialchars($player['SuspendedAt'] ?? '')?>"
						data-suspended-until="<?=htmlspecialchars($player['SuspendedUntil'] ?? '')?>"
						data-suspension="<?=htmlspecialchars($player['Suspension'] ?? '')?>"
						data-propagates="<?= isset($player['SuspensionPropagates']) ? (int)$player['SuspensionPropagates'] : '' ?>"
						data-suspendator-id="<?= (int)($player['SuspendatorId'] ?? 0) ?>"
						data-suspendator-persona="<?=htmlspecialchars($player['Suspendator'] ?? '')?>">
						<i class="fas fa-pencil-alt" style="margin-right:3px"></i> Edit
					</a>
					&nbsp;·&nbsp;
					<a class="rp-action-link rp-remove-suspension"
						href="#"
						data-mundane-id="<?=(int)$player['MundaneId']?>"
						data-persona="<?=htmlspecialchars($player['Persona'] ?? 'this player')?>">
						<i class="fas fa-ban" style="margin-right:3px"></i> Remove
					</a>
				<?php endif; ?></td>
<?php 		endif; ?>
<?php if (!empty($CanViewMundane)) : ?>
					<td><?= $player['Displayable'] == 0 ? "<span class='restricted-player-display'>Restricted</span>" : htmlspecialchars($player['Surname'].', '.$player['GivenName']) ?></td>
<?php endif; ?>
<?php if (!$is_suspended) : ?>
					<td><?= $player['Waivered'] == 1 ? 'Waiver' : '' ?></td>
<?php endif; ?>
<?php 		if ($is_duespaid) : ?>
					<td><?= $player['DuesPaid']    ? 'Paid'              : '' ?></td>
					<td><?= $player['DuesThrough'] ? htmlspecialchars($player['DuesThrough']) : '' ?></td>
<?php 		endif; ?>
					<td><?=htmlspecialchars($player['LastSignIn'] ?? '')?></td>
<?php 		if ($is_suspended) : ?>
					<td><?=htmlspecialchars($player['SuspendedAt'] ?? '')?></td>
<?php 		endif; ?>
					<td><?php if (!empty($player['Suspended'])) { $_until = $player['SuspendedUntil'] ?? ''; echo ($_until && $_until !== '0000-00-00') ? htmlspecialchars($_until) : 'Indefinite'; } ?></td>
<?php 		if ($is_suspended) : ?>
					<td><?php
					$_prop = $player['SuspensionPropagates'] ?? null;
					if ($_prop === null)  echo '<span style="color:var(--ork-text-hint)">—</span>';
					elseif ($_prop)       echo '<span title="Propagates to all Kingdoms" style="color:var(--ork-text,#2d3748)">Yes</span>';
					else                  echo '<span title="Local only" style="color:var(--ork-text-hint)">No</span>';
				?></td>
					<td><?=htmlspecialchars($player['Suspendator'] ?? '')?></td>
					<td><?=htmlspecialchars($player['Suspension']  ?? '')?></td>
<?php 		endif; ?>
				</tr>
<?php 	endforeach; ?>
<?php endif; ?>
				</tbody>
			</table>
			</div><!-- /rp-roster-table-wrap -->
		</div><!-- /rp-table-area -->

	</div><!-- /rp-body -->

</div><!-- /rp-root -->


<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/fixedheader/3.4.0/js/dataTables.fixedHeader.min.js"></script>
<script src="<?=HTTP_TEMPLATE?>default/script/ork-print.js"></script>

<script>
$(function() {
	var table = $('#roster-report-table').DataTable({
		dom: 'lfrtip',
		buttons: [
			{
				extend: 'csv',
				filename: '<?=addslashes($report_title)?>',
				exportOptions: { columns: ':visible:not(.no-export)' }
			},
			{
				extend: 'print',
				exportOptions: { columns: ':visible:not(.no-export)' }
			}
		],
		columnDefs: [
			{ targets: [0], responsivePriority: 1 },
<?php if ($is_suspended) : ?>
			{ targets: '.rp-col-propagates', responsivePriority: 2 },
<?php endif; ?>
<?php if ($_canRemoveAny) : ?>
			{ targets: '.rp-col-actions', orderable: false, searchable: false, className: 'no-export' }
<?php endif; ?>
		],
		scrollX    : true,
		pageLength : 25,
		order: <?php
			$_colIdx    = 0;
			$sortOrder  = [];
			if (!isset($this->__session->kingdom_id)) {
				$sortOrder[] = [$_colIdx++, 'asc']; // Kingdom
			}
			if (!isset($this->__session->park_id)) {
				$sortOrder[] = [$_colIdx++, 'asc']; // Park
			}
			$sortOrder[] = [$_colIdx, 'asc'];        // Persona
			echo json_encode($sortOrder);
		?>,
		fixedHeader : <?= $is_suspended ? 'false' : '{ headerOffset: 48 }' ?>,
		initComplete: function() {
			$('#rp-roster-loading').hide();
			$('#rp-roster-table-wrap').css('opacity', '1');
			this.api().columns.adjust();
		}
	});

	$('.rp-btn-export').on('click', function() { table.button(0).trigger(); });
	$('.rp-btn-print' ).on('click', function() { orkPrintTable(table); });

<?php if ($is_suspended) : ?>
	// Propagates filter
	var _propagatesColIdx = (function() {
		var idx = 0;
		<?php if (!isset($this->__session->kingdom_id)) { echo 'idx++;'; } ?>
		<?php if (!isset($this->__session->park_id)) { echo 'idx++;'; } ?>
		idx++; // Persona
		<?php if ($_canRemoveAny) { echo 'idx++;'; } ?>
		<?php if (!empty($CanViewMundane)) { echo 'idx++;'; } ?>
		idx++; // Last Sign-in
		idx++; // Suspended At
		idx++; // Suspended Until
		return idx; // Propagates
	})();
	$.fn.dataTable.ext.search.push(function(settings, data) {
		if (!$('#rp-propagates-filter').is(':checked')) return true;
		return data[_propagatesColIdx].indexOf('Yes') !== -1;
	});
	$('#rp-propagates-filter').on('change', function() { table.draw(); });
<?php endif; ?>
});
</script>

<?php if ($_canRemoveAny) : ?>
<!-- Remove suspension overlay -->
<div id="rm-susp-overlay" style="display:none;position:fixed;inset:0;z-index:9999;background:var(--ork-scrim);align-items:center;justify-content:center;">
	<div id="rm-susp-box" style="background:var(--ork-card-bg);color:var(--ork-text);border-radius:var(--ork-radius-xl);box-shadow:var(--ork-shadow-dialog);max-width:440px;width:90%;padding:28px 28px 22px;">
		<div style="font-size:1.08em;font-weight:600;color:var(--ork-text);margin-bottom:10px"><i class="fas fa-ban" style="color:var(--ork-red-danger);margin-right:7px"></i>Remove Suspension</div>
		<div id="rm-susp-body" style="color:var(--ork-text-secondary);font-size:.97em;margin-bottom:20px">You are about to remove a suspension, this cannot be undone. Are you sure you want to proceed?</div>
		<div style="display:flex;justify-content:flex-end;gap:10px">
			<button id="rm-susp-cancel" style="padding:7px 18px;border:1px solid var(--ork-input-border);background:var(--ork-card-bg);color:var(--ork-text-secondary);border-radius:var(--ork-radius-md);cursor:pointer;font-size:.95em">Cancel</button>
			<button id="rm-susp-confirm" style="padding:7px 18px;background:var(--ork-btn-danger-bg);color:var(--ork-text-on-accent);border:none;border-radius:var(--ork-radius-md);cursor:pointer;font-size:.95em;font-weight:600">Remove Suspension</button>
		</div>
	</div>
</div>
<script>
(function() {
	var _suspUrl    = '<?= $_isOrkAdmin ? UIR . 'Admin/ajax/suspendplayer' : UIR . 'KingdomAjax/suspendplayer' ?>';
	var _pendingMid = null;

	function showOverlay(mid) {
		_pendingMid = mid;
		var overlay = document.getElementById('rm-susp-overlay');
		overlay.style.display = 'flex';
	}
	function hideOverlay() {
		document.getElementById('rm-susp-overlay').style.display = 'none';
		_pendingMid = null;
	}

	document.getElementById('rm-susp-cancel').addEventListener('click', hideOverlay);
	document.getElementById('rm-susp-overlay').addEventListener('click', function(e) {
		if (e.target === this) hideOverlay();
	});

	document.getElementById('rm-susp-confirm').addEventListener('click', function() {
		if (!_pendingMid) return;
		var btn = this;
		btn.textContent = 'Removing…';
		btn.disabled = true;
		var fd = new FormData();
		fd.append('MundaneId', _pendingMid);
		fd.append('Suspended', '0'); // 0 = unsuspend
		fetch(_suspUrl, { method: 'POST', body: fd, redirect: 'follow' })
			.catch(function() {})
			.finally(function() { window.location.reload(); });
	});

	$(document).on('click', '.rp-remove-suspension', function(e) {
		e.preventDefault();
		showOverlay($(this).data('mundane-id'));
	});
})();
</script>

<!-- Edit suspension overlay -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<div id="es-overlay" style="display:none;position:fixed;inset:0;z-index:9999;background:var(--ork-scrim);align-items:center;justify-content:center;">
	<div id="es-box" style="background:var(--ork-card-bg);color:var(--ork-text);border-radius:var(--ork-radius-xl);box-shadow:var(--ork-shadow-dialog);max-width:520px;width:95%;padding:28px 28px 22px;max-height:90vh;max-height:90dvh;overflow-y:auto;">
		<div style="font-size:1.08em;font-weight:600;color:var(--ork-text);margin-bottom:18px"><i class="fas fa-pencil-alt" style="color:var(--ork-text-secondary);margin-right:7px"></i>Edit Suspension</div>

		<div id="es-error" style="display:none;background:var(--ork-alert-danger-bg);border:1px solid var(--ork-alert-danger-border);color:var(--ork-alert-danger-text);border-radius:var(--ork-radius-md);padding:8px 12px;margin-bottom:14px;font-size:.93em"></div>

		<div style="margin-bottom:14px">
			<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Player</label>
			<div id="es-player-name" style="padding:7px 10px;background:var(--ork-bg-inset);border:1px solid var(--ork-border);border-radius:var(--ork-radius-md);font-size:.95em;color:var(--ork-text)"></div>
			<input type="hidden" id="es-player-id">
		</div>

		<div style="margin-bottom:14px">
			<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Suspended By</label>
			<div style="position:relative">
				<input type="text" id="es-by-text" autocomplete="off" placeholder="Leave blank to keep existing"
					style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em">
				<div id="es-by-results" style="display:none;position:absolute;left:0;right:0;top:100%;background:var(--ork-card-bg);border:1px solid var(--ork-input-border);border-top:none;box-shadow:var(--ork-shadow-dropdown);border-radius:0 0 var(--ork-radius-md) var(--ork-radius-md);z-index:10;max-height:180px;overflow-y:auto"></div>
			</div>
			<input type="hidden" id="es-by-id">
		</div>

		<div style="display:flex;gap:14px;margin-bottom:14px">
			<div style="flex:1">
				<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Suspended From <span style="color:var(--ork-red-danger)">*</span></label>
				<input type="text" id="es-from" autocomplete="off" placeholder="Select date"
					style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em">
			</div>
			<div style="flex:1">
				<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Suspended Until</label>
				<input type="text" id="es-until" autocomplete="off" placeholder="Select date"
					style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em">
				<label style="display:flex;align-items:center;gap:6px;margin-top:6px;font-size:.88em;color:var(--ork-text-secondary);cursor:pointer">
					<input type="checkbox" id="es-indefinite"> Indefinite
				</label>
			</div>
		</div>

		<div style="margin-bottom:14px">
			<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Public comment</label>
			<textarea id="es-comment" maxlength="100" rows="3" placeholder="Public comment (visible to everyone, max 100 characters)"
				style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em;resize:vertical"></textarea>
			<div id="es-char-count" style="text-align:right;font-size:.8em;color:var(--ork-text-hint);margin-top:2px">0 / 100</div>
		</div>

		<div style="margin-bottom:20px">
			<label style="display:flex;align-items:center;gap:8px;font-size:.93em;color:var(--ork-text);cursor:pointer;user-select:none;">
				<input type="checkbox" id="es-propagates" style="width:16px;height:16px;accent-color:var(--ork-btn-danger-bg);cursor:pointer;">
				Suspension propagates to all Kingdoms
			</label>
		</div>

		<div style="display:flex;justify-content:flex-end;gap:10px">
			<button id="es-cancel" style="padding:7px 18px;border:1px solid var(--ork-input-border);background:var(--ork-card-bg);color:var(--ork-text-secondary);border-radius:var(--ork-radius-md);cursor:pointer;font-size:.95em">Cancel</button>
			<button id="es-submit" style="padding:7px 18px;background:var(--ork-btn-primary-bg);color:var(--ork-text-on-accent);border:none;border-radius:var(--ork-radius-md);cursor:pointer;font-size:.95em;font-weight:600"><i class="fas fa-save"></i> Save Changes</button>
		</div>
	</div>
</div>
<script>
(function() {
	var _suspUrl    = '<?= $_isOrkAdmin ? UIR . 'Admin/ajax/suspendplayer' : UIR . 'KingdomAjax/suspendplayer' ?>';
	var _searchUrl  = '<?= UIR ?>KingdomAjax/playersearch/<?= (int)$_scopeId ?>&scope=all';
	var _fpFrom, _fpUntil;

	_fpFrom  = flatpickr('#es-from',  { dateFormat: 'Y-m-d' });
	_fpUntil = flatpickr('#es-until', { dateFormat: 'Y-m-d' });

	function setIndefinite(indef) {
		document.getElementById('es-indefinite').checked = indef;
		var untilInput = document.getElementById('es-until');
		if (indef) {
			_fpUntil.clear();
			untilInput.disabled = true;
			untilInput.style.opacity = '0.4';
		} else {
			untilInput.disabled = false;
			untilInput.style.opacity = '1';
		}
	}

	// Suspended By autocomplete for edit modal
	(function() {
		var timer = null;
		var textEl    = document.getElementById('es-by-text');
		var hiddenEl  = document.getElementById('es-by-id');
		var resultsEl = document.getElementById('es-by-results');

		function getItems() { return Array.from(resultsEl.querySelectorAll('[data-ac-item]')); }
		function highlight(items, idx) {
			items.forEach(function(el, i) { el.style.background = i === idx ? 'rgba(66,153,225,0.15)' : ''; });
		}
		function select(p) {
			textEl.value   = p.Persona;
			hiddenEl.value = p.MundaneId;
			resultsEl.style.display = 'none';
		}
		textEl.addEventListener('input', function() {
			var q = this.value.trim();
			hiddenEl.value = '';
			clearTimeout(timer);
			if (q.length < 2) { resultsEl.style.display = 'none'; return; }
			timer = setTimeout(function() {
				fetch(_searchUrl + '&q=' + encodeURIComponent(q))
					.then(function(r) { return r.json(); })
					.then(function(data) {
						resultsEl.innerHTML = '';
						if (!data.length) { resultsEl.style.display = 'none'; return; }
						data.forEach(function(p) {
							var div = document.createElement('div');
							div.setAttribute('data-ac-item', '1');
							div.style.cssText = 'padding:7px 10px;cursor:pointer;font-size:.92em;border-bottom:1px solid var(--ork-divider)';
							div.textContent = p.Persona + (p.ParkName ? ' — ' + p.ParkName : '');
							div.addEventListener('mousedown', function(e) { e.preventDefault(); });
							div.addEventListener('click', function() { select(p); });
							resultsEl.appendChild(div);
						});
						resultsEl.style.display = 'block';
					});
			}, 200);
		});
		textEl.addEventListener('keydown', function(e) {
			var items = getItems();
			if (!items.length) return;
			var cur = items.findIndex(function(el) { return el.style.background !== ''; });
			if (e.key === 'ArrowDown') { e.preventDefault(); var n = cur < items.length-1 ? cur+1 : 0; highlight(items,n); items[n].scrollIntoView({block:'nearest'}); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); var p = cur > 0 ? cur-1 : items.length-1; highlight(items,p); items[p].scrollIntoView({block:'nearest'}); }
			else if (e.key === 'Enter')   { if (cur >= 0) { e.preventDefault(); items[cur].click(); } }
			else if (e.key === 'Escape')  { resultsEl.style.display = 'none'; }
		});
		textEl.addEventListener('blur', function() {
			setTimeout(function() { resultsEl.style.display = 'none'; }, 150);
		});
	})();

	function openEditOverlay(data) {
		document.getElementById('es-player-name').textContent = data.persona;
		document.getElementById('es-player-id').value         = data.mundaneId;
		document.getElementById('es-by-text').value           = data.suspendatorPersona || '';
		document.getElementById('es-by-id').value             = data.suspendatorId ? String(data.suspendatorId) : '';
		document.getElementById('es-error').style.display     = 'none';

		_fpFrom.setDate(data.suspendedAt || '', true);

		var indef = !data.suspendedUntil || data.suspendedUntil === '0000-00-00';
		setIndefinite(indef);
		if (!indef) _fpUntil.setDate(data.suspendedUntil, true);

		var comment = data.suspension || '';
		document.getElementById('es-comment').value           = comment;
		document.getElementById('es-char-count').textContent  = comment.length + ' / 100';

		document.getElementById('es-propagates').checked = data.propagates === '1';

		document.getElementById('es-overlay').style.display = 'flex';
	}

	function closeOverlay() {
		document.getElementById('es-overlay').style.display = 'none';
		var btn = document.getElementById('es-submit');
		btn.innerHTML = '<i class="fas fa-save"></i> Save Changes';
		btn.disabled  = false;
	}

	document.getElementById('es-cancel').addEventListener('click', closeOverlay);
	document.getElementById('es-overlay').addEventListener('click', function(e) {
		if (e.target === this) closeOverlay();
	});

	document.getElementById('es-indefinite').addEventListener('change', function() {
		setIndefinite(this.checked);
	});

	document.getElementById('es-comment').addEventListener('input', function() {
		document.getElementById('es-char-count').textContent = this.value.length + ' / 100';
	});

	document.getElementById('es-submit').addEventListener('click', function() {
		var btn       = this;
		var mundaneId = document.getElementById('es-player-id').value;
		var from      = document.getElementById('es-from').value;
		var indefinite = document.getElementById('es-indefinite').checked;
		var until     = document.getElementById('es-until').value;
		var comment   = document.getElementById('es-comment').value.trim();
		var propagates = document.getElementById('es-propagates').checked ? '1' : '0';

		document.getElementById('es-error').style.display = 'none';

		if (!from) {
			var err = document.getElementById('es-error');
			err.textContent = 'Please select a Suspended From date.';
			err.style.display = 'block';
			return;
		}

		btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving\u2026';
		btn.disabled  = true;

		var fd = new FormData();
		var byId = document.getElementById('es-by-id').value;
		fd.append('MundaneId',   mundaneId);
		if (byId) fd.append('SuspendedById', byId);
		fd.append('SuspendedAt', from);
		if (!indefinite) fd.append('SuspendedUntil', until);
		fd.append('Suspension',        comment);
		fd.append('SuspensionPropagates', propagates);
		fd.append('Suspended', '1'); // 1 = suspend/update

		fetch(_suspUrl, { method: 'POST', body: fd, redirect: 'follow' })
			.then(function() { window.location.reload(); })
			.catch(function() {
				var err = document.getElementById('es-error');
				err.textContent = 'An error occurred. Please try again.';
				err.style.display = 'block';
				btn.innerHTML = '<i class="fas fa-save"></i> Save Changes';
				btn.disabled  = false;
			});
	});

	$(document).on('click', '.rp-edit-suspension', function(e) {
		e.preventDefault();
		var el = this;
		openEditOverlay({
			mundaneId:          $(el).data('mundane-id'),
			persona:            $(el).data('persona'),
			suspendedAt:        $(el).data('suspended-at'),
			suspendedUntil:     $(el).data('suspended-until'),
			suspension:         $(el).data('suspension'),
			propagates:         String($(el).data('propagates')),
			suspendatorId:      $(el).data('suspendator-id') || 0,
			suspendatorPersona: $(el).data('suspendator-persona') || ''
		});
	});
})();
</script>
<?php endif; ?>

<?php if ($_canRemoveAny && $_scopeType === 'kingdom') : ?>
<!-- Suspend Player overlay -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<div id="sp-overlay" style="display:none;position:fixed;inset:0;z-index:9999;background:var(--ork-scrim);align-items:center;justify-content:center;">
	<div id="sp-box" style="background:var(--ork-card-bg);color:var(--ork-text);border-radius:var(--ork-radius-xl);box-shadow:var(--ork-shadow-dialog);max-width:520px;width:95%;padding:28px 28px 22px;max-height:90vh;max-height:90dvh;overflow-y:auto;">
		<div style="font-size:1.08em;font-weight:600;color:var(--ork-text);margin-bottom:18px"><i class="fas fa-ban" style="color:var(--ork-red-danger);margin-right:7px"></i>Suspend Player</div>

		<div id="sp-error" style="display:none;background:var(--ork-alert-danger-bg);border:1px solid var(--ork-alert-danger-border);color:var(--ork-alert-danger-text);border-radius:var(--ork-radius-md);padding:8px 12px;margin-bottom:14px;font-size:.93em"></div>

		<div style="margin-bottom:14px">
			<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Park</label>
			<select id="sp-park" style="width:100%;padding:7px 10px;border:1px solid var(--ork-input-border);border-radius:var(--ork-radius-md);font-size:.95em;background:var(--ork-input-bg)">
				<option value="">Loading parks…</option>
			</select>
		</div>

		<div style="margin-bottom:14px">
			<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Player <span style="color:var(--ork-red-danger)">*</span></label>
			<div style="position:relative">
				<input type="text" id="sp-player-text" autocomplete="off" placeholder="Search by persona or name…"
					style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em">
				<div id="sp-player-results" style="display:none;position:absolute;left:0;right:0;top:100%;background:var(--ork-card-bg);border:1px solid var(--ork-input-border);border-top:none;box-shadow:var(--ork-shadow-dropdown);border-radius:0 0 var(--ork-radius-md) var(--ork-radius-md);z-index:10;max-height:180px;overflow-y:auto"></div>
			</div>
			<input type="hidden" id="sp-player-id">
		</div>

		<div style="margin-bottom:14px">
			<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Suspended By</label>
			<div style="position:relative">
				<input type="text" id="sp-by-text" autocomplete="off" placeholder="Default: you (leave blank to use your account)"
					style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em">
				<div id="sp-by-results" style="display:none;position:absolute;left:0;right:0;top:100%;background:var(--ork-card-bg);border:1px solid var(--ork-input-border);border-top:none;box-shadow:var(--ork-shadow-dropdown);border-radius:0 0 var(--ork-radius-md) var(--ork-radius-md);z-index:10;max-height:180px;overflow-y:auto"></div>
			</div>
			<input type="hidden" id="sp-by-id">
		</div>

		<div style="display:flex;gap:14px;margin-bottom:14px">
			<div style="flex:1">
				<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Suspended From <span style="color:var(--ork-red-danger)">*</span></label>
				<input type="text" id="sp-from" autocomplete="off" placeholder="Select date"
					style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em">
			</div>
			<div style="flex:1">
				<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Suspended Until</label>
				<input type="text" id="sp-until" autocomplete="off" placeholder="Select date"
					style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em">
				<label style="display:flex;align-items:center;gap:6px;margin-top:6px;font-size:.88em;color:var(--ork-text-secondary);cursor:pointer">
					<input type="checkbox" id="sp-indefinite"> Indefinite
				</label>
			</div>
		</div>

		<div style="margin-bottom:14px">
			<label style="display:block;font-size:.88em;font-weight:600;color:var(--ork-text-secondary);margin-bottom:4px">Public comment</label>
			<textarea id="sp-comment" maxlength="100" rows="3" placeholder="Public comment (visible to everyone, max 100 characters)"
				style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid var(--ork-input-border);background:var(--ork-input-bg);border-radius:var(--ork-radius-md);font-size:.95em;resize:vertical"></textarea>
			<div id="sp-char-count" style="text-align:right;font-size:.8em;color:var(--ork-text-hint);margin-top:2px">0 / 100</div>
		</div>

		<div style="margin-bottom:20px">
			<label style="display:flex;align-items:center;gap:8px;font-size:.93em;color:var(--ork-text);cursor:pointer;user-select:none;">
				<input type="checkbox" id="sp-propagates" checked style="width:16px;height:16px;accent-color:var(--ork-btn-danger-bg);cursor:pointer;">
				Suspension propagates to all Kingdoms
			</label>
		</div>

		<div style="display:flex;justify-content:flex-end;gap:10px">
			<button id="sp-cancel" style="padding:7px 18px;border:1px solid var(--ork-input-border);background:var(--ork-card-bg);color:var(--ork-text-secondary);border-radius:var(--ork-radius-md);cursor:pointer;font-size:.95em">Cancel</button>
			<button id="sp-submit" style="padding:7px 18px;background:var(--ork-btn-danger-hover-bg);color:var(--ork-text-on-accent);border:none;border-radius:var(--ork-radius-md);cursor:pointer;font-size:.95em;font-weight:600"><i class="fas fa-ban"></i> Suspend Player</button>
		</div>
	</div>
</div>
<script>
(function() {
	var _kingdomId  = <?= (int)$_scopeId ?>;
	var _suspendatorId = <?= (int)$this->__session->user_id ?>;
	var _suspUrl    = '<?= $_isOrkAdmin ? UIR . 'Admin/ajax/suspendplayer' : UIR . 'KingdomAjax/suspendplayer' ?>';
	var _parksUrl   = '<?= UIR ?>KingdomAjax/kingdom/' + _kingdomId + '/getparks';
	var _searchUrl  = '<?= UIR ?>KingdomAjax/playersearch/' + _kingdomId;
	var _parksLoaded = false;
	var _fpFrom, _fpUntil;

	// Flatpickr init
	_fpFrom  = flatpickr('#sp-from',  { dateFormat: 'Y-m-d', defaultDate: 'today' });
	_fpUntil = flatpickr('#sp-until', {
		dateFormat: 'Y-m-d',
		onChange: function() { updateSubmitBtn(); }
	});

	function updateSubmitBtn() {
		var indefinite = document.getElementById('sp-indefinite').checked;
		var until      = document.getElementById('sp-until').value;
		var player     = document.getElementById('sp-player-id').value;
		var btn        = document.getElementById('sp-submit');
		var disabled   = !player || (!indefinite && !until);
		btn.disabled       = disabled;
		btn.style.opacity  = disabled ? '0.5' : '1';
		btn.style.cursor   = disabled ? 'not-allowed' : 'pointer';
	}

	// Indefinite toggle
	document.getElementById('sp-indefinite').addEventListener('change', function() {
		var untilInput = document.getElementById('sp-until');
		if (this.checked) {
			_fpUntil.clear();
			untilInput.disabled = true;
			untilInput.style.opacity = '0.4';
		} else {
			untilInput.disabled = false;
			untilInput.style.opacity = '1';
		}
		updateSubmitBtn();
	});

	// Char counter
	document.getElementById('sp-comment').addEventListener('input', function() {
		document.getElementById('sp-char-count').textContent = this.value.length + ' / 100';
	});

	// Load parks
	function loadParks() {
		if (_parksLoaded) return;
		fetch(_parksUrl)
			.then(function(r) { return r.json(); })
			.then(function(d) {
				var sel = document.getElementById('sp-park');
				sel.innerHTML = '<option value="">— Select park —</option>';
				(d.parks || []).forEach(function(p) {
					var opt = document.createElement('option');
					opt.value = p.ParkId;
					opt.textContent = p.Name;
					sel.appendChild(opt);
				});
				_parksLoaded = true;
			});
	}

	// Clear player when park changes
	document.getElementById('sp-park').addEventListener('change', function() {
		document.getElementById('sp-player-text').value = '';
		document.getElementById('sp-player-id').value   = '';
		document.getElementById('sp-player-results').style.display = 'none';
	});

	// Shared autocomplete helper
	function spAc(opts) {
		// opts: textId, hiddenId, resultsId, getUrl, onSelect, extraParams
		var textEl    = document.getElementById(opts.textId);
		var hiddenEl  = document.getElementById(opts.hiddenId);
		var resultsEl = document.getElementById(opts.resultsId);
		var timer = null;

		function getItems() {
			return Array.from(resultsEl.querySelectorAll('[data-ac-item]'));
		}
		function highlight(items, idx) {
			items.forEach(function(el, i) {
				el.style.background = i === idx ? 'rgba(66,153,225,0.15)' : '';
			});
		}
		function select(p) {
			textEl.value   = p.Persona;
			hiddenEl.value = p.MundaneId;
			resultsEl.style.display = 'none';
			if (opts.onSelect) opts.onSelect(p);
		}

		textEl.addEventListener('input', function() {
			var q = this.value.trim();
			hiddenEl.value = '';
			if (opts.onSelect) opts.onSelect(null);
			clearTimeout(timer);
			if (q.length < 2) { resultsEl.style.display = 'none'; return; }
			timer = setTimeout(function() {
				var url = opts.getUrl() + '&q=' + encodeURIComponent(q);
				fetch(url)
					.then(function(r) { return r.json(); })
					.then(function(data) {
						resultsEl.innerHTML = '';
						if (!data.length) { resultsEl.style.display = 'none'; return; }
						data.forEach(function(p) {
							var div = document.createElement('div');
							div.setAttribute('data-ac-item', '1');
							div.style.cssText = 'padding:7px 10px;cursor:pointer;font-size:.92em;border-bottom:1px solid var(--ork-divider)';
							div.textContent = p.Persona + (p.ParkName ? ' — ' + p.ParkName : '');
							div.addEventListener('mousedown', function(e) { e.preventDefault(); });
							div.addEventListener('click', function() { select(p); });
							resultsEl.appendChild(div);
						});
						resultsEl.style.display = 'block';
					});
			}, 200);
		});

		textEl.addEventListener('keydown', function(e) {
			var items = getItems();
			if (!items.length) return;
			var cur = items.findIndex(function(el) { return el.style.background !== ''; });
			if (e.key === 'ArrowDown') {
				e.preventDefault();
				var next = cur < items.length - 1 ? cur + 1 : 0;
				highlight(items, next);
				items[next].scrollIntoView({ block: 'nearest' });
			} else if (e.key === 'ArrowUp') {
				e.preventDefault();
				var prev = cur > 0 ? cur - 1 : items.length - 1;
				highlight(items, prev);
				items[prev].scrollIntoView({ block: 'nearest' });
			} else if (e.key === 'Enter') {
				if (cur >= 0) { e.preventDefault(); items[cur].click(); }
			} else if (e.key === 'Escape') {
				resultsEl.style.display = 'none';
			}
		});

		textEl.addEventListener('blur', function() {
			setTimeout(function() { resultsEl.style.display = 'none'; }, 150);
		});
	}

	// Player search
	spAc({
		textId: 'sp-player-text', hiddenId: 'sp-player-id', resultsId: 'sp-player-results',
		getUrl: function() {
			var parkId = document.getElementById('sp-park').value;
			return _searchUrl + (parkId ? '&park_id=' + encodeURIComponent(parkId) : '');
		},
		onSelect: function() { updateSubmitBtn(); }
	});

	// Suspended By search
	spAc({
		textId: 'sp-by-text', hiddenId: 'sp-by-id', resultsId: 'sp-by-results',
		getUrl: function() { return _searchUrl + '&scope=all'; }
	});

	// Open / close
	function openOverlay() {
		loadParks();
		document.getElementById('sp-error').style.display = 'none';
		document.getElementById('sp-player-text').value = '';
		document.getElementById('sp-player-id').value   = '';
		document.getElementById('sp-by-text').value     = '';
		document.getElementById('sp-by-id').value       = '';
		document.getElementById('sp-comment').value     = '';
		document.getElementById('sp-char-count').textContent = '0 / 100';
		document.getElementById('sp-indefinite').checked = false;
		document.getElementById('sp-propagates').checked = true;
		var untilInput = document.getElementById('sp-until');
		untilInput.disabled = false;
		untilInput.style.opacity = '1';
		_fpFrom.setDate('today', true);
		_fpUntil.clear();
		updateSubmitBtn();
		var overlay = document.getElementById('sp-overlay');
		overlay.style.display = 'flex';
	}
	function closeOverlay() {
		document.getElementById('sp-overlay').style.display = 'none';
		var btn = document.getElementById('sp-submit');
		btn.textContent = 'Suspend Player';
		btn.innerHTML   = '<i class="fas fa-ban"></i> Suspend Player';
		btn.disabled    = false;
	}

	document.getElementById('sp-cancel').addEventListener('click', closeOverlay);
	document.getElementById('sp-overlay').addEventListener('click', function(e) {
		if (e.target === this) closeOverlay();
	});
	var openBtn = document.getElementById('rp-suspend-player-btn');
	if (openBtn) openBtn.addEventListener('click', openOverlay);

	// Submit
	document.getElementById('sp-submit').addEventListener('click', function() {
		var btn = this;
		var mundaneId = document.getElementById('sp-player-id').value;
		var from      = document.getElementById('sp-from').value;
		var indefinite = document.getElementById('sp-indefinite').checked;
		var until     = document.getElementById('sp-until').value;
		var comment   = document.getElementById('sp-comment').value.trim();

		document.getElementById('sp-error').style.display = 'none';

		if (!mundaneId) {
			var err = document.getElementById('sp-error');
			err.textContent = 'Please select a player.';
			err.style.display = 'block';
			return;
		}
		if (!from) {
			var err = document.getElementById('sp-error');
			err.textContent = 'Please select a Suspended From date.';
			err.style.display = 'block';
			return;
		}

		btn.innerHTML = 'Suspending…';
		btn.disabled  = true;

		var byId = document.getElementById('sp-by-id').value;
		var fd = new FormData();
		fd.append('MundaneId',    mundaneId);
		if (byId) fd.append('SuspendedById', byId);
		fd.append('SuspendedAt',  from);
		if (!indefinite) fd.append('SuspendedUntil', until);
		fd.append('Suspension',   comment);
		fd.append('SuspensionPropagates', document.getElementById('sp-propagates').checked ? '1' : '0');
		fd.append('Suspended', '1'); // 1 = suspend

		fetch(_suspUrl, { method: 'POST', body: fd, redirect: 'follow' })
			.then(function() { window.location.reload(); })
			.catch(function() {
				var err = document.getElementById('sp-error');
				err.textContent = 'An error occurred. Please try again.';
				err.style.display = 'block';
				btn.innerHTML = '<i class="fas fa-ban"></i> Suspend Player';
				btn.disabled  = false;
			});
	});
})();
</script>
<?php endif; ?>
