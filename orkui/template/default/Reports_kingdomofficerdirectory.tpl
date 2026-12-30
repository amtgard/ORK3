<?php
$_od_rows  = is_array($OfficerDirectory) ? $OfficerDirectory : [];
$_od_total = count($_od_rows);
$_od_mode  = ($OfficerDirectoryMode ?? 'kingdoms') === 'parks' ? 'parks' : 'kingdoms';
$_od_label = $_od_mode === 'parks' ? 'Park' : 'Kingdom';
$_od_entity_url_prefix = $_od_mode === 'parks' ? 'Park/profile/' : 'Kingdom/profile/';
$_od_admin = !empty($IsOrkAdmin);
$_od_principalities = is_array($OfficerDirectoryPrincipalities ?? null) ? $OfficerDirectoryPrincipalities : [];

function _od_cell($persona, $id, $uir, $given = '', $surname = '', $email = '', $admin = false) {
	if (empty($persona) || !$id) return '<span class="od-vacant-badge">Vacant</span>';
	$out = '<a class="od-officer-link" href="' . $uir . 'Player/profile/' . (int)$id . '">' . htmlspecialchars($persona) . '</a>';
	if ($admin) {
		$real = trim($given . ' ' . $surname);
		if ($real)  $out .= '<span class="od-real-name">'  . htmlspecialchars($real)  . '</span>';
		if ($email) $out .= '<a class="od-email-link" href="mailto:' . htmlspecialchars($email) . '">' . htmlspecialchars($email) . '</a>';
	}
	return $out;
}

/* Count vacancies per role */
$_vacant = ['Monarch' => 0, 'Regent' => 0, 'PM' => 0, 'Champion' => 0, 'GMR' => 0];
foreach ($_od_rows as $_r) {
	if (empty($_r['MonarchPersona']))  $_vacant['Monarch']++;
	if (empty($_r['RegentPersona']))   $_vacant['Regent']++;
	if (empty($_r['PMPersona']))       $_vacant['PM']++;
	if (empty($_r['ChampionPersona'])) $_vacant['Champion']++;
	if (empty($_r['GMRPersona']))      $_vacant['GMR']++;
}
?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedheader/3.4.0/css/fixedHeader.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.dataTables.min.css">

<style>
.od-vacant { color: var(--rp-text-hint); font-style: italic; font-size: var(--ork-font-size-sm); }
.od-officer-link { color: var(--rp-accent); text-decoration: none; font-weight: 500; }
.od-officer-link:hover { color: var(--rp-accent-mid); text-decoration: underline; }
.od-vacant-badge {
	display: inline-block; padding: 1px 7px; border-radius: var(--ork-radius-pill);
	font-size: var(--ork-font-size-2xs); font-weight: 700; text-transform: uppercase;
	letter-spacing: 0.05em; background: var(--ork-bg-danger-soft); color: var(--ork-status-danger);
	border: 1px solid var(--ork-line-danger);
}
.od-real-name { display: block; font-size: var(--ork-font-size-xs); color: var(--rp-text-muted); margin-top: 2px; }
.od-email-link { display: block; font-size: var(--ork-font-size-xs); color: var(--rp-text-muted); text-decoration: none; margin-top: 1px; }
.od-email-link:hover { text-decoration: underline; }
</style>

<div class="rp-root">

	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-crown rp-header-icon"></i>
				<h1 class="rp-header-title"><?=$_od_label?> Officer Directory</h1>
			</div>
		</div>
		<div class="rp-header-actions">
			<button class="rp-btn-ghost" id="od-btn-csv"><i class="fas fa-download"></i> Export CSV</button>
			<button class="rp-btn-ghost" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
		</div>
	</div>

	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
<?php if ($_od_mode === 'parks'): ?>
		<span>Current officers across all <?=$_od_total?> parks in this kingdom.</span>
<?php else: ?>
		<span>Current kingdom-level officers across all <?=$_od_total?> kingdoms. Officers are those assigned to the kingdom seat (not individual parks).</span>
<?php endif; ?>
	</div>

	<div class="rp-stats-row">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-chess-rook"></i></div>
			<div class="rp-stat-number"><?=$_od_total?></div>
			<div class="rp-stat-label"><?=$_od_label?>s</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-crown"></i></div>
			<div class="rp-stat-number"><?=$_vacant['Monarch']?></div>
			<div class="rp-stat-label">Vacant Monarchs</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-scroll"></i></div>
			<div class="rp-stat-number"><?=$_vacant['Regent']?></div>
			<div class="rp-stat-label">Vacant Regents</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-chess-knight"></i></div>
			<div class="rp-stat-number"><?=$_vacant['Champion']?></div>
			<div class="rp-stat-label">Vacant Champions</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-book"></i></div>
			<div class="rp-stat-number"><?=$_vacant['GMR']?></div>
			<div class="rp-stat-label">Vacant GMRs</div>
		</div>
	</div>

	<div class="rp-table-area">
<?php if ($_od_total === 0): ?>
		<div style="padding:32px 16px;text-align:center;color:var(--rp-text-muted);font-size:var(--ork-font-size-md);">
			<i class="fas fa-crown" style="font-size:var(--ork-font-size-5xl);display:block;margin-bottom:10px;opacity:0.3;"></i>
			No <?=strtolower($_od_label)?>s found.
		</div>
<?php else: ?>
		<table id="od-table" class="dataTable" style="width:100%">
			<thead>
				<tr>
					<th><?=$_od_label?></th>
					<th>Monarch</th>
					<th>Regent</th>
					<th>Prime Minister</th>
					<th>Champion</th>
					<th>GMR</th>
				</tr>
			</thead>
			<tbody>
