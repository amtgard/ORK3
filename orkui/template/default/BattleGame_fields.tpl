<?php
/**
 * BattleGame_fields.tpl: the field base list (phase 5). Server-rendered from the query string, so it
 * works without JavaScript.
 *
 * Vars from Controller_BattleGame::fields(): $Error, $Tabs, $Scope, $Query, $ParkId, $ParkName, $Page,
 * $PerPage, $Result (Rows, Total), $CanCreate, $KingdomId, $KingdomName.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<div class="rp-root bgl-root">
<?php if (!empty($Error)) : ?>
<?php 	$BglShell = ['title' => 'Fields', 'icon' => 'fa-map', 'section' => 'fields']; ?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-table-area bgl-panel"><div class="bgl-error" role="alert"><?= $h($Error) ?></div></div>
</div>
<?php return; endif;
$base  = strpos(UIR, '?') !== false ? substr(UIR, 0, strpos(UIR, '?')) : UIR;
$link  = static function (array $over = []) use ($Scope, $Query, $ParkId, $KingdomId, $Page): string {
	$q = array_merge(['scope' => $Scope, 'q' => $Query, 'park_id' => $ParkId, 'scope_kingdom_id' => $KingdomId, 'page' => $Page], $over);
	foreach ($q as $k => $v) {
		if ($v === '' || $v === 0 || $v === null || ($k === 'scope' && $v === 'mine') || ($k === 'page' && (int) $v === 1)) {
			unset($q[$k]);
		}
	}
	return UIR . 'BattleGame/fields' . ($q ? '&' . http_build_query($q, '', '&') : '');
};
$rows  = $Result['Rows'] ?? [];
$total = (int) ($Result['Total'] ?? 0);
$pages = max(1, (int) ceil($total / max(1, (int) $PerPage)));
$visLabel = ['private' => 'Private', 'park' => 'Park', 'kingdom' => 'Kingdom', 'public' => 'Everyone'];
$orgName  = $ParkName !== '' ? $ParkName : $KingdomName;
$BglShell = ['title' => 'Fields' . ($orgName !== '' ? ' of ' . $orgName : ''), 'icon' => 'fa-map', 'section' => 'fields'];
if ($orgName !== '') {
	$BglShell += ['park_id' => (int) $ParkId, 'kingdom_id' => $ParkName !== '' ? 0 : (int) $KingdomId, 'exact' => true,
		'crumbs' => [['Battle games', UIR . 'BattleGame/index'], ['Fields', UIR . 'BattleGame/fields'], [$orgName, null]],
		'chips' => [$ParkName !== '' ? ['fa-tree', $orgName, UIR . 'Park/profile/' . (int) $ParkId] : ['fa-chess-rook', $orgName, UIR . 'Kingdom/profile/' . (int) $KingdomId]]];
}
if (!empty($CanCreate)) {
	$BglShell['actions'] = [['fa-plus', 'New field', UIR . 'BattleGame/fieldedit/new']];
}
?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>A field is your site as it always looks: the edges, trees, paths and no-go areas. Draw it once, then draw games on it.</span></div>

	<div class="rp-body">
	<form class="rp-sidebar bgl-filters" method="get" action="<?= $h($base) ?>">
		<input type="hidden" name="Route" value="BattleGame/fields">
		<input type="hidden" name="scope" value="<?= $h($Scope) ?>">
<?php if ($ParkId > 0) : ?><input type="hidden" name="park_id" value="<?= (int) $ParkId ?>"><?php endif; ?>
<?php if ($KingdomId > 0) : ?><input type="hidden" name="scope_kingdom_id" value="<?= (int) $KingdomId ?>"><?php endif; ?>
		<div class="rp-filter-card">
			<div class="rp-filter-card-header"><i class="fas fa-filter" aria-hidden="true"></i> Filters</div>
			<div class="rp-filter-card-body bgl-filter-main">
				<label class="bgl-field"><span class="bgl-label">Name or address</span>
					<input type="search" name="q" value="<?= $h($Query) ?>" maxlength="100"></label>
				<div class="bgl-filter-buttons"><button class="bgl-btn bgl-btn-primary" type="submit">Search</button></div>
			</div>
		</div>
	</form>

	<div class="rp-table-area">
	<div class="rp-filter-pills bgl-scopes" role="group" aria-label="Whose fields">
<?php foreach ($Tabs as $tab) : $on = $Scope === $tab['scope']; ?>
		<a class="rp-filter-pill<?= $on ? ' active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> href="<?= $h($link(['scope' => $tab['scope'], 'page' => 1])) ?>"><?= $h($tab['label']) ?></a>
<?php endforeach; ?>
	</div>
	<p class="bgl-count" role="status"><?= $total ?> <?= $total === 1 ? 'field' : 'fields' ?></p>
<?php if (!$rows) : ?>
	<div class="bgl-empty">
		<i class="fas fa-map" aria-hidden="true"></i>
<?php 	if ($Query !== '') : ?>
		<p>No fields match "<?= $h($Query) ?>".</p>
		<p><a class="bgl-btn" href="<?= $h($link(['q' => '', 'page' => 1])) ?>">Clear the search</a></p>
<?php 	else : ?>
		<p>No fields here yet.</p>
<?php 		if ($Scope !== 'mine') : ?>
		<p class="bgl-empty-hint">Fields show here when the people who draw them share them this widely.</p>
<?php 		endif; ?>
<?php 	endif; ?>
<?php 	if ($Query === '' && $Scope === 'mine' && !empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/fieldedit/new"><i class="fas fa-plus" aria-hidden="true"></i> Draw your first field</a>
<?php 	endif; ?>
	</div>
<?php else : ?>
	<table class="display bgl-table" id="bgl-fields-table" data-sortable="<?= $pages > 1 ? '0' : '1' ?>">
		<thead><tr><th>Name</th><th>Size</th><th>Playable</th><th>Kept by</th><th>Shared with</th><th>Version</th><th>Updated</th></tr></thead>
		<tbody>
<?php 	foreach ($rows as $row) : ?>
			<tr>
				<td class="bgl-cell-name"><a href="<?= UIR ?>BattleGame/field/<?= (int) $row['id'] ?>"><?= $h($row['name']) ?></a></td>
				<td data-label="Size" data-order="<?= (int) $row['grid_w'] * (int) $row['grid_h'] ?>"><?= (int) $row['grid_w'] * 5 ?> &times; <?= (int) $row['grid_h'] * 5 ?> ft</td>
				<td data-label="Playable" data-order="<?= (int) $row['playable_sqft'] ?>"><?= $h(number_format((int) $row['playable_sqft'])) ?> sq ft</td>
				<td data-label="Kept by"><span><?= $h($row['owner_label']) ?><?php if (!empty($row['is_mine'])) : ?> <span class="bgl-muted">(yours)</span><?php endif; ?></span></td>
				<td data-label="Shared with"><?= $h($visLabel[$row['visibility']] ?? '') ?></td>
				<td data-label="Version"><?= (int) $row['version'] ?></td>
				<td data-label="Updated" data-order="<?= $h($row['updated_at']) ?>"><?= $h(date('j M Y', strtotime((string) $row['updated_at']))) ?></td>
			</tr>
<?php 	endforeach; ?>
		</tbody>
	</table>
<?php 	if ($pages > 1) : ?>
	<nav class="bgl-pager" aria-label="Pages">
<?php 		if ($Page > 1) : ?><a class="bgl-btn" href="<?= $h($link(['page' => $Page - 1])) ?>">Previous</a><?php endif; ?>
		<span class="bgl-pager-status">Page <?= (int) $Page ?> of <?= $pages ?></span>
<?php 		if ($Page < $pages) : ?><a class="bgl-btn" href="<?= $h($link(['page' => $Page + 1])) ?>">Next</a><?php endif; ?>
	</nav>
<?php 	endif; ?>
<?php endif; ?>
	</div>
	</div>
</div>
<?php if ($rows) : ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script>
// The server searches and pages. Sorting in the browser is on only when every row is on this page.
jQuery(function ($) {
	var t = $('#bgl-fields-table');
	if ($.fn.DataTable) t.DataTable({ paging: false, searching: false, info: false, autoWidth: false, order: [], ordering: t.data('sortable') === 1 });
});
</script>
<?php endif; ?>