<?php foreach ($_od_rows as $row): ?>
				<tr>
					<td><a class="od-officer-link" href="<?=UIR?><?=$_od_entity_url_prefix?><?=$row['KingdomId']?>"><?=htmlspecialchars($row['KingdomName'])?></a></td>
					<td><?=_od_cell($row['MonarchPersona'],  $row['MonarchId'],  UIR, $row['MonarchGiven'],  $row['MonarchSurname'],  $row['MonarchEmail'],  $_od_admin)?></td>
					<td><?=_od_cell($row['RegentPersona'],   $row['RegentId'],   UIR, $row['RegentGiven'],   $row['RegentSurname'],   $row['RegentEmail'],   $_od_admin)?></td>
					<td><?=_od_cell($row['PMPersona'],       $row['PMId'],       UIR, $row['PMGiven'],       $row['PMSurname'],       $row['PMEmail'],       $_od_admin)?></td>
					<td><?=_od_cell($row['ChampionPersona'], $row['ChampionId'], UIR, $row['ChampionGiven'], $row['ChampionSurname'], $row['ChampionEmail'], $_od_admin)?></td>
					<td><?=_od_cell($row['GMRPersona'],      $row['GMRId'],      UIR, $row['GMRGiven'],      $row['GMRSurname'],      $row['GMREmail'],      $_od_admin)?></td>
				</tr>
<?php endforeach; ?>
			</tbody>
		</table>
<?php endif; ?>
	</div>

<?php foreach ($_od_principalities as $_pr): ?>
	<div class="rp-table-area" style="margin-top:24px;">
		<div style="font-size:var(--ork-font-size-lg);font-weight:700;color:var(--rp-text);margin:0 0 8px;display:flex;align-items:center;gap:8px;">
			<i class="fas fa-shield-alt" style="color:var(--rp-accent);"></i>
			<a href="<?=UIR?>Kingdom/profile/<?=(int)$_pr['KingdomId']?>" style="color:inherit;text-decoration:none;"><?=htmlspecialchars($_pr['Name'])?></a>
			<span style="font-size:var(--ork-font-size-xs);font-weight:600;color:var(--rp-text-muted);text-transform:uppercase;letter-spacing:.05em;">Principality</span>
		</div>
		<table class="dataTable" style="width:100%">
			<thead><tr><th>Park</th><th>Monarch</th><th>Regent</th><th>Prime Minister</th><th>Champion</th><th>GMR</th></tr></thead>
			<tbody>
<?php foreach ((array)$_pr['Rows'] as $row): ?>
				<tr>
					<td><a class="od-officer-link" href="<?=UIR?>Park/profile/<?=$row['KingdomId']?>"><?=htmlspecialchars($row['KingdomName'])?></a></td>
					<td><?=_od_cell($row['MonarchPersona'],  $row['MonarchId'],  UIR, $row['MonarchGiven'],  $row['MonarchSurname'],  $row['MonarchEmail'],  $_od_admin)?></td>
					<td><?=_od_cell($row['RegentPersona'],   $row['RegentId'],   UIR, $row['RegentGiven'],   $row['RegentSurname'],   $row['RegentEmail'],   $_od_admin)?></td>
					<td><?=_od_cell($row['PMPersona'],       $row['PMId'],       UIR, $row['PMGiven'],       $row['PMSurname'],       $row['PMEmail'],       $_od_admin)?></td>
					<td><?=_od_cell($row['ChampionPersona'], $row['ChampionId'], UIR, $row['ChampionGiven'], $row['ChampionSurname'], $row['ChampionEmail'], $_od_admin)?></td>
					<td><?=_od_cell($row['GMRPersona'],      $row['GMRId'],      UIR, $row['GMRGiven'],      $row['GMRSurname'],      $row['GMREmail'],      $_od_admin)?></td>
				</tr>
<?php endforeach; ?>
			</tbody>
		</table>
	</div>
<?php endforeach; ?>

</div>

<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/fixedheader/3.4.0/js/dataTables.fixedHeader.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script>
(function () {
	if (!$('#od-table').length) return;

	var odSkipWords = /^(the|kingdom|empire|freehold|principality|of)\s+/i;
	function odSortKey(name) {
		var s = name.trim(), prev;
		do { prev = s; s = s.replace(odSkipWords, ''); } while (s !== prev);
		return s.toLowerCase();
	}

	var table = $('#od-table').DataTable({
		dom        : 'lfrtip',
		pageLength : 50,
		scrollX    : true,
		order      : [[0, 'asc']],
		fixedHeader: { headerOffset: 48 },
		columnDefs : [
			{
				targets: 0,
				render: function (data, type) {
					if (type === 'sort' || type === 'filter') {
						var tmp = document.createElement('div');
						tmp.innerHTML = data;
						return odSortKey(tmp.textContent || tmp.innerText || '');
					}
					return data;
				}
			},
			{ targets: [1, 2, 3, 4, 5], orderable: false }
		]
	});

	/* CSV export — strips HTML from cells */
	$('#od-btn-csv').on('click', function () {
		var headers = [];
		$('#od-table thead th').each(function () { headers.push($(this).text().trim()); });
		var rows = [headers.join(',')];
		table.rows({ search: 'applied' }).every(function () {
			var cells = [];
			$(this.node()).find('td').each(function () {
				var text = $(this).text().trim().replace(/"/g, '""');
				cells.push('"' + text + '"');
			});
			rows.push(cells.join(','));
		});
		var blob = new Blob([rows.join('\n')], { type: 'text/csv' });
		var a    = document.createElement('a');
		a.href   = URL.createObjectURL(blob);
		a.download = 'officer-directory.csv';
		a.click();
	});
}());
</script>
